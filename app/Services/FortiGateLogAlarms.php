<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceAlarm;

/**
 * Turns FortiGate log lines into alarms.
 *
 * DNS and UTM failures are the gap SNMP cannot close. A FortiGate exposes no OID
 * for "the DNS filter cannot reach FortiGuard" or "rating lookups are timing out";
 * it writes a log line and keeps forwarding traffic — unrated and unfiltered. From
 * the outside everything looks healthy, which is the worst shape a failure can
 * take on a security device.
 *
 * Rules live in config/fortigate.php, matched against the message text, and all
 * occurrences of one condition collapse into ONE alarm (`fgl:<key>`) rather than
 * one alarm per log line — a broken resolver can write hundreds a minute.
 *
 * The alarm id prefix is deliberately NOT the `fg:` the SNMP poller owns. That
 * poller clears any of its own alarms it no longer sees, and a log-derived alarm
 * is never "seen" in an SNMP table, so sharing a prefix would have had the two
 * fighting each other every 90 seconds.
 */
class FortiGateLogAlarms
{
    public const ALARM_PREFIX = 'fgl:';

    /**
     * Raise or refresh an alarm for a log line, if any rule matches it.
     *
     * Returns the alarm when one was raised or refreshed, null when the line was
     * ordinary traffic logging — which is almost all of it.
     */
    public static function evaluate(Device $device, string $message): ?DeviceAlarm
    {
        $rule = self::matchRule($message);
        if ($rule === null) {
            return null;
        }

        $alarmId = self::ALARM_PREFIX.$rule['key'];
        $alarm = DeviceAlarm::firstOrNew(['device_id' => $device->id, 'alarm_id' => $alarmId]);

        $alarm->description = $rule['description'];
        $alarm->severity = $rule['severity'];

        if (! $alarm->exists) {
            $alarm->first_seen_at = now();
            $alarm->cleared_at = null;
        } elseif ($alarm->cleared_at !== null && ! $alarm->active_on_device) {
            // It went quiet long enough to clear and has come back — a recurrence,
            // so a fresh ticket makes it countable.
            $alarm->ticket_number = DeviceAlarm::generateTicketNumber();
            $alarm->first_seen_at = now();
            $alarm->cleared_at = null;
            $alarm->cleared_by = null;
            $alarm->clear_note = null;
            $alarm->cleared_manually = false;
            $alarm->acknowledged_at = null;
            $alarm->acknowledged_by = null;
            $alarm->ack_note = null;
        } elseif ($alarm->cleared_at !== null) {
            // Manually cleared by the NOC while the condition is still logging.
            // Respect that: touch nothing, do not resurrect.
            return $alarm;
        }

        $alarm->active_on_device = true;
        // Bumped on every matching line — this is what the quiet-period sweep reads
        // to decide the condition has stopped.
        $alarm->updated_at = now();
        $alarm->save();

        return $alarm;
    }

    /**
     * Clear log-derived alarms that have stopped recurring.
     *
     * A log line is an event, not a state, so nothing ever "goes missing from the
     * table" to clear these. Silence is the only signal available.
     */
    public static function clearQuiet(): int
    {
        $minutes = max(1, (int) config('fortigate.log_alarm_quiet_minutes', 30));
        $cutoff = now()->subMinutes($minutes);

        $stale = DeviceAlarm::where('alarm_id', 'like', self::ALARM_PREFIX.'%')
            ->whereNull('cleared_at')
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($stale as $alarm) {
            $alarm->cleared_at = now();
            $alarm->active_on_device = false;
            $alarm->save();
        }

        return $stale->count();
    }

    /** Fields the alarm rules read. */
    private const RULE_FIELDS = ['logdesc', 'msg'];

    /**
     * Fields FortiOS generates itself. `logdesc` and `msg` are trusted only when
     * every quoted field before them is one of these: an unknown field in front
     * might hold outside text. Unknown means untrusted.
     */
    private const GENERATED_FIELDS = [
        // Fixed enums, numbers, timestamps and device identity only. Free text
        // (reason, name, error, result, server…) is not on this list.
        'date', 'time', 'eventtime', 'tz', 'logid', 'type', 'subtype', 'level', 'vd', 'devname', 'devid',
        'logdesc', 'action', 'status', 'sn', 'cpu', 'mem', 'disk', 'totalsession', 'setuprate', 'bandwidth',
        'count', 'severity', 'port', 'intf', 'interface',
    ];

