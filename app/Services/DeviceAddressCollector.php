<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceHardwareAddress;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads each managed device's own interface hardware addresses (IF-MIB
 * ifPhysAddress) over the SNMP credentials Nodus already holds for it.
 *
 * The answer comes from the device itself, over an authenticated session to its
 * management address. That is the difference from ARP or LLDP, where the address is
 * whatever something on the wire claims.
 */
class DeviceAddressCollector
{
    private const OID_IF_PHYS_ADDRESS = '.1.3.6.1.2.1.2.2.1.6';

    /** Rows of a device that stopped answering are dropped after this long. */
    private const KEEP_DAYS = 30;

    /**
     * @param  callable(Device, string): string  $walker  Raw `snmpwalk -On` stdout for an OID.
     */
    public function __construct(private $walker) {}

    /** @param  (callable(Device):void)|null  $onProgress  heartbeat for the poll loop */
    public function collectAll(?callable $onProgress = null): int
    {
        $stored = 0;
        Device::query()->whereNotNull('snmp_version')->get()->each(function (Device $device) use (&$stored, $onProgress) {
            try {
                $stored += $this->collect($device);
            } catch (Throwable $e) {
                Log::warning("Hardware address read failed for device {$device->id}: ".\App\Support\ProcessError::safe($e->getMessage()));
            }
            if ($onProgress) {
                $onProgress($device);
            }
        });
        DeviceHardwareAddress::where('last_seen_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return $stored;
    }

    /** @return int addresses stored for the device */
    public function collect(Device $device): int
    {
        $now = now();
        $rows = [];
        foreach ($this->parse(($this->walker)($device, self::OID_IF_PHYS_ADDRESS)) as $ifIndex => $mac) {
            // Many interfaces share one address (every unit of a port); keep the lowest index.
            $rows[$mac] ??= ['device_id' => $device->id, 'mac' => $mac, 'if_index' => $ifIndex, 'first_seen_at' => $now, 'last_seen_at' => $now];
        }
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            DeviceHardwareAddress::upsert($chunk, ['device_id', 'mac'], ['if_index', 'last_seen_at']);
        }
        // The device answered: what it no longer reports is no longer its own. An
        // empty answer is a failed read, not a device without interfaces, so it
        // removes nothing; such rows age out of use on their own (see EndpointWatch).
        if ($rows !== []) {
            DeviceHardwareAddress::where('device_id', $device->id)->whereNotIn('mac', array_keys($rows))->delete();
        }

        return count($rows);
    }

    /** @return array<int, string> ifIndex => MAC, upper case with colons */
    private function parse(string $output): array
    {
        $out = [];
        foreach (explode("\n", $output) as $line) {
            // "Hex-STRING: 00 11 22 33 44 55" or "STRING: 0:11:22:33:44:55". The label is
            // optional but must hold a letter, or the first octet would be read as one.
            if (! preg_match('/2\.2\.1\.6\.(\d+)\s*=\s*(?:[\w-]*[A-Za-z][\w-]*:\s+)?([0-9A-Fa-f\s:]+)$/', trim($line), $m)) {
                continue;
            }
            $octets = preg_split('/[\s:]+/', trim($m[2]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($octets) !== 6 || array_filter($octets, fn ($o) => ! preg_match('/^[0-9A-Fa-f]{1,2}$/', $o)) !== []) {
                continue;
            }
            $mac = strtoupper(implode(':', array_map(fn ($o) => str_pad($o, 2, '0', STR_PAD_LEFT), $octets)));
            // Loopbacks and tunnels report an empty or all-zero address.
            if (Ipam::isIncomplete($mac) || $mac === '00:00:00:00:00:00') {
                continue;
            }
            // Only an address that can belong to one box is worth recognising it by.
            // A made-up (locally administered) or group address, or a virtual-router
            // address shared by design (VRRP 00:00:5E:00:01:xx, HSRP 00:00:0C:07:AC:xx),
            // is left for a person to accept by hand.
            if ((hexdec(substr($mac, 0, 2)) & 0x03) !== 0 || str_starts_with($mac, '00:00:5E:00') || str_starts_with($mac, '00:00:0C:07:AC') || str_starts_with($mac, '00:00:0C:9F:F')) {
                continue;
            }
            $out[(int) $m[1]] = $mac;
        }

        return $out;
    }
}
