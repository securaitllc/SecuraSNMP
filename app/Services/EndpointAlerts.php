<?php

namespace App\Services;

use App\Models\EndpointAlert;
use App\Models\Site;
use Carbon\CarbonInterface;

/**
 * Turns the endpoint watch into something that tells somebody.
 *
 * An alert is open while an endpoint is on the network and is either marked
 * unauthorized or new since its site was baselined. It closes by itself when the
 * endpoint leaves or is judged. Unreviewed endpoints never alert: a site with no
 * baseline has nothing to compare against, and saying so is the page's job.
 *
 * These are not device alarms. Those come from SNMP on managed devices, carry ticket
 * numbers and follow the alarm lifecycle; an endpoint is none of that.
 *
 * One notification per site and kind per pass, however many endpoints it covers, so a
 * Monday morning of laptops is one message. An endpoint that leaves and comes back is
 * the same alert reopened, and is announced again only after a quiet spell.
 */
class EndpointAlerts
{
    /** Hours before the same endpoint is announced again. */
    private const RENOTIFY_HOURS = ['unauthorized' => 24, 'new' => 168, 'hotspot' => 24];

    private const SEVERITY = ['unauthorized' => 'critical', 'new' => 'warning', 'hotspot' => 'critical'];

    private const LISTED = 15;

    public function __construct(private EndpointWatch $watch, private ForeignAddresses $foreign) {}

    /** @return array{opened:int, resolved:int, notified:int} */
    public function reconcile(?CarbonInterface $now = null): array
    {
        $now ??= now();

        $wanted = [];
        foreach ($this->watch->survey(null, $now)['rows'] as $r) {
            if ($r['status'] === 'unauthorized' || $r['status'] === 'new') {
                $wanted["{$r['site_id']}|{$r['mac']}|{$r['status']}"] = $r;
            }
        }

        // A device sharing a connection onto the LAN, or handing out addresses on it,
        // seen within the last day. Carried-over and stray addresses are listed on the
        // page but do not alert: they are not an open door by themselves.
        $hotspots = [];
        foreach ($this->foreign->find(null, $now)['rows'] as $f) {
            if ($f['alert_seen_at'] !== null && \Illuminate\Support\Carbon::parse($f['alert_seen_at'])->gte($now->copy()->subDay())) {
                $hotspots["{$f['site_id']}|{$f['mac']}|hotspot"] = $f + ['status' => 'hotspot'];
            }
        }

        $resolved = 0;
        foreach (EndpointAlert::whereNull('resolved_at')->get() as $a) {
            if ($a->kind === 'hotspot' && ! isset($hotspots["{$a->site_id}|{$a->mac}|hotspot"])) {
                $a->update(['resolved_at' => $now]);
                $resolved++;

                continue;
            }
            if ($a->kind === 'hotspot') {
                continue;
            }
            if (! isset($wanted["{$a->site_id}|{$a->mac}|{$a->kind}"])) {
                $a->update(['resolved_at' => $now]);
                $resolved++;
            }
        }

        $opened = 0;
        $announce = []; // "site|kind" => list of alerts
        foreach (array_merge($this->watch->withAddresses(array_values($wanted)), array_values($hotspots)) as $r) {
            $alert = EndpointAlert::firstOrNew(['site_id' => $r['site_id'], 'mac' => $r['mac'], 'kind' => $r['status']]);
            $wasOpen = $alert->exists && $alert->resolved_at === null;
            $alert->fill([
                'vendor' => $r['vendor'], 'ip' => $r['ip'], 'device_id' => $r['device_id'],
                'device_name' => $r['device_name'], 'interface_name' => $r['interface_name'], 'vlan' => $r['vlan'],
                'resolved_at' => null,
            ]);
            if (! $wasOpen) {
                $alert->opened_at = $now;
                $opened++;
            }

            $quiet = $alert->notified_at === null
                || $alert->notified_at->lte($now->copy()->subHours(self::RENOTIFY_HOURS[$r['status']]));
            // Announced means this occurrence was: a return inside the quiet spell is
            // held back, not dropped, and is said once the spell ends if it is still here.
            $announced = $alert->notified_at !== null && $alert->notified_at->gte($alert->opened_at);
            if (! $announced && $quiet) {
                $alert->notified_at = $now;
                $announce["{$r['site_id']}|{$r['status']}"][] = $alert;
            }
            $alert->save();
        }

        $sites = Site::whereIn('id', array_map(fn ($k) => (int) explode('|', $k)[0], array_keys($announce)))->pluck('name', 'id');
        foreach ($announce as $key => $alerts) {
            [$siteId, $kind] = explode('|', $key);
            $this->announce((int) $siteId, $sites[(int) $siteId] ?? "site {$siteId}", $kind, $alerts);
        }

        return ['opened' => $opened, 'resolved' => $resolved, 'notified' => count($announce)];
    }

    /** @param  list<EndpointAlert>  $alerts */
    private function announce(int $siteId, string $siteName, string $kind, array $alerts): void
    {
        $n = count($alerts);
        if ($kind === 'hotspot') {
            $lines = array_map(fn (EndpointAlert $a) => sprintf(
                '%s  %s  holds %s  on %s %s',
                $a->mac, $a->vendor ?: 'unknown maker', $a->ip ?: '?', $a->device_name ?: 'unknown switch', $a->interface_name ?: '',
            ), array_slice($alerts, 0, self::LISTED));
            AlertNotifier::dispatch('open', 'critical',
                ($n === 1 ? 'A device is' : "{$n} devices are")." sharing a connection onto the LAN at {$siteName}",
                "These hold addresses from a personal-hotspot or connection-sharing range while plugged into the site network. That is a second way in and out of the network that no firewall sees. Find the device and turn the sharing off.\n\n".implode("\n", $lines),
                ['type' => 'endpoint', 'kind' => $kind, 'count' => $n, 'site' => $siteName], null, $siteId);

            return;
        }

        $what = $kind === 'unauthorized'
            ? ($n === 1 ? 'An unauthorized device is' : "{$n} unauthorized devices are").' on the network'
            : ($n === 1 ? 'A new device' : "{$n} new devices").' appeared';

        $lines = array_map(fn (EndpointAlert $a) => sprintf(
            '%s  %s  on %s %s  VLAN %s  %s',
            $a->mac, $a->vendor ?: 'unknown maker', $a->device_name ?: 'unknown switch',
            $a->interface_name ?: '', $a->vlan ?: '-', $a->ip ?: 'no address seen',
        ), array_slice($alerts, 0, self::LISTED));
        if ($n > self::LISTED) {
            $lines[] = '… and '.($n - self::LISTED).' more.';
        }

        $body = ($kind === 'unauthorized'
            ? "These were marked as not allowed and a switch is reporting them again.\n\n"
            : "These were not on the site when it was baselined. Mark each one Known or Unauthorized on the Unknown Devices page.\n\n")
            .implode("\n", $lines);

        AlertNotifier::dispatch('open', self::SEVERITY[$kind], "{$what} at {$siteName}", $body, [
            'type' => 'endpoint', 'kind' => $kind, 'count' => $n, 'site' => $siteName,
            'macs' => array_map(fn (EndpointAlert $a) => $a->mac, array_slice($alerts, 0, self::LISTED)),
        ], null, $siteId);
    }
}