    /** Fields whose text comes from outside the firewall (login names, hosts, URLs, queries). */
    private const OUTSIDER_FIELDS = ['user', 'unauthuser', 'xauthuser', 'srcname', 'dstname', 'hostname', 'qname', 'url', 'agent', 'referralurl', 'filename', 'group'];

    /**
     * FortiOS logs are strictly key="value". Parsing them and matching ONE NAMED
     * FIELD is the difference between a rule and a coincidence.
     *
     * Matching the raw line let a pattern span two unrelated fields. A FortiAnalyzer
     * connection failure —
     *
     *   logdesc="FortiAnalyzer connection failed" status="failure"
     *   reason="oftp login data updated for reconnecting" msg="Failed to ..."
     *
     * — matched /(update|signature).{0,30}(failed|failure)/ by taking "update" from
     * the REASON and "Failed" from the MSG, and raised "FortiGuard signature update
     * failed — AV/IPS definitions are going stale" on a firewall whose signatures
     * were fine. It could never clear either: FortiAnalyzer retries every few
     * minutes, so the quiet timer reset forever.
     *
     * @return array<string, string>
     */
    public static function parseFields(string $message): array
    {
        // Strict key=value scan. Some fields carry text an outsider chooses (the
        // username of a failed SSL-VPN login, say). A quote inside such a value
        // could otherwise start a fake field ( x" msg="license expired ) that the
        // alarm rules trust. Every field must be key="quoted, \"escapes\" allowed"
        // or key=token, separated by whitespace. A line that breaks that shape
        // or repeats a key is treated as unparseable: no fields, so it raises no
        // alarm. A value with two injected quotes ( x" logdesc="license expired )
        // stays balanced and passes this scan, so shape alone is not enough: a
        // logdesc or msg is also dropped once any quoted field FortiOS does not
        // generate itself has come before it (see GENERATED_FIELDS).
        if (! preg_match('/(?:^|(?<=[\s>]))\w+=/', $message, $start, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $pos = $start[0][1];
        $len = strlen($message);
        $field = '/\G(\w+)=(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s"]+))(?=\s|$)/';

        $out = [];
        $seen = [];
        $tainted = false;
        $msgTrusted = true;
        while ($pos < $len) {
            if (! preg_match($field, $message, $m, 0, $pos)) {
                return [];
            }
            $key = strtolower($m[1]);
            if (isset($seen[$key])) {
                return [];
            }
            $seen[$key] = true;
            $value = ($m[2] ?? '') !== '' ? stripcslashes($m[2]) : ($m[3] ?? '');
            $pos += strlen($m[0]);
            $pos += strspn($message, " \t\r\n", $pos);

            // After a field an outsider can write, a logdesc/msg is not trusted: the
            // rules never see text that could have come from that field.
            if ($tainted && in_array($key, self::RULE_FIELDS, true)) {
                continue;
            }
            if (in_array($key, self::RULE_FIELDS, true) && ! $msgTrusted) {
                continue;
            }
            // An unquoted value has no quote or space, so it cannot carry a fake
            // field; only a quoted value of an unknown field can.
            $quoted = ($m[0][strlen($m[1]) + 1] ?? '') === '"';
            if ($quoted && ! in_array($key, self::GENERATED_FIELDS, true)) {
                $msgTrusted = false;
            }
            $tainted = $tainted || in_array($key, self::OUTSIDER_FIELDS, true);
            $out[$key] = $value;
        }

        return $out;
    }

    /** @return array{key: string, severity: string, description: string}|null */
    private static function matchRule(string $message): ?array
    {
        $fields = self::parseFields($message);

        foreach ((array) config('fortigate.log_rules', []) as $rule) {
            if (empty($rule['match']) || empty($rule['key'])) {
                continue;
            }

            // A rule names the field(s) it reads, defaulting to logdesc — FortiOS's
            // own canonical name for the event. Several may be named, but each is
            // tested SEPARATELY and the whole line never is: matching across the
            // concatenated record is what let "update" from reason= pair with
            // "Failed" from msg= and invent a fault that was not in either.
            foreach ((array) ($rule['field'] ?? 'logdesc') as $name) {
                $subject = $fields[strtolower($name)] ?? '';
                if ($subject === '') {
                    continue;
                }

                // A bad regex in config must not take the syslog listener down with it.
                if (@preg_match($rule['match'], $subject) === 1) {
                    return [
                        'key' => $rule['key'],
                        'severity' => $rule['severity'] ?? 'warning',
                        'description' => $rule['description'] ?? $rule['key'],
                    ];
                }
            }
        }

        return null;
    }
}
