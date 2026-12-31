<?php

namespace App\Services;

use App\Jobs\ReassessDeviceVulnerabilities;
use App\Models\Device;
use App\Models\DeviceHardwareChange;
use App\Models\DeviceMetricHistory;
use Illuminate\Support\Facades\Log;

/**
 * Enriches a device's hardware identity (model, serial number, OS version) over
 * SNMP. The device-reachability monitor is ICMP-only and the health poller only
 * reads utilisation counters, so nothing else fills these in — an imported
 * switch keeps its placeholder model ("Unknown") forever without this.
 *
 * Reads the vendor-neutral ENTITY-MIB first (entPhysicalModelName /
 * entPhysicalSerialNum), then falls back to parsing sysDescr, which on Junos
 * carries both the chassis model and the JUNOS version.
 *
 * Only blank/placeholder fields are written, so a value set by hand or by
 * discovery is never clobbered.
 */
class SnmpIdentityPoller
{
    /**
     * How often identity is re-read, for every device — including one whose model,
     * serial and OS are all already known. Hardware gets swapped behind an IP, and
     * a record that can only ever be written once cannot notice.
     */
    public const REFRESH_HOURS = 1;

    private const OID_SYS_DESCR = '.1.3.6.1.2.1.1.1';                 // sysDescr

    private const OID_ENT_MODEL = '.1.3.6.1.2.1.47.1.1.1.1.13';       // entPhysicalModelName

    private const OID_ENT_SERIAL = '.1.3.6.1.2.1.47.1.1.1.1.11';      // entPhysicalSerialNum

    private const OID_ENT_SWREV = '.1.3.6.1.2.1.47.1.1.1.1.10';       // entPhysicalSoftwareRev

    private const OID_ENT_CLASS = '.1.3.6.1.2.1.47.1.1.1.1.5';        // entPhysicalClass, chassis = 3

    // Silver Peak EdgeConnect (ECOS) does not populate ENTITY-MIB — those OIDs
    // return "No Such Object". Its identity lives under the SILVERPEAK-MGMT-MIB
    // system group (the same vendor OIDs the interface poller already uses).
    // The whole system group in one walk — spsSystemSWVersion(.1), model(.2),
    // serial(.6) arrive together, so a flaky appliance can't return the model while
    // dropping the version scalar.
    private const OID_SP_GROUP = '.1.3.6.1.4.1.23867.3.1.1.1';

    // FORTINET-FORTIGATE-MIB fgSysVersion — "v7.2.10,build1706,240918 (GA.M)".
    // Confirmed answering on all three Massey firewalls by `fortigate:probe`.
    private const OID_FGT_VERSION = '.1.3.6.1.4.1.12356.101.4.1.1.0';

    /** @param callable(Device, string): string $walker Returns raw snmpwalk stdout for an OID. */
    public function __construct(private $walker) {}

