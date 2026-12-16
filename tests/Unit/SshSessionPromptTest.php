<?php

namespace Tests\Unit;

use App\Models\Device;
use App\Support\SshSession;
use phpseclib3\Net\SSH2;
use PHPUnit\Framework\TestCase;

/**
 * Every SSH read used to wait out the full 12 s timeout because it had no prompt to
 * stop on: 37 s per EdgeConnect for one command, across every SSH poller. Reads now
 * stop at the device's prompt, learned from the first one it prints.
 */
class SshSessionPromptTest extends TestCase
{
    public function test_the_prompt_prefix_is_read_from_real_prompts(): void
    {
        $this->assertSame('SC037-ECB01', SshSession::promptPrefix("Last login: Fri Dec  4\r\nSC037-ECB01 > "));
        $this->assertSame('SC037-ECB01', SshSession::promptPrefix("\r\n\r\nSC037-ECB01 # "));
        $this->assertSame('SC037-ECB01', SshSession::promptPrefix('SC037-ECB01 (config) # '));
        $this->assertSame('admin@FL0019-SC025SWA001', SshSession::promptPrefix("--- JUNOS 21.4R3\r\n\r\n{master:0}\r\nadmin@FL0019-SC025SWA001> "));
        $this->assertNull(SshSession::promptPrefix("Last login: Fri Dec  4 from 10.11.10.57\r\n"));
        $this->assertNull(SshSession::promptPrefix(''));
    }

    public function test_the_prompt_ends_a_read_only_at_the_end_of_a_line_start(): void
    {
        $p = SshSession::promptPattern('SC037-ECB01');

        // Real `show tunnel` output from SC037 (Sep 2026), ending at its prompt.
        $this->assertSame(1, preg_match($p, "show tunnel\r\nTunnel to_HQ-ECH02_RealTime(bondedTunnel_19) state\r\n  Admin:  up\r\n\r\n\r\nSC037-ECB01 # "));
        $this->assertSame(1, preg_match($p, "enable\r\nSC037-ECB01 # "));
        $this->assertSame(1, preg_match($p, "configure terminal\r\nSC037-ECB01 (config) # "));
        // Output still arriving: a '#' or '>' inside it never ends the read.
        $this->assertSame(0, preg_match($p, "show tunnel\r\nTunnel to_SC037-ECB01_RealTime #"));
        $this->assertSame(0, preg_match($p, "show lldp neighbors\r\nSC037-ECB01 > ge-0/0/1\r\nmore"));
        $this->assertNull(SshSession::promptPattern(null));
    }

    public function test_a_session_reads_to_the_prompt_and_falls_back_to_the_timeout_without_one(): void
    {
        $device = new Device(['vendor' => 'silverpeak']);
        $ssh = new ScriptedSsh([
            "Last login: Fri Dec  4\r\nSC037-ECB01 > ",
            "enable\r\nSC037-ECB01 # ",
            "show lldp neighbors\r\nLocal  Chassis\r\nwan0   SC037-SW01\r\n\r\nSC037-ECB01 # ",
        ]);

        $out = SshSession::viaShell($ssh, $device, ['show lldp neighbors']);

        $this->assertStringContainsString('SC037-SW01', $out['show lldp neighbors']);
        $this->assertSame(0, $ssh->timeouts, 'every read must stop at the prompt');

        // A device whose prompt is not recognised reads exactly as before: each read
        // runs to the timeout and returns what arrived.
        $odd = new ScriptedSsh(["Welcome\r\n", "enable\r\nok\r\n", "show lldp neighbors\r\nwan0 SW\r\n"]);
        $out = SshSession::viaShell($odd, $device, ['show lldp neighbors']);
        $this->assertStringContainsString('wan0 SW', $out['show lldp neighbors']);
        $this->assertSame(3, $odd->timeouts);
    }

    public function test_a_slow_command_does_not_hand_its_output_to_the_next_one(): void
    {
        $device = new Device(['vendor' => 'silverpeak']);
        $ssh = new ScriptedSsh([
            "SC037-ECB01 > ",
            "enable\r\nSC037-ECB01 # ",
            // ping on wan0 is still running when its read gives up...
            "ping -c 3 -W 2 -I wan0 8.8.8.8\r\nPING 8.8.8.8\r\n",
            // ...and finishes, with no reply, on the second wait.
            "3 packets transmitted, 0 received, 100% packet loss\r\nSC037-ECB01 # ",
            "ping -c 3 -W 2 -I wan1 8.8.8.8\r\n64 bytes from 8.8.8.8: time=9 ms\r\n3 packets transmitted, 3 received, 0% packet loss\r\nSC037-ECB01 # ",
        ]);

        $out = SshSession::viaShell($ssh, $device, ['ping -c 3 -W 2 -I wan0 8.8.8.8', 'ping -c 3 -W 2 -I wan1 8.8.8.8']);

        // The dead WAN keeps its own result; it used to be given wan1's replies.
        $this->assertStringContainsString('100% packet loss', $out['ping -c 3 -W 2 -I wan0 8.8.8.8']);
        $this->assertStringNotContainsString('bytes from', $out['ping -c 3 -W 2 -I wan0 8.8.8.8']);
        $this->assertStringContainsString('bytes from', $out['ping -c 3 -W 2 -I wan1 8.8.8.8']);
    }
}

/** Plays back one device response per read, applying phpseclib's READ_REGEX semantics. */
class ScriptedSsh extends SSH2
{
    public int $timeouts = 0;

    /** @param list<string> $responses */
    public function __construct(private array $responses)
    {
        // No connection: every network method used by viaShell is overridden.
    }

    public function enablePTY()
    {
        return true;
    }

    public function __destruct()
    {
        // Never connected: nothing to disconnect.
    }

    public function write($cmd, $channel = null)
    {
        return true;
    }

    public function read($expect = '', $mode = self::READ_SIMPLE, $channel = null)
    {
        $response = (string) array_shift($this->responses);
        if ($mode !== self::READ_REGEX || ! preg_match($expect, $response)) {
            $this->timeouts++;
        }

        return $response;
    }
}
