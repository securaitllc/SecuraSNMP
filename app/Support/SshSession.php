<?php

namespace App\Support;

use App\Models\Device;
use phpseclib3\Net\SSH2;
use RuntimeException;
use Throwable;

/**
 * Runs commands against a network device over SSH using a single authenticated
 * connection.
 *
 * Preferred path is an interactive shell (PTY): it can enter privileged (enable)
 * mode and disable paging, which some CLIs require. Silver Peak EdgeConnect, for
 * example, refuses the SSH exec channel entirely and only works over a shell.
 * Devices that instead grant only exec fall back to exec on the same session.
 */
class SshSession
{
    /** Per-vendor command to disable output paging (prevents a "--More--" hang). */
    private const PAGING_DISABLE = [
        'juniper' => 'set cli screen-length 0',
    ];

    /** Vendors whose CLI needs privileged (enable) mode for "show" commands. */
    private const ENABLE_VENDORS = ['silverpeak'];

    private const CONNECT_TIMEOUT = 10;
    private const READ_TIMEOUT = 12;

    /**
     * @param  array<int, string>  $commands
     * @return array<string, string> command => raw output
     */
    public static function run(Device $device, array $commands): array
    {
        // Each command costs up to READ_TIMEOUT, plus the shell/enable/paging
        // reads. Several commands (e.g. LLDP: conf t → int … → exit) can exceed
        // PHP's default max_execution_time, producing an UNCATCHABLE fatal 500
        // instead of a handled error. Give the request enough headroom so a slow
        // or unresponsive appliance surfaces as a normal timeout/exception.
        $budget = self::CONNECT_TIMEOUT + (count($commands) + 3) * self::READ_TIMEOUT + 15;
        @set_time_limit($budget);

        $ssh = new SSH2($device->ip_address, 22, self::CONNECT_TIMEOUT);

        if (! self::login($ssh, $device, (string) $device->effectiveSshUsername(), (string) $device->effectiveSshCredential())) {
            throw new RuntimeException("SSH login failed for device {$device->id}");
        }

        $ssh->setTimeout(self::READ_TIMEOUT);

        try {
            return self::viaShell($ssh, $device, $commands);
        } catch (Throwable $e) {
            // Device refused a PTY/shell — reuse the same session for exec.
            return self::viaExec($ssh, $commands);
        }
    }

    /**
     * Authenticate only after the server's host key matches the one pinned on the
     * device. First contact pins it (trust on first use); a later mismatch aborts
     * BEFORE any credential is sent, so a repointed IP or an on-path box cannot
     * harvest the stored password. An admin clears the pin when hardware is replaced.
     */
    public static function login(SSH2 $ssh, Device $device, string $username, string $password): bool
    {
        $presented = $ssh->getServerPublicHostKey();
        if ($presented === false || $presented === '') {
            throw new RuntimeException("SSH host key unreadable for {$device->ip_address}");
        }

        $pinned = $device->ssh_host_key;
        if ($pinned === null || $pinned === '') {
            $device->forceFill(['ssh_host_key' => $presented])->saveQuietly();
        } elseif (! hash_equals($pinned, (string) $presented)) {
            throw new RuntimeException("SSH host key changed for {$device->ip_address}");
        }

        return $ssh->login($username, $password);
    }

    /**
     * Any CLI prompt at the very end of what the device has sent so far:
     * `SC037-ECB01 > `, `admin@sw01> `, `fw01 # `.
     */
    private const ANY_PROMPT = '/[^\r\n]*[>#$%] ?$/';

    /**
     * Interactive shell: enable mode + paging off + write/read each command.
     *
     * Each read stops at the device's prompt. A bare read() has nothing to stop on
     * and always waited out READ_TIMEOUT: 12 s per read, 37 s per EdgeConnect for
     * one command, paid by every SSH poller (Dec 2026). The prompt is learned from
     * the first one the device prints; a read whose prompt never appears still ends
     * at READ_TIMEOUT with whatever arrived, exactly as before.
     *
     * @internal public so the read sequence can be tested with a scripted SSH2
     */
    public static function viaShell(SSH2 $ssh, Device $device, array $commands): array
    {
        $ssh->enablePTY();
        // Opens the shell + consumes the banner and first prompt (throws if PTY refused).
        $until = self::promptPattern(self::promptPrefix((string) $ssh->read(self::ANY_PROMPT, SSH2::READ_REGEX)));
        $read = fn (): string => (string) ($until ? $ssh->read($until, SSH2::READ_REGEX) : $ssh->read());

        if (in_array($device->vendor, self::ENABLE_VENDORS, true)) {
            $ssh->write("enable\n");
            $read();
        }

        if ($disable = self::PAGING_DISABLE[$device->vendor] ?? null) {
            $ssh->write($disable."\n");
            $read();
        }

        $output = [];
        // A command still running when its read gives up leaves the rest of its output,
        // and its prompt, in the buffer. The next read then returned THAT as the next
        // command's output, and every answer after it belonged to the command before: a
        // dead WAN could be handed its neighbour's ping replies and read up. So a read
        // that ended without the prompt is given one more wait for it. If the prompt
        // still does not come, this device's prompt is not what was learned; stop
        // waiting twice for it and carry on as before.
        $resync = $until !== null;
        foreach ($commands as $command) {
            $ssh->write($command."\n");
            $text = $read();
            if ($resync && ! preg_match($until, $text)) {
                $more = $read();
                $text .= $more;
                $resync = (bool) preg_match($until, $more);
            }
            $output[$command] = $text;
        }

        return $output;
    }

    /**
     * The fixed part of a prompt, from the text that ended with it: `SC037-ECB01`
     * from `SC037-ECB01 > `, `admin@sw01` from `admin@sw01> `. Null when the text
     * does not end in a prompt (a timed-out read).
     */
    public static function promptPrefix(string $text): ?string
    {
        $lines = preg_split('/\R/', rtrim($text, "\r\n"));
        $last = trim((string) end($lines));
        if (! preg_match('/^(.+?)\s*(?:\([^)]*\))?\s*[>#$%]$/', $last, $m)) {
            return null;
        }

        return trim($m[1]);
    }

    /**
     * Matches the device's prompt, in any mode (`> `, `# `, `(config) # `), only
     * at the start of a line and only at the end of the output. Anchoring on the
     * device's own name keeps a `#` or `>` inside the output from ending a read early.
     */
    public static function promptPattern(?string $prefix): ?string
    {
        if ($prefix === null || $prefix === '') {
            return null;
        }

        return '/(?:^|\R)'.preg_quote($prefix, '/').'(?: ?\([^)\r\n]*\))? ?[>#$%] ?$/';
    }

    /** Stateless per-command exec (no PTY / no persistent enable mode). */
    private static function viaExec(SSH2 $ssh, array $commands): array
    {
        $output = [];
        foreach ($commands as $command) {
            $result = $ssh->exec($command);
            $output[$command] = $result === false ? '' : (string) $result;
        }

        return $output;
    }
}