    public function poll(Device $device): void
    {
        // Identity enrichment is triggered by a MISSING model — the primary
        // identity field. Serial and OS version are grabbed opportunistically in
        // that same pass, but are best-effort: many devices simply don't expose
        // them, so we must NOT keep re-walking every cycle chasing a field the
        // agent will never return. Once the model is known, this device is done.
        //
        // (This guard is the fix for a health-loop snmpwalk storm: requiring all
        // three fields meant every device lacking a serial or OS re-ran 3 blocking
        // walks every cycle forever, saturating the box.)
        //
        // Exception: an EdgeConnect that has a model but no os_version. Its version
        // scalar is flaky, so it was captured as model-only and then never retried —
        // 113 of 130 appliances sat unassessable. Keep polling silverpeak until the
        // version lands (one cheap group walk + a sysDescr fallback that always
        // answers), after which model+version are set and it is done for good.
        // Identity is complete only when model, serial AND OS are all known. It used
        // to be gated on the MODEL alone, which meant a model typed into the add form
        // made the poller think it was done and return before ever walking for the
        // serial or OS — a hand-entered model silently disabled discovery. Now we keep
        // trying until every field lands (or the agent clearly won't give it).
        // A recovery re-opens identity even when every field is already known. The
        // device was away; the hardware behind the IP may now be a different unit (an
        // SD-WAN migration, a switch swap, an RMA). DeviceMonitor stamps this when an
        // unreachable alarm actually clears. See recheckIdentity().
        $recheck = $device->identity_recheck_at !== null;

        // ONE gate, for complete and incomplete identity alike.
        //
        // A complete identity used to return here for good, and the only thing that
        // ever reopened it was a recovery — so a unit swapped at the same IP that
        // never dropped ICMP long enough to raise and clear an alarm kept the dead
        // box's serial on the record indefinitely. There was no ceiling on how wrong
        // the inventory could get.
        //
        // The original storm this guard was written against came from re-walking
        // every 5-minute health cycle; hourly is twelve times less and is bounded by
        // the same ICMP gate and 30s walk cap below. A recheck is a one-shot and
        // bypasses the throttle — it would otherwise be swallowed for the whole
        // window, which is exactly when an engineer swaps hardware.
        if (! $recheck && $device->identity_attempted_at
            && $device->identity_attempted_at->gt(now()->subHours(self::REFRESH_HOURS))) {
            return;
        }

        // Don't spend blocking SNMP walks on a device that isn't answering ICMP —
        // it would just time out. Retry once it's reachable again. (A device never
        // yet pinged has no row and is treated as not-yet-reachable.)
        $lastPing = DeviceMetricHistory::where('device_id', $device->id)
            ->latest('recorded_at')
            ->value('response_time_ms');
        if ($lastPing === null) {
            return;
        }

        if ($device->vendor === 'silverpeak') {
            [$model, $serial, $osVersion] = $this->silverpeakIdentity($device);
        } elseif ($device->vendor === 'fortigate') {
            // FortiOS keeps its version in the Fortinet enterprise tree. Without this
            // branch a FortiGate fell through to the Juniper-shaped sysDescr parse,
            // which never matches, so os_version was never read and — worse — never
            // CORRECTED. AZR-FW01 carried HQ-FW's "v7.4.12,build2902,260505" while
            // actually running v7.2.10, and no poll could ever notice: the field only
            // moves when the agent returns something, and nothing ever did.
            $sysDescr = $this->sysDescr($device);
            $model = $this->firstNonEmpty(($this->walker)($device, self::OID_ENT_MODEL)) ?? $this->modelFromSysDescr($sysDescr);
            $serial = $this->firstNonEmpty(($this->walker)($device, self::OID_ENT_SERIAL));
            $osVersion = $this->firstNonEmpty(($this->walker)($device, self::OID_FGT_VERSION));
        } else {
            $sysDescr = $this->sysDescr($device);
            $model = $this->firstNonEmpty(($this->walker)($device, self::OID_ENT_MODEL)) ?? $this->modelFromSysDescr($sysDescr);
            $serial = $this->firstNonEmpty(($this->walker)($device, self::OID_ENT_SERIAL));
            // OS version is normally in sysDescr, but a switch can override sysDescr
            // (e.g. `set snmp description <hostname>`), which strips the JUNOS string.
            // Fall back to ENTITY-MIB entPhysicalSoftwareRev — the running software
            // rev, which the description override can't touch.
            $osVersion = $this->osFromSysDescr($sysDescr)
                ?? $this->junosVersionFromWalk(
                    ($this->walker)($device, self::OID_ENT_SWREV),
                    fn (): string => ($this->walker)($device, self::OID_ENT_CLASS),
                );
        }

        // Stamp the attempt so the throttle above can pace the next retry.
        $update = ['identity_attempted_at' => now()];
        if (! $this->isSet($device->model) && $this->isSet($model)) {
            $update['model'] = $model;
        }
        if (! $this->isSet($device->serial_number) && $this->isSet($serial)) {
            $update['serial_number'] = $serial;
        }
        if (! $this->isSet($device->os_version) && $this->isSet($osVersion)) {
            $update['os_version'] = $osVersion;
        }

        // Compare on EVERY pass, not only after a recovery. Reading the serial hourly
        // and then not looking at it would leave the inventory exactly as wrong as
        // before, just more expensively.
        $update += $this->recheckIdentity($device, $model, $serial, $osVersion, $recheck);

        $wasVersion = (string) $device->os_version;

        if ($update !== []) {
            $device->forceFill($update)->save();
        }

        // AFTER the write, never before: the job re-judges this device against the
        // firmware on its record, so dispatching mid-method would have it read the
        // version we were in the middle of replacing.
        //
        // The CVE catalog scan runs daily, so an upgrade used to leave findings
        // standing against the release the box had already left — 48 of them on one
        // firewall, each stamped with a version it no longer ran. The scanner
        // resolves those on its own; it simply had to be asked, and a version change
        // is the moment worth asking.
        if ($wasVersion !== '' && $wasVersion !== (string) $device->os_version) {
            ReassessDeviceVulnerabilities::dispatch($device->id);
        }
    }

    /**
     * Post-recovery identity re-read: the one place allowed to OVERWRITE identity.
     *
     * Only a value the agent actually returned can replace a known one — a blank, a
     * timeout or an "Unknown" placeholder must never erase good inventory data (this
     * gear is documented to drop SNMP responses under memory pressure, so a silent
     * empty answer is normal and means "no answer", not "no serial").
     *
     * If nothing usable came back, the recheck flag is deliberately LEFT SET so the
     * next cycle tries again; it clears only once the device has actually answered.
     *
     * A changed serial is a hardware replacement. It is recorded as one — the outgoing
     * serial is kept in `previous_serial_number` with the date — because an inventory
     * value that changes silently is a story nobody can reconstruct three months later
     * when someone asks which unit was in that rack.
     *
     * @return array<string, mixed>
     */
    private function recheckIdentity(Device $device, ?string $model, ?string $serial, ?string $osVersion, bool $force): array
    {
        $answered = $this->isSet($model) || $this->isSet($serial) || $this->isSet($osVersion);
        if (! $answered) {
            return [];
        }

        $update = $device->identity_recheck_at !== null ? ['identity_recheck_at' => null] : [];

        $swapped = $this->isSet($serial) && $this->isSet($device->serial_number)
            && strcasecmp(trim($serial), trim($device->serial_number)) !== 0;

        if ($swapped) {
            $update['previous_serial_number'] = $device->serial_number;
            $update['hardware_changed_at'] = now();
            $update['serial_number'] = $serial;

            DeviceHardwareChange::record($device, 'serial_number', $device->serial_number, $serial);

            Log::info('Device hardware replaced', [
                'device_id' => $device->id,
                'name' => $device->name,
                'ip' => $device->ip_address,
                'was' => $device->serial_number,
                'now' => $serial,
            ]);
        }

        // A model is the one identity field an operator types by hand, so it is only
        // overwritten when the evidence says the box itself changed: a different
        // serial, or an explicit post-recovery recheck. Taking it on every hourly
        // pass would quietly undo a correction someone made in the UI.
        if ($this->isSet($model) && ($swapped || $force)) {
            DeviceHardwareChange::record($device, 'model', $device->model, $model);
            $update['model'] = $model;
        }

        // OS version is expected to move — a firmware upgrade is a real event and
        // worth a trail entry — so it is taken whenever the agent returns it.
        if ($this->isSet($osVersion)) {
            DeviceHardwareChange::record($device, 'os_version', $device->os_version, $osVersion);
            $update['os_version'] = $osVersion;
        }

        return $update;
    }

    /** A value counts as unset when it's null, blank, or the "Unknown" import placeholder. */
    private function isSet(?string $v): bool
    {
        return $v !== null && trim($v) !== '' && strtolower(trim($v)) !== 'unknown';
    }

    /**
     * Silver Peak EdgeConnect identity — model, serial and ECOS version from the
     * SILVERPEAK-MGMT-MIB system group (ECOS does not populate ENTITY-MIB).
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} [model, serial, osVersion]
     */
    private function silverpeakIdentity(Device $device): array
    {
        // One walk of the SILVERPEAK-MGMT system group. Reading the three scalars
        // separately let a device answer the model but silently drop the version
        // scalar under high memory — which left 113 of 130 EdgeConnects with a model
        // but no os_version in production.
        $rows = $this->indexBySuffix(($this->walker)($device, self::OID_SP_GROUP));

        // The serial OID returns a dashed MAC (00-1B-BC-2F-58-30); the appliance's
        // own GUI shows it without separators (001BBC2F5830) — store that form.
        $serial = $rows['6'] ?? null;
        if ($serial !== null) {
            $serial = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $serial));
        }

        // Fallback: the ECOS release is also carried in sysDescr ("… ECOS
        // 9.3.8.1_96913 …"), the standard OID these appliances answer reliably even
        // when the enterprise scalar is dropped — so version stops going missing.
        $version = $rows['1'] ?? null;
        if (! $this->isSet($version)) {
            $sysDescr = $this->sysDescr($device);
            if (preg_match('/ECOS\s+([\w.\-]+)/i', $sysDescr, $m)) {
                $version = $m[1];
            }
        }

        return [$rows['2'] ?? null, $serial, $version];
    }

    /**
     * Map SILVERPEAK-MGMT system-group rows to suffix => value, e.g. the ".1.0" row
     * (version) to "1". Skips SNMP "not found" sentinels.
     *
     * @return array<string, string>
     */
    private function indexBySuffix(string $walk): array
    {
        $out = [];
        // Rows, not lines: a line feed inside a value must not start a row of its own.
        foreach (HealthPoller::walkRows($walk) as $line) {
            if (preg_match('/^[^\s="]*23867\.3\.1\.1\.1\.(\d+)\.0\s*=\s*\w[\w-]*:\s*"?(.*?)"?\s*$/', $line, $m)) {
                $value = trim($m[2]);
                if ($value !== '' && ! $this->isSnmpError($value)) {
                    $out[$m[1]] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * The whole sysDescr on one line. It is a single value, and some agents send it
     * over several lines, so every line of the answer belongs to it. The release
     * can be on a later line.
     */
    private function sysDescr(Device $device): string
    {
        $raw = trim(($this->walker)($device, self::OID_SYS_DESCR));
        $value = preg_replace('/^\S+\s*=\s*(?:[A-Za-z0-9-]+:\s*)?/', '', $raw);
        if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
            $value = substr($value, 1, -1);
        }

        return trim(preg_replace('/\s+/', ' ', $value));
    }

    /** First non-empty, non-error value in a walked table (the chassis row on most gear). */
    private function firstNonEmpty(string $walk): ?string
    {
        foreach (HealthPoller::parseWalk($walk) as $v) {
            $v = trim($v);
            // An agent that lacks the OID answers with a sentinel string, not an
            // empty row — never treat that as a real value.
            if ($v !== '' && ! $this->isSnmpError($v)) {
                return $v;
            }
        }

        return null;
    }

    /** True for SNMP "not found" sentinels (No Such Object/Instance, end of MIB). */
    private function isSnmpError(string $v): bool
    {
        return (bool) preg_match('/No Such (Object|Instance)|No more variables|End of MIB/i', $v);
    }

    /**
     * Junos sysDescr: "Juniper Networks, Inc. ex4300-48t Ethernet Switch, kernel
     * JUNOS 18.4R2-S3.3 ...". The model is the token after the vendor phrase.
     */
    private function modelFromSysDescr(string $sysDescr): ?string
    {
        if (preg_match('/Juniper Networks,?\s*Inc\.?\s+([A-Za-z0-9][\w-]+)/i', $sysDescr, $m)) {
            return strtoupper($m[1]);
        }

        return null;
    }

    /** Pull the JUNOS release string ("18.4R2-S3.3") out of sysDescr. */
    private function osFromSysDescr(string $sysDescr): ?string
    {
        if (preg_match('/JUNOS[:\s]+([\w.\-]+)/i', $sysDescr, $m)) {
            return rtrim($m[1], '.,');
        }

        return null;
    }

    /**
     * Find a JUNOS version among entPhysicalSoftwareRev entries. The rev is a bare
     * version ("21.4R3-S2.6", "15.1X53-D58.3"); hardware revs ("REV 05", "1.0") are
     * skipped.
     *
     * A line card or module can carry a release-shaped revision of its own, so the
     * first match is not trusted. When every match agrees, that is the release.
     * When they differ, the chassis row decides, and with no chassis match the
     * version stays unknown.
     *
     * @param  callable(): string  $classWalk  entPhysicalClass walk, read only when rows differ
     */
    private function junosVersionFromWalk(string $walk, callable $classWalk): ?string
    {
        $found = [];
        foreach (HealthPoller::parseWalk($walk) as $index => $v) {
            if (preg_match('/(\d+\.\d+[A-Z]\d+[\w.\-]*)/', trim($v), $m)) {
                $found[$index] = rtrim($m[1], '.,');
            }
        }
        if (count(array_unique($found)) <= 1) {
            return $found === [] ? null : reset($found);
        }

        foreach (HealthPoller::parseWalk($classWalk()) as $index => $class) {
            $isChassis = (preg_match('/\((\d+)\)/', $class, $m) ? (int) $m[1] : (int) $class) === 3;
            if ($isChassis && isset($found[$index])) {
                return $found[$index];
            }
        }

        return null;
    }
}
