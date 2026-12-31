<?php

namespace App\Services;

use App\Models\Circuit;
use App\Models\CircuitAlert;
use App\Models\CircuitIspTicket;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceAlarmOccurrence;
use App\Models\MaintenanceWindow;
use App\Models\Site;
use App\Models\Tunnel;
use App\Models\TunnelAlert;
use App\Support\OpsTime;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Live, on-demand reports. Availability is computed from INFRASTRUCTURE outage
 * spans (circuits, device reachability, SD-WAN tunnels) — never from access-port
 * interface flapping, which reflects users unplugging laptops for meetings, not a
 * real outage, and so can't be counted as an SLA breach.
 *
 * Each report declares its FULL set of columns; the caller picks which fields to
 * include. Every report returns the same shape — {title, columns, rows, summary}
 * — so the report page and the spreadsheet export are one generic codepath.
 */
class ReportService
{
    /** Addresses one MAC must not hold: past this it is distorting a subnet's occupancy. */
    private const MAC_ADDRESS_FLOOD = 20;

    public const TYPES = [
        'circuit-availability' => 'Circuit / WAN Availability',
        'device-availability' => 'Device Availability',
        'tunnel-availability' => 'Tunnel / SD-WAN Availability',
        'alarm-summary' => 'Alarm & Incident Summary',
        'device-inventory' => 'Device Inventory',
        'circuit-contracts' => 'Circuit Contracts',
        'site-leases' => 'Site Leases',
        'circuit-inventory' => 'Circuit Inventory',
        'isp-tickets' => 'ISP Tickets',
        'sites-nearby' => 'Sites Near a Location',
        'duplicate-macs' => 'Duplicate MAC Addresses',
        'headerless-packets' => 'Headerless Packets by Port',
        'dia-backup' => 'DIA vs Backup Circuit',
    ];

    /** Column catalogue per report: key, label, optional align, and default-on. */
    private const COLUMNS = [
        'circuit-availability' => [
            ['key' => 'name', 'label' => 'Circuit', 'default' => true],
            ['key' => 'scope', 'label' => 'Site', 'default' => true],
            ['key' => 'isp_name', 'label' => 'ISP', 'default' => true],
            ['key' => 'circuit_type', 'label' => 'Type', 'default' => true],
            ['key' => 'measured', 'label' => 'Measured', 'default' => true],
            ['key' => 'uptime_pct', 'label' => 'Uptime %', 'align' => 'end', 'default' => true],
            ['key' => 'downtime_min', 'label' => 'Downtime (min)', 'align' => 'end', 'default' => true],
            ['key' => 'incidents', 'label' => 'Outages', 'align' => 'end', 'default' => true],
            ['key' => 'mttr_min', 'label' => 'MTTR (min)', 'align' => 'end', 'default' => true],
            ['key' => 'sla_target', 'label' => 'SLA target %', 'align' => 'end', 'default' => true],
            ['key' => 'sla_status', 'label' => 'SLA', 'default' => true],
            ['key' => 'downtime_budget_min', 'label' => 'Downtime budget (min)', 'align' => 'end', 'default' => false],
            ['key' => 'budget_used_pct', 'label' => 'Budget used %', 'align' => 'end', 'default' => false],
        ],
        'device-availability' => [
            ['key' => 'name', 'label' => 'Device', 'default' => true],
            ['key' => 'scope', 'label' => 'Site', 'default' => true],
            ['key' => 'uptime_pct', 'label' => 'Uptime %', 'align' => 'end', 'default' => true],
            ['key' => 'downtime_min', 'label' => 'Downtime (min)', 'align' => 'end', 'default' => true],
            ['key' => 'incidents', 'label' => 'Outages', 'align' => 'end', 'default' => true],
            ['key' => 'mttr_min', 'label' => 'MTTR (min)', 'align' => 'end', 'default' => true],
            ['key' => 'sla_target', 'label' => 'SLA target %', 'align' => 'end', 'default' => true],
            ['key' => 'sla_status', 'label' => 'SLA', 'default' => true],
            ['key' => 'downtime_budget_min', 'label' => 'Downtime budget (min)', 'align' => 'end', 'default' => false],
            ['key' => 'budget_used_pct', 'label' => 'Budget used %', 'align' => 'end', 'default' => false],
        ],
        'tunnel-availability' => [
            ['key' => 'name', 'label' => 'Tunnel', 'default' => true],
            ['key' => 'scope', 'label' => 'Device', 'default' => true],
            ['key' => 'uptime_pct', 'label' => 'Uptime %', 'align' => 'end', 'default' => true],
            ['key' => 'downtime_min', 'label' => 'Downtime (min)', 'align' => 'end', 'default' => true],
            ['key' => 'incidents', 'label' => 'Outages', 'align' => 'end', 'default' => true],
            ['key' => 'mttr_min', 'label' => 'MTTR (min)', 'align' => 'end', 'default' => true],
            ['key' => 'sla_target', 'label' => 'SLA target %', 'align' => 'end', 'default' => true],
            ['key' => 'sla_status', 'label' => 'SLA', 'default' => true],
            ['key' => 'downtime_budget_min', 'label' => 'Downtime budget (min)', 'align' => 'end', 'default' => false],
            ['key' => 'budget_used_pct', 'label' => 'Budget used %', 'align' => 'end', 'default' => false],
        ],
        'alarm-summary' => [
            ['key' => 'severity', 'label' => 'Severity', 'default' => true],
            ['key' => 'count', 'label' => 'Alarms', 'align' => 'end', 'default' => true],
            ['key' => 'open', 'label' => 'Still open', 'align' => 'end', 'default' => true],
            ['key' => 'total_min', 'label' => 'Total duration (min)', 'align' => 'end', 'default' => true],
            ['key' => 'mean_min', 'label' => 'Mean duration (min)', 'align' => 'end', 'default' => true],
        ],
        'device-inventory' => [
            ['key' => 'name', 'label' => 'Device Name', 'default' => true],
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'site_address', 'label' => 'Site Address', 'default' => false],
            ['key' => 'vendor', 'label' => 'Vendor', 'default' => true],
            ['key' => 'model', 'label' => 'Model', 'default' => true],
            ['key' => 'os_version', 'label' => 'OS Version', 'default' => true],
            ['key' => 'ip_address', 'label' => 'IP Address', 'default' => true],
            ['key' => 'serial_number', 'label' => 'Serial', 'default' => true],
            ['key' => 'role', 'label' => 'Role', 'default' => false],
            ['key' => 'status', 'label' => 'Admin Status', 'default' => true],
            ['key' => 'snmp_version', 'label' => 'SNMP', 'default' => false],
            ['key' => 'ha_group', 'label' => 'HA Group', 'default' => false],
            ['key' => 'next_hop_ip', 'label' => 'Next-hop', 'default' => false],
        ],
        'circuit-contracts' => [
            ['key' => 'name', 'label' => 'Circuit', 'default' => true],
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'isp_name', 'label' => 'ISP', 'default' => true],
            ['key' => 'install_date', 'label' => 'Installed', 'default' => true],
            ['key' => 'contract_end_date', 'label' => 'ISP Contract Ends', 'default' => true],
            ['key' => 'days_to_expiry', 'label' => 'Days Left', 'align' => 'end', 'default' => true],
            ['key' => 'contract_status', 'label' => 'Status', 'default' => true],
            // The renew-or-move call: a contract signed past the site's lease end is
            // a liability if that location is given up. Both end-dates are named in
            // full — "Contract Ends" next to "Lease Ends" was read as the same thing.
            ['key' => 'lease_end_date', 'label' => 'Site Lease Ends', 'default' => true],
            ['key' => 'vs_lease', 'label' => 'Contract vs Lease', 'default' => true],
            ['key' => 'term_months', 'label' => 'Term (mo)', 'align' => 'end', 'default' => false],
            ['key' => 'renewals', 'label' => 'Renewals', 'align' => 'end', 'default' => false],
        ],
        'isp-tickets' => [
            ['key' => 'ticket_number', 'label' => 'ISP Ticket', 'default' => true],
            ['key' => 'name', 'label' => 'Circuit', 'default' => true],
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'isp_name', 'label' => 'ISP', 'default' => true],
            ['key' => 'reason', 'label' => 'Raised For', 'default' => true],
            ['key' => 'status', 'label' => 'Status', 'default' => true],
            ['key' => 'opened_at', 'label' => 'Opened', 'default' => true],
            ['key' => 'opened_by', 'label' => 'Opened By', 'default' => true],
            ['key' => 'open_days', 'label' => 'Days Open', 'align' => 'end', 'default' => true],
            ['key' => 'closed_at', 'label' => 'Closed', 'default' => false],
            ['key' => 'closed_by', 'label' => 'Closed By', 'default' => false],
            ['key' => 'note', 'label' => 'Note', 'default' => false],
        ],
        'duplicate-macs' => [
            ['key' => 'mac', 'label' => 'MAC', 'default' => true],
            ['key' => 'finding', 'label' => 'Finding', 'default' => true],
            ['key' => 'vendor', 'label' => 'Vendor', 'default' => true],
            ['key' => 'sites', 'label' => 'Networks', 'align' => 'end', 'default' => true],
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'switch', 'label' => 'Switch', 'default' => true],
            ['key' => 'port', 'label' => 'Port', 'default' => true],
            ['key' => 'vlan', 'label' => 'VLAN', 'default' => true],
            ['key' => 'ip', 'label' => 'Address', 'default' => true],
            ['key' => 'addresses', 'label' => 'IPs here', 'align' => 'end', 'default' => true],
            ['key' => 'last_seen', 'label' => 'Last seen', 'default' => true],
            ['key' => 'ports_total', 'label' => 'Ports at this site', 'align' => 'end', 'default' => false],
        ],
        'headerless-packets' => [
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'switch', 'label' => 'Switch', 'default' => true],
            ['key' => 'port', 'label' => 'Port', 'default' => true],
            ['key' => 'leads_to', 'label' => 'What is on this port', 'default' => true],
            ['key' => 'vlan', 'label' => 'VLAN', 'default' => true],
            ['key' => 'kind', 'label' => 'Packet kind', 'default' => true],
            ['key' => 'addresses', 'label' => 'Packets seen', 'align' => 'end', 'default' => true],
            ['key' => 'polls', 'label' => 'Polls', 'align' => 'end', 'default' => false],
            ['key' => 'first_seen', 'label' => 'First seen', 'default' => true],
            ['key' => 'last_seen', 'label' => 'Last seen', 'default' => true],
        ],
        'sites-nearby' => [
            ['key' => 'run', 'label' => 'Run', 'default' => true],
            ['key' => 'stop', 'label' => 'Stop', 'align' => 'end', 'default' => true],
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'leg_miles', 'label' => 'Leg', 'align' => 'end', 'default' => true],
            ['key' => 'miles', 'label' => 'From origin', 'align' => 'end', 'default' => true],
            ['key' => 'bearing', 'label' => 'Direction', 'default' => true],
            ['key' => 'devices', 'label' => 'Devices', 'align' => 'end', 'default' => true],
            ['key' => 'circuits', 'label' => 'Circuits', 'align' => 'end', 'default' => true],
            ['key' => 'address', 'label' => 'Address', 'default' => true],
            ['key' => 'status', 'label' => 'Status', 'default' => true],
            ['key' => 'coordinates', 'label' => 'Coordinates', 'default' => false],
            ['key' => 'region', 'label' => 'Region', 'default' => false],
        ],
        // Can a site drop its DIA and run on the backup alone? One row per DIA.
        'dia-backup' => [
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'dia', 'label' => 'DIA', 'default' => true],
            ['key' => 'backup', 'label' => 'Backup', 'default' => true],
            ['key' => 'days', 'label' => 'Days Measured', 'align' => 'end', 'default' => true],
            ['key' => 'prevented_hours', 'label' => 'Backup Down, DIA Up (h)', 'align' => 'end', 'default' => true],
            ['key' => 'outages', 'label' => 'Outages', 'align' => 'end', 'default' => true],
            ['key' => 'longest_min', 'label' => 'Longest (min)', 'align' => 'end', 'default' => true],
            ['key' => 'per_year_hours', 'label' => 'Offline per Year Without DIA (h)', 'align' => 'end', 'default' => true],
            ['key' => 'risk', 'label' => 'Risk', 'default' => true],
            ['key' => 'decision', 'label' => 'What it means', 'default' => true],
            ['key' => 'both_down_hours', 'label' => 'Both Down (h)', 'align' => 'end', 'default' => false],
            ['key' => 'degraded_hours', 'label' => 'Backup Packet Loss (h)', 'align' => 'end', 'default' => false],
            ['key' => 'unmonitored_hours', 'label' => 'Backup Not Monitored (h)', 'align' => 'end', 'default' => false],
            ['key' => 'since', 'label' => 'Measured Since', 'default' => false],
            ['key' => 'dia_speed', 'label' => 'DIA Speed', 'default' => false],
            ['key' => 'backup_speed', 'label' => 'Backup Speed', 'default' => false],
        ],
        'site-leases' => [
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'occupancy', 'label' => 'Own or Lease', 'default' => true],
            ['key' => 'lease_end_date', 'label' => 'Site Lease Ends', 'default' => true],
            ['key' => 'days_left', 'label' => 'Days Left', 'align' => 'end', 'default' => true],
            ['key' => 'lease_status', 'label' => 'Status', 'default' => true],
            ['key' => 'circuits', 'label' => 'Circuits', 'align' => 'end', 'default' => true],
            // "Last ISP Contract" read as *final* contract; it is the one running longest.
            ['key' => 'last_contract_end', 'label' => 'ISP Contract Ends', 'default' => true],
            ['key' => 'decision', 'label' => 'What to do', 'default' => true],
            ['key' => 'region', 'label' => 'Region', 'default' => false],
            ['key' => 'lease_notes', 'label' => 'Lease Notes', 'default' => false],
        ],
        // One row per circuit carrying everything you would otherwise open three pages
        // to gather: who sells it, who actually owns the last mile, what it is
        // contracted at, how it is addressed, and how it has ACTUALLY performed over
        // the selected window — the measured figure, not the target it is held to.
        'circuit-inventory' => [
            ['key' => 'site_name', 'label' => 'Site', 'default' => true],
            ['key' => 'name', 'label' => 'Circuit ID', 'default' => true],
            ['key' => 'circuit_type', 'label' => 'Type', 'default' => true],
            ['key' => 'isp_name', 'label' => 'ISP (billed)', 'default' => true],
            ['key' => 'lec_name', 'label' => 'LEC (last mile)', 'default' => true],
            ['key' => 'bandwidth', 'label' => 'Bandwidth', 'default' => true],
            ['key' => 'ip_assignment', 'label' => 'IP Assignment', 'default' => true],
            ['key' => 'subnet', 'label' => 'Subnet', 'default' => true],
            ['key' => 'contract_end_date', 'label' => 'ISP Renewal Due', 'default' => true],
            ['key' => 'current_sla', 'label' => 'Current SLA %', 'align' => 'end', 'default' => true],
            // Off by default: the target is the thing the measured figure is being
            // read AGAINST, so it is available but does not crowd the row.
            ['key' => 'sla_target', 'label' => 'SLA Target %', 'align' => 'end', 'default' => false],
            ['key' => 'sla_status', 'label' => 'Against Target', 'default' => false],
            ['key' => 'downtime_min', 'label' => 'Downtime (min)', 'align' => 'end', 'default' => false],
            ['key' => 'incidents', 'label' => 'Outages', 'align' => 'end', 'default' => false],
            ['key' => 'status', 'label' => 'Status Now', 'default' => false],
            ['key' => 'gateway_ip', 'label' => 'Gateway', 'default' => false],
            ['key' => 'monitored_ip', 'label' => 'Monitored IP', 'default' => false],
            ['key' => 'wan_interface', 'label' => 'WAN Port', 'default' => false],
            ['key' => 'account_number', 'label' => 'Account', 'default' => false],
            ['key' => 'lec_circuit_id', 'label' => 'LEC Circuit ID', 'default' => false],
            ['key' => 'support_phone', 'label' => 'ISP Support', 'default' => false],
            ['key' => 'install_date', 'label' => 'Installed', 'default' => false],
            ['key' => 'days_to_expiry', 'label' => 'Days to Renewal', 'align' => 'end', 'default' => false],
            ['key' => 'site_address', 'label' => 'Site Address', 'default' => false],
        ],
    ];

    /**
     * Severity per lifecycle bucket. Rows carry these under a `_tone` map keyed by
     * column, and the reports table paints any toned cell — so ANY report can mark a
     * value urgent without a bespoke template. `_tone` is not a declared column, so
     * it never renders as one and never reaches the Excel export.
     */
    private const LEASE_TONE = [
        'expired' => 'critical',
        'warning' => 'warning',
        'notice' => 'notice',
        'ok' => null,
        'none' => 'muted',
    ];

    /** Default SLA target by circuit type when a circuit has no explicit override. */
    private const SLA_BY_TYPE = ['fiber' => 99.5, 'cable' => 99.5, 'lte' => 99.5];

    /** Internal fleet SLA target for devices/tunnels (no ISP contract to key off). */
    private const SLA_DEFAULT = 99.9;

    /** @return array{title:string,columns:array,rows:array,summary:array} */
    public function generate(string $type, CarbonInterface $start, CarbonInterface $end, array $filters = []): array
    {
        $built = match ($type) {
            'circuit-availability' => $this->circuitAvailability($start, $end, $filters),
            'device-availability' => $this->deviceAvailability($start, $end, $filters),
            'tunnel-availability' => $this->tunnelAvailability($start, $end, $filters),
            'alarm-summary' => $this->alarmSummary($start, $end, $filters),
            'device-inventory' => $this->deviceInventory($filters),
            'circuit-contracts' => $this->circuitContracts($filters),
            'isp-tickets' => $this->ispTickets($filters),
            'site-leases' => $this->siteLeases($filters),
            'sites-nearby' => $this->sitesNearby($filters),
            'duplicate-macs' => $this->duplicateMacs($filters),
            'headerless-packets' => $this->headerlessPackets($filters),
            'dia-backup' => $this->diaBackup($filters),
            'circuit-inventory' => $this->circuitInventory($start, $end, $filters),
            default => throw new \InvalidArgumentException("Unknown report type: {$type}"),
        };

        return [
            'title' => self::TYPES[$type],
            'columns' => $this->selectColumns($type, $filters['fields'] ?? null),
            'rows' => $built['rows'],
            'summary' => $built['summary'],
        ];
    }

    /** The column catalogue for a report type (for the field picker). */
    public static function fieldsFor(string $type): array
    {
        return self::COLUMNS[$type] ?? [];
    }

    /**
     * Keep only the requested fields (or all defaults when none are specified),
     * in the ORDER the caller asked for — the field builder lets the user drag
     * columns into the order they want them exported.
     */
    private function selectColumns(string $type, ?array $fields): array
    {
        $all = self::COLUMNS[$type] ?? [];
        if ($fields === null || $fields === []) {
            return array_values(array_filter($all, fn ($c) => $c['default'] ?? false));
        }

        $byKey = [];
        foreach ($all as $c) {
            $byKey[$c['key']] = $c;
        }

        $out = [];
        foreach ($fields as $key) {
            if (isset($byKey[$key])) {
                $out[] = $byKey[$key];
            }
        }

        return $out;
    }

    private function circuitAvailability(CarbonInterface $start, CarbonInterface $end, array $filters): array
    {
        // Paused circuits (monitoring_enabled=false) are excluded by default: nothing
        // measures them, so over the full window they would falsely read 100%.
        $circuits = Circuit::where('monitoring_enabled', true)
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('site_id', $id))
            ->with('site')->get();

        // On request, a replaced circuit is shown beside its successor so a location's
        // history is not lost with the carrier change. It is measured only from the
        // window start to the moment it was paused, never blended with the new circuit,
        // and left out of the fleet averages.
        $replaced = empty($filters['include_replaced']) ? collect() : Circuit::where('monitoring_enabled', false)
            ->whereNotNull('monitoring_paused_at')->where('monitoring_paused_at', '>', $start)
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('site_id', $id))
            ->with('site')->get();

        $spans = $this->spansByKey(CircuitAlert::whereIn('circuit_id', $circuits->pluck('id')->merge($replaced->pluck('id')))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start))->get(), 'circuit_id');

        $tz = config('app.display_timezone', 'America/New_York');
        $row = function (Circuit $c, CarbonInterface $until, bool $old) use ($spans, $start, $tz) {
            $avail = $this->fmtAvailability($spans[$c->id] ?? [], $start, $until);
            $target = $c->sla_target_pct ?? (self::SLA_BY_TYPE[$c->circuit_type] ?? self::SLA_DEFAULT);

            return ['name' => $c->circuit_id, 'scope' => $c->site?->name ?? '—',
                'isp_name' => $c->isp_name ?? '—', 'circuit_type' => $c->circuit_type ?? '—',
                'measured' => $old ? 'Replaced. Measured until '.$until->copy()->setTimezone($tz)->format('M j, Y') : 'Whole period']
                + $avail + $this->slaFields($avail['downtime_min'], (float) $target, $this->periodMinutes($start, $until))
                + ($old ? ['_tone' => ['name' => 'muted', 'measured' => 'muted']] : []);
        };

        $rows = $circuits->map(fn (Circuit $c) => $row($c, $end, false))->all();
        $oldRows = $replaced->map(fn (Circuit $c) => $row($c, $c->monitoring_paused_at->min($end), true))->all();

        // KPIs describe the circuits in service; replaced rows are listed, not averaged in.
        $out = $this->availabilityEnvelope($rows);
        if ($oldRows !== []) {
            $out['rows'] = array_merge($out['rows'], $oldRows);
            // Keep a site's old and new circuits together, worst first within the site.
            usort($out['rows'], fn ($a, $b) => [$a['scope'], $a['uptime_pct']] <=> [$b['scope'], $b['uptime_pct']]);
            $out['summary'][] = ['label' => 'Replaced circuits shown', 'value' => (string) count($oldRows)];
        }

        // Fiber against cable is the comparison this report is read for: per transport,
        // the average uptime and the downtime of the average circuit over the window.
        foreach (collect($rows)->groupBy('circuit_type')->sortKeys() as $type => $group) {
            $label = ucfirst((string) $type);
            $out['summary'][] = ['label' => "{$label} avg uptime ({$group->count()})",
                'value' => number_format($group->avg('uptime_pct'), 3).'%'];
            $out['summary'][] = ['label' => "{$label} avg downtime",
                'value' => number_format($group->avg('downtime_min'), 1).' min'];
        }

        return $out;
    }

    private function deviceAvailability(CarbonInterface $start, CarbonInterface $end, array $filters): array
    {
        $devices = Device::where('status', 'active')
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->where('role', $role))
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('site_id', $id))
            ->with('site')->get();

        // From the occurrence history, not the live alarm row: that row is reopened on a
        // recurrence, which used to erase every earlier outage in the window.
        $spans = $this->spansByKey(DeviceAlarmOccurrence::whereIn('device_id', $devices->pluck('id'))
            ->where('alarm_id', DeviceAlarm::UNREACHABLE)
            ->where('started_at', '<=', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start))->get(),
            'device_id');

        // Planned work is not an outage — subtract every window covering each device.
        $maintenance = MaintenanceWindow::spansForDevices($devices, $start, $end);

        $periodMin = $this->periodMinutes($start, $end);
        $rows = $devices->map(function (Device $d) use ($spans, $start, $end, $periodMin, $maintenance) {
            $avail = $this->fmtAvailability($spans[$d->id] ?? [], $start, $end, $maintenance[$d->id] ?? []);

            return ['name' => $d->name, 'scope' => $d->site?->name ?? '—']
                + $avail + $this->slaFields($avail['downtime_min'], self::SLA_DEFAULT, $periodMin);
        })->all();

        return $this->availabilityEnvelope($rows);
    }

    private function tunnelAvailability(CarbonInterface $start, CarbonInterface $end, array $filters): array
    {
        $tunnels = Tunnel::with('device.site')
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->whereHas('device', fn ($d) => $d->where('site_id', $id)))->get();

        $spans = $this->spansByKey(TunnelAlert::whereIn('tunnel_id', $tunnels->pluck('id'))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start))->get(), 'tunnel_id');

        $periodMin = $this->periodMinutes($start, $end);
        $rows = $tunnels->map(function (Tunnel $t) use ($spans, $start, $end, $periodMin) {
            $avail = $this->fmtAvailability($spans[$t->id] ?? [], $start, $end);

            return ['name' => $t->tunnel_name, 'scope' => $t->device?->name ?? '—']
                + $avail + $this->slaFields($avail['downtime_min'], self::SLA_DEFAULT, $periodMin);
        })->all();

        return $this->availabilityEnvelope($rows);
    }

    private function alarmSummary(CarbonInterface $start, CarbonInterface $end, array $filters): array
    {
        // Every occurrence in the window — a reopened alarm row only remembers its latest.
        $alarms = DeviceAlarmOccurrence::query()
            ->where('started_at', '<=', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start))
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->whereHas('device', fn ($d) => $d->where('site_id', $id)))->get();

        $rows = $alarms->groupBy(fn ($a) => $a->severity ?? 'info')->map(function (Collection $group, string $sev) use ($start, $end) {
            $durations = $group->map(function ($a) use ($start, $end) {
                $s = $a->started_at->greaterThan($start) ? $a->started_at : $start;
                $e = ($a->ended_at ?? $end);
                $e = $e->lessThan($end) ? $e : $end;

                return max(0, $e->getTimestamp() - $s->getTimestamp());
            });

            return [
                'severity' => ucfirst($sev),
                'count' => $group->count(),
                'open' => $group->whereNull('ended_at')->count(),
                'total_min' => round($durations->sum() / 60, 1),
                'mean_min' => $group->count() ? round($durations->avg() / 60, 1) : 0,
            ];
        })->values()->all();

        $order = ['Critical' => 0, 'Warning' => 1, 'Info' => 2];
        usort($rows, fn ($a, $b) => ($order[$a['severity']] ?? 9) <=> ($order[$b['severity']] ?? 9));

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'Total alarms', 'value' => (string) $alarms->count()],
                ['label' => 'Still open', 'value' => (string) $alarms->whereNull('cleared_at')->count()],
                ['label' => 'Critical', 'value' => (string) $alarms->where('severity', 'critical')->count()],
            ],
        ];
    }

    private function deviceInventory(array $filters): array
    {
        $devices = Device::with('site', 'members')
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->where('role', $role))
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('site_id', $id))
            ->orderBy('name')->get();

        $rows = [];
        foreach ($devices as $d) {
            $base = [
                'name' => $d->name,
                'site_name' => $d->site?->name ?? '',
                'site_address' => $d->site?->address ?? '',
                'vendor' => $d->vendor ?? '',
                'model' => $d->model ?? '',
                'os_version' => $d->os_version ?? '',
                'ip_address' => $d->ip_address ?? '',
                'serial_number' => $d->serial_number ?? '',
                'role' => $d->role ?? '',
                'status' => $d->status ?? '',
                'snmp_version' => $d->snmp_version ?? '',
                'ha_group' => $d->ha_group ?? '',
                'next_hop_ip' => $d->next_hop_ip ?? '',
            ];

            // A Juniper Virtual Chassis answers on ONE management IP but is several
            // physical switches, each with its OWN serial (asset/warranty tracking
            // needs every one). The device row alone carried a single serial — so a
            // 6-member VC showed 1 serial instead of 6. Expand it: one row per member,
            // with that member's serial + model, keeping the shared site/IP/role.
            if ($d->members->count() > 1) {
                foreach ($d->members as $m) {
                    $rows[] = array_merge($base, [
                        'name' => $d->name.' · FPC'.$m->member_id,
                        'model' => $m->model ?: ($d->model ?? ''),
                        'serial_number' => $m->serial_number ?? '',
                        'role' => trim(($d->role ?? '').' · VC member '.$m->member_id),
                        'status' => $m->status ?: ($d->status ?? ''),
                    ]);
                }
            } else {
                $rows[] = $base;
            }
        }

        return [
            'rows' => $rows,
            'summary' => [
                // Physical units (VC members counted individually) — matches the serials.
                ['label' => 'Units', 'value' => (string) count($rows)],
                ['label' => 'Devices', 'value' => (string) $devices->count()],
                ['label' => 'Sites', 'value' => (string) $devices->pluck('site_id')->filter()->unique()->count()],
            ],
        ];
    }

    /** Contract-status snapshot: install/expiration dates, days left, renewals. */
    /**
     * Every ISP ticket raised on a circuit, newest first.
     *
     * The gap this closes: circuits.isp_ticket holds one number and forgets the last
     * one. An operator who logged a ticket against a packet-loss finding could see it
     * on that circuit's row and nowhere else — not which tickets are open across the
     * fleet, not who raised them, not how long the carrier has had them.
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: array, summary: array}
     */
    private function ispTickets(array $filters): array
    {
        $tickets = CircuitIspTicket::with('circuit.site')
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->whereHas('circuit', fn ($c) => $c->where('site_id', $id)))
            ->latest('opened_at')
            ->get()
            ->filter(fn ($t) => $t->circuit !== null);

        $now = now();
        $rows = $tickets->map(function (CircuitIspTicket $t) use ($now) {
            $open = $t->closed_at === null;
            $until = $t->closed_at ?? $now;
            $days = $t->opened_at ? (int) floor(abs($until->diffInDays($t->opened_at))) : null;

            // Colour carries how long the carrier has had it, and only while it is
            // still open — a closed ticket that ran long is history, not a problem.
            $tone = ! $open ? null : ($days >= 14 ? 'error' : ($days >= 5 ? 'warning' : null));

            return [
                'ticket_number' => $t->ticket_number,
                'name' => $t->circuit->circuit_id,
                'site_name' => $t->circuit->site?->name ?? '—',
                'isp_name' => $t->circuit->isp_name ?? '—',
                'reason' => $t->reason ?: '—',
                'status' => $open ? 'Open' : 'Closed',
                'opened_at' => $t->opened_at?->toDateString() ?? '—',
                'opened_by' => $t->opened_by ?: '—',
                'open_days' => $days ?? '—',
                'closed_at' => $t->closed_at?->toDateString() ?? '—',
                'closed_by' => $t->closed_by ?: '—',
                'note' => $t->note ?: '—',
                '_tone' => array_filter([
                    'status' => $open ? ($tone ?? 'info') : null,
                    'open_days' => $tone,
                ]),
            ];
        })->values()->all();

        $open = $tickets->whereNull('closed_at');

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'Tickets', 'value' => (string) $tickets->count()],
                ['label' => 'Open now', 'value' => (string) $open->count()],
                ['label' => 'Circuits affected', 'value' => (string) $tickets->pluck('circuit_id')->unique()->count()],
                // The number worth acting on: a ticket the carrier has sat on.
                ['label' => 'Open over 14 days', 'value' => (string) $open->filter(
                    fn ($t) => $t->opened_at && abs($t->opened_at->diffInDays(now())) >= 14,
                )->count()],
            ],
        ];
    }

    private function circuitContracts(array $filters): array
    {
        $circuits = Circuit::query()
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('site_id', $id))
            ->with('site')->withCount('renewals')
            // Soonest expirations first; undated contracts last.
            ->orderByRaw('contract_end_date is null, contract_end_date asc')
            ->get();

        $label = [
            'expired' => 'Expired',
            'warning' => 'Ends within 30 days',
            'notice' => 'Ends within 60 days',
            'ok' => 'Long term',
            'none' => 'No contract dates',
        ];
        $rows = $circuits->map(function (Circuit $c) use ($label) {
            $status = $c->contractStatus();
            $tone = self::LEASE_TONE[$status] ?? null;
            $past = self::outlivesLease($c);

            return [
                'name' => $c->circuit_id,
                'site_name' => $c->site?->name ?? '—',
                'isp_name' => $c->isp_name ?? '—',
                'install_date' => $c->install_date?->toDateString() ?? '—',
                'contract_end_date' => $c->contract_end_date?->toDateString() ?? '—',
                'days_to_expiry' => $c->daysToExpiry() ?? '—',
                'contract_status' => $label[$status],
                'lease_end_date' => $c->site?->lease_end_date?->toDateString() ?? '—',
                'vs_lease' => self::contractVsLease($c),
                'term_months' => $c->contract_term_months ?? '—',
                'renewals' => $c->renewals_count,
                '_tone' => array_filter([
                    'contract_status' => $tone,
                    'days_to_expiry' => $tone,
                    'vs_lease' => $past ? 'warning' : null,
                ]),
            ];
        })->all();

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'Circuits', 'value' => (string) $circuits->count()],
                ['label' => 'Expired', 'value' => (string) $circuits->filter(fn ($c) => $c->contractStatus() === 'expired')->count()],
                ['label' => 'Ends within 60 days', 'value' => (string) $circuits->filter(fn ($c) => in_array($c->contractStatus(), ['warning', 'notice'], true))->count()],
                ['label' => 'Runs past site lease', 'value' => (string) $circuits->filter(fn ($c) => self::outlivesLease($c))->count()],
            ],
        ];
    }

    /**
     * Every circuit on one row: commercial, addressing and measured performance.
     *
     * "Current SLA" is the availability actually achieved over the selected window,
     * computed from the circuit's own outage spans — deliberately NOT the target the
     * circuit is held to, which is a separate (optional) column so the two can never
     * be mistaken for one another.
     *
     * A PAUSED circuit is listed but reports "not measured" rather than 100%. Nothing
     * pings it while monitoring is off, so a perfect score there would be the absence
     * of evidence dressed up as a clean bill of health.
     */
    private function circuitInventory(CarbonInterface $start, CarbonInterface $end, array $filters): array
    {
        $circuits = Circuit::query()
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('site_id', $id))
            ->with('site')
            ->get()
            ->sortBy([fn ($a, $b) => strcmp((string) $a->site?->name, (string) $b->site?->name),
                fn ($a, $b) => strcmp((string) $a->circuit_id, (string) $b->circuit_id)])
            ->values();

        $spans = $this->spansByKey(CircuitAlert::whereIn('circuit_id', $circuits->pluck('id'))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $start))->get(), 'circuit_id');

        $periodMin = $this->periodMinutes($start, $end);
        $statusLabel = ['expired' => 'Expired', 'warning' => 'Ends within 30 days',
            'notice' => 'Ends within 60 days', 'ok' => 'Long term', 'none' => 'No contract dates'];

        $rows = $circuits->map(function (Circuit $c) use ($spans, $start, $end, $periodMin) {
            $measured = $c->monitoring_enabled;
            $avail = $measured ? $this->fmtAvailability($spans[$c->id] ?? [], $start, $end) : null;
            $target = (float) ($c->sla_target_pct ?? (self::SLA_BY_TYPE[$c->circuit_type] ?? self::SLA_DEFAULT));
            $sla = $measured ? $this->slaFields($avail['downtime_min'], $target, $periodMin) : null;

            $contractTone = self::LEASE_TONE[$c->contractStatus()] ?? null;

            // Colour the measured figure by how it sits against ITS OWN target, so the
            // number and the colour always say the same thing.
            $slaTone = null;
            if ($measured) {
                $slaTone = $avail['uptime_pct'] < $target
                    ? ($sla['sla_status'] === 'Breach' ? 'critical' : 'warning')
                    : null;
            }

            return [
                'site_name' => $c->site?->name ?? '—',
                'site_address' => $c->site?->address ?? '—',
                'name' => $c->circuit_id ?? '—',
                'circuit_type' => $c->circuit_type ? ucfirst($c->circuit_type) : '—',
                'isp_name' => $c->isp_name ?? '—',
                'lec_name' => $c->lec_name ?: '—',
                'bandwidth' => self::contractSpeed($c),
                'ip_assignment' => match (strtolower((string) $c->ip_assignment)) {
                    'static' => 'Static',
                    'dhcp' => 'DHCP',
                    default => '—',
                },
                'subnet' => $c->subnet ?: '—',
                'contract_end_date' => $c->contract_end_date?->toDateString() ?? '—',
                'days_to_expiry' => $c->daysToExpiry() ?? '—',
                'current_sla' => $measured ? $avail['uptime_pct'] : 'Not measured (paused)',
                'sla_target' => $target,
                'sla_status' => $measured ? $sla['sla_status'] : '—',
                'downtime_min' => $measured ? $avail['downtime_min'] : '—',
                'incidents' => $measured ? $avail['incidents'] : '—',
                'status' => $measured ? ucfirst((string) $c->status) : 'Paused',
                'gateway_ip' => $c->gateway_ip ?: '—',
                'monitored_ip' => $c->monitored_ip ?: '—',
                'wan_interface' => $c->wan_interface ?: '—',
                'account_number' => $c->account_number ?: '—',
                'lec_circuit_id' => $c->lec_circuit_id ?: '—',
                'support_phone' => $c->support_phone ?: '—',
                'install_date' => $c->install_date?->toDateString() ?? '—',
                '_tone' => array_filter([
                    'current_sla' => $measured ? $slaTone : 'muted',
                    'sla_status' => $measured && $sla['sla_status'] === 'Breach' ? 'critical' : null,
                    'status' => $measured ? ($c->status === 'down' ? 'critical' : null) : 'muted',
                    'contract_end_date' => $contractTone,
                    'days_to_expiry' => $contractTone,
                    // No tone on a missing LEC. Most DIA circuits are bought straight
                    // from the carrier and have no last-mile reseller to record, so
                    // marking every one as a gap would put a rail on ~120 fiber rows
                    // and bury the handful of cable circuits that genuinely lack one.
                    // The "No LEC on file" figure in the summary carries that instead.
                ]),
            ];
        })->all();

        $measuredRows = array_filter($rows, fn ($r) => is_float($r['current_sla']) || is_int($r['current_sla']));
        $avg = $measuredRows
            ? round(array_sum(array_column($measuredRows, 'current_sla')) / count($measuredRows), 3)
            : 100.0;

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'Circuits', 'value' => (string) count($rows)],
                ['label' => 'Avg current SLA', 'value' => number_format($avg, 3).'%'],
                ['label' => 'Below target', 'value' => (string) count(array_filter($rows, fn ($r) => ($r['sla_status'] ?? '') === 'Breach'))],
                ['label' => 'Not measured', 'value' => (string) (count($rows) - count($measuredRows))],
                ['label' => 'No LEC on file', 'value' => (string) count(array_filter($rows, fn ($r) => $r['lec_name'] === '—'))],
                ['label' => 'Renewal within 60 days', 'value' => (string) $circuits->filter(fn (Circuit $c) => in_array($c->contractStatus(), ['warning', 'notice'], true))->count()],
            ],
        ];
    }

    /** Contract speed as it is spoken: "100/10 Mbps", or an em dash when not on file. */
    public static function contractSpeed(Circuit $c): string
    {
        if ($c->contract_down_mbps === null && $c->contract_up_mbps === null) {
            return '—';
        }

        return ($c->contract_down_mbps ?? '?').'/'.($c->contract_up_mbps ?? '?').' Mbps';
    }

    /**
     * Does this circuit's contract run past the end of its site's lease?
     * Owned sites count too — they carry a lease end like any other.
     */
    public static function outlivesLease(Circuit $c): bool
    {
        $site = $c->site;

        return $site && $site->lease_end_date && $c->contract_end_date
            && $c->contract_end_date->gt($site->lease_end_date);
    }

    /**
     * One phrase for how a circuit's contract sits against its site's lease — the
     * whole point of recording the lease. Kept human ("Runs 14mo past lease") so a
     * report row is actionable without cross-referencing two dates by hand.
     */
    public static function contractVsLease(Circuit $c): string
    {
        $site = $c->site;
        if (! $site) {
            return '—';
        }
        if (! $site->lease_end_date) {
            return 'No lease on file';
        }
        if (! $c->contract_end_date) {
            return 'No contract date';
        }
        if (! $c->contract_end_date->gt($site->lease_end_date)) {
            return 'Within lease';
        }
        $days = (int) $site->lease_end_date->startOfDay()->diffInDays($c->contract_end_date->startOfDay());

        return $days < 31
            ? "Runs {$days}d past lease"
            : 'Runs '.(int) round($days / 30).'mo past lease';
    }

    /**
     * Lease posture per location, soonest expiry first, owned/unrecorded last —
     * and next to each lease the furthest ISP contract at that site, so "can we
     * sign a 3-year circuit here?" is answered on one row.
     */
    /** Two sightings this close together count as "at the same time": three MAC polls. */
    private const MAC_TOGETHER_MINUTES = 45;

    /** Two sites that keep seeing this many of the same MACs together are one network. */
    private const SHARED_NETWORK_MACS = 10;

    /**
     * One MAC present at two unrelated locations AT THE SAME TIME.
     *
     * The first version of this report listed every MAC the fleet had ever seen at
     * two sites, and on PROD that was 7,407 MACs on 65,165 rows, nearly all of it
     * untrue (measured 2026-12-15):
     *
     *   - 5,706 were one campus. HQ, the Learning Center and the Foundation are
     *     separate sites in Nodus on a single switched network, so every endpoint
     *     there is learned by all of them.
     *   - Most of the rest had MOVED: a laptop, a dock or a phone carried from one
     *     branch to another, seen weeks apart. The table keeps 90 days of history.
     *   - Each MAC was listed on every trunk it crossed, not on the port it is
     *     plugged into.
     *
     * So a finding now needs all of: the MAC is in the forwarding table at both
     * places right now, and the two places are not one network. Sites count as one
     * network when they share a circuit, are cabled to each other (LLDP), or keep
     * seeing the same endpoints at the same moments. One row per site, on the edge
     * port: the one that has learned the fewest addresses.
     *
     * Virtual MACs are excluded because they are SUPPOSED to repeat (VRRP gateways),
     * and multicast and broadcast are not endpoints.
     *
     * @return array{rows: array, summary: array}
     */
    /**
     * Which switch ports see IP packets that arrive with no Ethernet header.
     *
     * Every switch in the VLAN learns these on the port facing the sender, so nearly all
     * rows are uplinks pointing at another switch. The row that matters is a port with
     * no switch behind it: that is where the packets enter the network.
     */
    private function headerlessPackets(array $filters): array
    {
        $rows = DB::table('headerless_packet_sightings as h')
            ->join('devices', 'devices.id', '=', 'h.device_id')
            ->leftJoin('sites', 'sites.id', '=', 'devices.site_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'h.device_interface_id')
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('devices.site_id', $id))
            ->orderByDesc('h.last_seen_at')
            ->limit(5000)
            ->get(['h.*', 'devices.name as device_name', 'sites.name as site_name', 'device_interfaces.if_name']);

        // The switch on the far end of each port, from LLDP. "ge-0/1/0.0" and "ge-0/1/0" are one port.
        $port = fn (?string $name) => preg_replace('/\.0$/', '', strtolower(trim((string) $name)));
        $uplink = [];
        if ($rows->isNotEmpty()) {
            $neighbors = DB::table('lldp_neighbors')->whereIn('device_id', $rows->pluck('device_id')->unique())
                ->whereNull('absent_since')
                ->where(fn ($q) => $q->where('neighbor_type', 'switch')->orWhereNotNull('remote_device_id'))
                ->get(['device_id', 'local_port', 'remote_sysname']);
            foreach ($neighbors as $n) {
                $uplink[$n->device_id.'|'.$port($n->local_port)] = $n->remote_sysname ?: 'another switch';
            }
        }

        $protocols = ['01' => 'ICMP', '06' => 'TCP', '11' => 'UDP'];
        $stamp = fn ($at) => $at ? CarbonImmutable::parse($at)->setTimezone(OpsTime::zone())->format('Y-m-d H:i') : '—';

        $out = [];
        $entry = 0;
        foreach ($rows as $r) {
            [$flag, , $ttl, $proto] = explode(':', $r->signature) + [3 => ''];
            $name = $r->if_name ?: ($r->if_index ? 'ifIndex '.$r->if_index : '—');
            $behind = $uplink[$r->device_id.'|'.$port($r->if_name)] ?? null;
            $bundle = str_starts_with($port($r->if_name), 'ae');
            $isEntry = $behind === null && ! $bundle && $r->if_name;
            $entry += $isEntry ? 1 : 0;

            $out[] = [
                'site_name' => $r->site_name ?: '—',
                'switch' => $r->device_name,
                'port' => $name,
                'leads_to' => $behind !== null ? 'Uplink to '.$behind
                    : ($bundle ? 'Bundled link. Far end not known'
                        : ($r->if_name ? 'No switch behind it. Packets enter here' : 'Port not identified')),
                'vlan' => $r->vlan !== '' ? $r->vlan : '—',
                'kind' => ($protocols[$proto] ?? 'Protocol '.hexdec($proto)).', TTL '.hexdec($ttl).($flag === '40' ? ", don't-fragment" : ''),
                'addresses' => (int) $r->addresses,
                'polls' => (int) $r->polls,
                'first_seen' => $stamp($r->first_seen_at),
                'last_seen' => $stamp($r->last_seen_at),
                '_tone' => $isEntry ? ['leads_to' => 'critical', 'port' => 'critical'] : ['leads_to' => 'muted'],
                '_entry' => $isEntry,
            ];
        }
        // Entry ports first, then the busiest.
        usort($out, fn ($a, $b) => [$b['_entry'], $b['addresses']] <=> [$a['_entry'], $a['addresses']]);
        $out = array_map(fn ($r) => array_diff_key($r, ['_entry' => 1]), $out);

        return ['rows' => $out, 'summary' => [
            ['label' => 'Ports that saw them', 'value' => (string) count($out)],
            ['label' => 'Switches', 'value' => (string) $rows->pluck('device_id')->unique()->count()],
            ['label' => 'Ports with no switch behind (entry points)', 'value' => (string) $entry],
            ['label' => 'Last seen', 'value' => $stamp($rows->max('last_seen_at'))],
        ]];
    }

    private function duplicateMacs(array $filters): array
    {
        $minSites = max(2, (int) ($filters['min_sites'] ?? 2));

        $rows = DB::table('mac_addresses')
            ->join('devices', 'devices.id', '=', 'mac_addresses.device_id')
            ->leftJoin('sites', 'sites.id', '=', 'devices.site_id')
            ->leftJoin('device_interfaces', 'device_interfaces.id', '=', 'mac_addresses.device_interface_id')
            ->whereNotNull('devices.site_id')
            ->where('mac_addresses.mac', 'not like', '00:00:5E:00:01:%')
            ->where('mac_addresses.mac', 'not like', '00:00:5E:00:02:%')
            ->where('mac_addresses.mac', 'not like', '01:00:5E:%')
            ->where('mac_addresses.mac', 'not like', '33:33:%')
            ->where('mac_addresses.mac', '!=', 'FF:FF:FF:FF:FF:FF')
            ->where('mac_addresses.mac', '!=', '00:00:00:00:00:00')
            ->get([
                'mac_addresses.mac', 'mac_addresses.oui_vendor', 'mac_addresses.vlan', 'mac_addresses.device_interface_id',
                'mac_addresses.last_seen_at', 'mac_addresses.absent_since', 'devices.site_id', 'devices.name as device_name',
                'sites.name as site_name', 'device_interfaces.if_name',
            ]);

        $window = self::MAC_TOGETHER_MINUTES * 60;
        $liveAfter = now()->subMinutes(self::MAC_TOGETHER_MINUTES)->getTimestamp();

        // Per MAC and site: when it was last seen, and whether it is there now.
        $lastAt = [];
        $liveRows = [];
        $macsOnPort = [];
        $everOnPort = [];
        foreach ($rows as $r) {
            $everOnPort[$r->device_interface_id ?? 0] = ($everOnPort[$r->device_interface_id ?? 0] ?? 0) + 1;
            $ts = $r->last_seen_at ? CarbonImmutable::parse($r->last_seen_at)->getTimestamp() : 0;
            $lastAt[$r->mac][$r->site_id] = max($lastAt[$r->mac][$r->site_id] ?? 0, $ts);
            if ($r->absent_since === null && $ts >= $liveAfter) {
                $liveRows[$r->mac][$r->site_id][] = $r;
                $macsOnPort[$r->device_interface_id ?? 0] = ($macsOnPort[$r->device_interface_id ?? 0] ?? 0) + 1;
            }
        }

        // Which sites are one network. Union-find over site ids.
        $parent = [];
        $find = function (int $x) use (&$parent, &$find): int {
            return ($parent[$x] ?? $x) === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $join = function (int $a, int $b) use (&$parent, $find): void {
            $parent[$find($a)] = $find($b);
        };
        DB::table('circuit_site')->join('circuits', 'circuits.id', '=', 'circuit_site.circuit_id')
            ->whereNotNull('circuits.site_id')->get(['circuits.site_id as a', 'circuit_site.site_id as b'])
            ->each(fn ($l) => $join((int) $l->a, (int) $l->b));
        DB::table('lldp_neighbors')->join('devices as l', 'l.id', '=', 'lldp_neighbors.device_id')
            ->join('devices as r', 'r.id', '=', 'lldp_neighbors.remote_device_id')
            ->whereNull('lldp_neighbors.absent_since')->whereNotNull('l.site_id')->whereNotNull('r.site_id')
            ->whereColumn('l.site_id', '!=', 'r.site_id')->distinct()->get(['l.site_id as a', 'r.site_id as b'])
            ->each(fn ($l) => $join((int) $l->a, (int) $l->b));
        $together = [];
        foreach ($lastAt as $sites) {
            if (count($sites) < 2) {
                continue;
            }
            $ids = array_keys($sites);
            for ($i = 0, $n = count($ids); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (abs($sites[$ids[$i]] - $sites[$ids[$j]]) <= $window) {
                        $k = min($ids[$i], $ids[$j]).'|'.max($ids[$i], $ids[$j]);
                        $together[$k] = ($together[$k] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($together as $k => $count) {
            if ($count >= self::SHARED_NETWORK_MACS) {
                [$x, $y] = explode('|', $k);
                $join((int) $x, (int) $y);
            }
        }

        // A duplicate is live in two or more separate networks. Everything else that
        // was seen in more than one network over the retention period has moved.
        $dupes = [];
        $moved = 0;
        $movedMacs = [];
        foreach ($lastAt as $mac => $sites) {
            $liveNets = [];
            foreach (array_keys($liveRows[$mac] ?? []) as $siteId) {
                $liveNets[$find((int) $siteId)] = true;
            }
            if (count($liveNets) >= $minSites) {
                $dupes[$mac] = count($liveNets);
            } elseif (count(array_unique(array_map(fn ($id) => $find((int) $id), array_keys($sites)))) >= 2) {
                $moved++;
                $movedMacs[$mac] = count(array_unique(array_map(fn ($id) => $find((int) $id), array_keys($sites))));
            }
        }
        $siteFilter = (int) ($filters['site_id'] ?? 0);
        if ($siteFilter) {
            $dupes = array_filter($dupes, fn ($n, $mac) => isset($liveRows[$mac][$siteFilter]), ARRAY_FILTER_USE_BOTH);
        }
        $networks = [];
        foreach ($rows->pluck('site_id')->unique() as $siteId) {
            $networks[$find((int) $siteId)][] = $siteId;
        }
        $summary = fn (int $macs, int $sites) => [
            ['label' => 'Duplicate MACs now', 'value' => (string) $macs],
            ['label' => 'Sites involved', 'value' => (string) $sites],
            ['label' => 'Moved between sites (not duplicates)', 'value' => (string) $moved],
            ['label' => 'Site groups sharing one network', 'value' => (string) count(array_filter($networks, fn ($g) => count($g) > 1))],
        ];
        // On request: the devices that were carried between sites, one row per site
        // in the order they were seen there, so the row reads as the path it took.
        $movedRows = [];
        if (! empty($filters['include_moved'])) {
            $perSite = [];
            foreach ($rows as $r) {
                if (isset($movedMacs[$r->mac])) {
                    $perSite[$r->mac][$r->site_id][] = $r;
                }
            }
            if ($siteFilter) {
                $perSite = array_filter($perSite, fn ($sites) => isset($sites[$siteFilter]));
            }
            foreach ($perSite as $mac => $sites) {
                foreach ($sites as $siteId => $candidates) {
                    // The edge port: the one that has learned the fewest addresses.
                    usort($candidates, fn ($a, $b) => ($everOnPort[$a->device_interface_id ?? 0] ?? 0) <=> ($everOnPort[$b->device_interface_id ?? 0] ?? 0));
                    $r = $candidates[0];
                    $here = isset($liveRows[$mac][$siteId]);
                    $movedRows[] = [
                        'mac' => $mac,
                        'finding' => $here ? 'Moved. Here now' : 'Moved. Left this site',
                        'vendor' => $r->oui_vendor ?: ((hexdec($mac[1]) & 2) === 2 ? 'Private (randomised) address' : '—'),
                        'sites' => $movedMacs[$mac],
                        'site_name' => $r->site_name ?: '—',
                        'switch' => $r->device_name,
                        'port' => $r->if_name ?: '—',
                        'vlan' => $r->vlan ?: '—',
                        'ip' => '—',
                        'addresses' => 0,
                        'last_seen' => CarbonImmutable::createFromTimestamp($lastAt[$mac][$siteId])->setTimezone(OpsTime::zone())->format('Y-m-d H:i'),
                        'ports_total' => count($candidates),
                        '_tone' => $here ? [] : ['finding' => 'muted', 'last_seen' => 'muted'],
                    ];
                }
            }
            // Widest-travelled first; within one MAC, oldest sighting first.
            usort($movedRows, fn ($a, $b) => [$b['sites'], $a['mac'], $a['last_seen']] <=> [$a['sites'], $b['mac'], $b['last_seen']]);
        }

        if ($dupes === []) {
            return ['rows' => $movedRows, 'summary' => $summary(0, 0)];
        }

        // The addresses each one answers for, per site. Keyed by site because a
        // private range repeats fleet-wide.
        $ipsBySiteMac = [];
        $firstIp = [];
        DB::table('arp_entries')->whereIn('mac', array_keys($dupes))->whereNotNull('site_id')
            ->orderByDesc('last_seen_at')
            ->get(['mac', 'site_id', 'ip'])
            ->each(function ($a) use (&$ipsBySiteMac, &$firstIp) {
                $key = $a->mac.'|'.$a->site_id;
                $ipsBySiteMac[$key][$a->ip] = true;
                $firstIp[$key] ??= $a->ip;
            });

        $out = [];
        foreach ($dupes as $mac => $nets) {
            foreach ($liveRows[$mac] as $siteId => $candidates) {
                // The edge port, not the trunks the MAC is also learned on.
                usort($candidates, fn ($a, $b) => ($macsOnPort[$a->device_interface_id ?? 0] ?? 0) <=> ($macsOnPort[$b->device_interface_id ?? 0] ?? 0));
                $r = $candidates[0];
                $key = $mac.'|'.$siteId;
                $addresses = count($ipsBySiteMac[$key] ?? []);
                // The second-lowest hex digit's 2-bit marks an address the device made up.
                $private = (hexdec($mac[1]) & 2) === 2;

                $out[] = [
                    'mac' => $mac,
                    'finding' => 'Duplicate. In two places now',
                    'vendor' => $r->oui_vendor ?: ($private ? 'Private (randomised) address' : '—'),
                    'sites' => $nets,
                    'site_name' => $r->site_name ?: '—',
                    'switch' => $r->device_name,
                    'port' => $r->if_name ?: '—',
                    'vlan' => $r->vlan ?: '—',
                    'ip' => $firstIp[$key] ?? '—',
                    'addresses' => $addresses,
                    'last_seen' => CarbonImmutable::parse($r->last_seen_at)->setTimezone(OpsTime::zone())->format('Y-m-d H:i'),
                    'ports_total' => count($candidates),
                    '_tone' => array_filter([
                        'sites' => $nets >= 5 ? 'error' : 'warning',
                        'addresses' => $addresses >= self::MAC_ADDRESS_FLOOD ? 'error' : null,
                    ]),
                ];
            }
        }

        usort($out, fn ($a, $b) => [$b['sites'], $a['mac'], $a['site_name']] <=> [$a['sites'], $b['mac'], $b['site_name']]);

        return ['rows' => array_merge($out, $movedRows), 'summary' => $summary(count($dupes), count(array_unique(array_column($out, 'site_name'))))];
    }

    /**
     * Sites within a mileage band of one origin site — the planning list for a
     * migration run, where the question is "what else can I do the same day".
     *
     * Distance is great-circle, not drive time. On a fleet spread across a metro that
     * understates real travel by a good margin, so the band is a shortlist to route,
     * never a schedule. The column says Miles for that reason.
     *
     * A site with no coordinates is INCLUDED, flagged, and sorted last. Dropping it
     * would make an unmeasured site read exactly like a site that isn't nearby, which
     * is the same absence-means-good trap this app keeps having to fix. The operator
     * has to see that the answer is incomplete.
     */
    private function sitesNearby(array $filters): array
    {
        $originId = (int) ($filters['site_id'] ?? 0);
        $min = (float) ($filters['min_miles'] ?? 0);
        $max = (float) ($filters['max_miles'] ?? 20);
        if ($max < $min) {
            [$min, $max] = [$max, $min];
        }
        $perRun = max(1, (int) ($filters['stops_per_run'] ?? 5));

        $origin = $originId ? Site::find($originId) : null;
        if (! $origin) {
            return ['rows' => [], 'summary' => [
                ['label' => 'Origin', 'value' => 'Pick a site to measure from'],
            ]];
        }
        if ($origin->latitude === null || $origin->longitude === null) {
            return ['rows' => [], 'summary' => [
                ['label' => 'Origin', 'value' => $origin->name],
                ['label' => 'Problem', 'value' => 'This site has no coordinates on file — nothing can be measured from it'],
            ]];
        }

        $sites = Site::withCount(['devices', 'circuits'])->where('id', '!=', $origin->id)->orderBy('name')->get();

        $inBand = [];
        $unplotted = [];
        foreach ($sites as $site) {
            if ($site->latitude === null || $site->longitude === null) {
                $unplotted[] = $site;

                continue;
            }
            $miles = self::greatCircleMiles(
                (float) $origin->latitude, (float) $origin->longitude,
                (float) $site->latitude, (float) $site->longitude,
            );
            if ($miles >= $min && $miles <= $max) {
                $inBand[] = ['site' => $site, 'miles' => $miles];
            }
        }

        $runs = self::planRuns($origin, $inBand, $perRun);

        $rows = [];
        $runMiles = [];
        foreach ($runs as $i => $run) {
            $runLabel = 'Run '.($i + 1);
            $runMiles[$runLabel] = 0.0;
            foreach ($run as $n => $stop) {
                $site = $stop['site'];
                $runMiles[$runLabel] += $stop['leg'];
                $rows[] = [
                    'run' => $runLabel,
                    'stop' => $n + 1,
                    'site_name' => $site->name,
                    'leg_miles' => round($stop['leg'], 1),
                    'miles' => round($stop['miles'], 1),
                    'bearing' => self::compassPoint(
                        (float) $origin->latitude, (float) $origin->longitude,
                        (float) $site->latitude, (float) $site->longitude,
                    ),
                    'devices' => $site->devices_count,
                    'circuits' => $site->circuits_count,
                    'address' => $site->address ?: '—',
                    'coordinates' => round((float) $site->latitude, 5).', '.round((float) $site->longitude, 5),
                    'region' => $site->region ?? '—',
                    'status' => 'In band',
                ];
            }
        }

        // Unplotted sites are appended, never dropped. A site nobody can measure must
        // not read the same as a site that is simply not nearby — that is the
        // absence-means-good trap, and here it would mean quietly skipping a location
        // on a migration run.
        foreach ($unplotted as $site) {
            $rows[] = [
                'run' => 'Unplaced',
                'stop' => '—',
                'site_name' => $site->name,
                'leg_miles' => '—',
                'miles' => '—',
                'bearing' => '—',
                'devices' => $site->devices_count,
                'circuits' => $site->circuits_count,
                'address' => $site->address ?: '—',
                'coordinates' => '—',
                'region' => $site->region ?? '—',
                'status' => 'No coordinates — not measured',
                '_tone' => ['status' => 'warning', 'run' => 'warning', 'miles' => 'warning'],
            ];
        }

        $summary = [
            ['label' => 'Origin', 'value' => $origin->name],
            ['label' => 'Band', 'value' => self::trimNum($min).' to '.self::trimNum($max).' miles'],
            ['label' => 'Runs', 'value' => (string) count($runs)],
            ['label' => 'Sites in band', 'value' => (string) count($inBand)],
            ['label' => 'Devices in band', 'value' => (string) collect($inBand)->sum(fn ($e) => $e['site']->devices_count)],
        ];
        foreach ($runMiles as $label => $m) {
            $summary[] = ['label' => $label.' driving', 'value' => self::trimNum(round($m, 1)).' miles (straight line)'];
        }
        if ($unplotted !== []) {
            $summary[] = ['label' => 'Not measured', 'value' => count($unplotted).' sites have no coordinates'];
        }

        return ['rows' => $rows, 'summary' => $summary];
    }

    /**
     * Split the in-band sites into drive-able runs, each an ordered list of stops.
     *
     * Nearest-neighbour from the origin: take the closest unvisited site, then the
     * closest to THAT one, and so on. It is the classic greedy tour — not optimal, but
     * it produces the order a person would drive anyway, and it keeps a run inside one
     * pocket of the map instead of criss-crossing the metro.
     *
     * A run ends when it is full (stops per run) or when the next hop is a long one:
     * a leg more than twice the run's average so far, and over 5 miles, means the
     * cluster has been exhausted and the next site belongs to a different trip.
     *
     * Straight-line throughout — see the note on sitesNearby. Real roads, water and
     * one-ways will change the order; this is the shortlist to route, not the route.
     *
     * @param  list<array{site: Site, miles: float}>  $inBand
     * @return list<list<array{site: Site, miles: float, leg: float}>>
     */
    private static function planRuns(Site $origin, array $inBand, int $perRun): array
    {
        $remaining = $inBand;
        $runs = [];

        while ($remaining !== []) {
            $run = [];
            $fromLat = (float) $origin->latitude;
            $fromLon = (float) $origin->longitude;
            $legs = [];

            while ($remaining !== [] && count($run) < $perRun) {
                $bestKey = null;
                $bestLeg = INF;
                foreach ($remaining as $key => $entry) {
                    $leg = self::greatCircleMiles(
                        $fromLat, $fromLon,
                        (float) $entry['site']->latitude, (float) $entry['site']->longitude,
                    );
                    if ($leg < $bestLeg) {
                        $bestLeg = $leg;
                        $bestKey = $key;
                    }
                }

                // A hop far longer than this run's own legs means the pocket is done.
                $avg = $legs === [] ? null : array_sum($legs) / count($legs);
                if ($run !== [] && $avg !== null && $bestLeg > 5 && $bestLeg > $avg * 2) {
                    break;
                }

                $entry = $remaining[$bestKey];
                unset($remaining[$bestKey]);
                $legs[] = $bestLeg;
                $run[] = ['site' => $entry['site'], 'miles' => $entry['miles'], 'leg' => $bestLeg];
                $fromLat = (float) $entry['site']->latitude;
                $fromLon = (float) $entry['site']->longitude;
            }

            $runs[] = $run;
        }

        return $runs;
    }

    /** 12.0 -> "12", 12.5 -> "12.5". */
    private static function trimNum(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }

    /** Great-circle distance in statute miles. */
    private static function greatCircleMiles(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 3958.8;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Compass point from origin to target — "which way do I drive". */
    private static function compassPoint(float $lat1, float $lon1, float $lat2, float $lon2): string
    {
        $dLon = deg2rad($lon2 - $lon1);
        $y = sin($dLon) * cos(deg2rad($lat2));
        $x = cos(deg2rad($lat1)) * sin(deg2rad($lat2)) - sin(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos($dLon);
        $deg = fmod(rad2deg(atan2($y, $x)) + 360, 360);

        return ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][(int) round($deg / 45) % 8];
    }

    /**
     * The DIA question in plain words, per site. The figure is the backup's downtime
     * while the DIA was up (what the DIA prevented); see DiaBackupAnalyzer. A low
     * figure is a candidate, never "safe": it is history, not a guarantee.
     */
    private function diaBackup(array $filters): array
    {
        $results = (new DiaBackupAnalyzer)->analyze(isset($filters['site_id']) ? (int) $filters['site_id'] : null, now());

        $risk = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'not_enough_data' => 'No call yet', 'no_backup' => 'No backup'];
        $tone = ['low' => null, 'medium' => 'warning', 'high' => 'critical', 'not_enough_data' => 'muted', 'no_backup' => 'critical'];
        $speed = fn (Circuit $c) => $c->contract_down_mbps ? "{$c->contract_down_mbps}/{$c->contract_up_mbps} Mbps" : '—';
        $h = fn (float $v) => round($v, 1);

        $rows = array_map(function (array $r) use ($risk, $tone, $speed, $h) {
            $dia = $r['dia'];
            $status = $r['status'];
            $backups = $r['backups'];
            $measured = $status !== 'no_backup';
            $perYear = $measured ? $h($r['per_year_hours']) : null;
            $decision = match ($status) {
                'no_backup' => 'Keep the DIA: no backup circuit is on file for this site.',
                'not_enough_data' => 'No call yet: only '.(int) $r['days'].' days of history (need '.DiaBackupAnalyzer::MIN_DAYS.').',
                'high' => "Keep the DIA: on the backup alone the site would have been offline about {$perYear} h a year.",
                'medium' => "Weigh the cost: on the backup alone the site would have been offline about {$perYear} h a year, longest ".round($r['longest_min']).' min.',
                default => "Candidate to drop the DIA: on the backup alone the site would have been offline about {$perYear} h a year.",
            };

            return [
                'site_name' => $dia->site?->name ?? '—',
                'dia' => trim(($dia->isp_name ?? '').' '.$dia->circuit_id),
                'backup' => $backups->isEmpty() ? '—' : $backups->map(fn (Circuit $c) => trim(($c->isp_name ?? '').' '.$c->circuit_type
                    .($c->wan_interface ? " ({$c->wan_interface})" : '').($c->monitoring_enabled ? '' : ', replaced')))->join('; '),
                'days' => $measured ? (int) round($r['days']) : '—',
                'prevented_hours' => $measured ? $h($r['prevented_hours']) : '—',
                'outages' => $measured ? $r['outages'] : '—',
                'longest_min' => $measured ? (int) round($r['longest_min']) : '—',
                'per_year_hours' => $perYear ?? '—',
                'risk' => $risk[$status],
                'decision' => $decision,
                'both_down_hours' => $measured ? $h($r['both_down_hours']) : '—',
                'degraded_hours' => $measured ? $h($r['degraded_hours']) : '—',
                'unmonitored_hours' => $measured ? $h($r['unmonitored_hours']) : '—',
                'since' => $measured ? gmdate('Y-m-d', $r['since']) : '—',
                'dia_speed' => $speed($dia),
                'backup_speed' => $backups->filter(fn (Circuit $c) => $c->monitoring_enabled)->map($speed)->join('; ') ?: '—',
                '_status' => $status,
                '_tone' => array_filter(['risk' => $tone[$status], 'decision' => $tone[$status], 'per_year_hours' => $tone[$status]]),
            ];
        }, $results);

        // Highest risk first, then most offline time.
        $order = ['no_backup' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, 'not_enough_data' => 4];
        usort($rows, fn ($a, $b) => [$order[$a['_status']], is_numeric($b['per_year_hours']) ? $b['per_year_hours'] : 0]
            <=> [$order[$b['_status']], is_numeric($a['per_year_hours']) ? $a['per_year_hours'] : 0]);
        $count = fn (string $s) => (string) count(array_filter($rows, fn ($r) => $r['_status'] === $s));
        foreach ($rows as &$row) {
            unset($row['_status']);
        }

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'DIA circuits', 'value' => (string) count($rows)],
                ['label' => 'Low risk (≤'.DiaBackupAnalyzer::LOW_HOURS_YEAR.' h/yr, ≤'.(DiaBackupAnalyzer::LOW_LONGEST_MIN / 60).' h longest)', 'value' => $count('low')],
                ['label' => 'Medium risk (≤'.DiaBackupAnalyzer::MEDIUM_HOURS_YEAR.' h/yr, ≤'.(DiaBackupAnalyzer::MEDIUM_LONGEST_MIN / 60).' h longest)', 'value' => $count('medium')],
                ['label' => 'High risk', 'value' => $count('high')],
                ['label' => 'No call yet', 'value' => $count('not_enough_data')],
                ['label' => 'No backup', 'value' => $count('no_backup')],
            ],
        ];
    }

    private function siteLeases(array $filters): array
    {
        $sites = Site::query()
            ->when($filters['site_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->with('circuits')
            // Soonest expiry first; sites with no date recorded sort last.
            ->orderByRaw('lease_end_date is null, lease_end_date asc')
            ->orderBy('name')
            ->get();

        // Plain English, not maths: "Ends ≤90d" made a lease 4 days out read the same
        // as one 89 days out, and the operator had to decode the notation.
        $label = [
            'expired' => 'Expired',
            'warning' => 'Ends within 90 days',
            'notice' => 'Ends within 6 months',
            'ok' => 'Long term',
            'none' => 'No date on file',
        ];

        $rows = $sites->map(function (Site $s) use ($label) {
            $last = $s->circuits->filter(fn (Circuit $c) => $c->contract_end_date !== null)
                ->sortByDesc('contract_end_date')->first();
            $past = $last && $s->lease_end_date && $last->contract_end_date->gt($s->lease_end_date);
            $status = $s->leaseStatus();
            $tone = self::LEASE_TONE[$status] ?? null;
            [$decision, $decisionTone] = self::leaseDecisionWithTone($s, $past, $last !== null);

            return [
                'site_name' => $s->name,
                'occupancy' => $s->isOwned() ? 'Owned' : 'Leased',
                'lease_end_date' => $s->lease_end_date?->toDateString() ?? '—',
                'days_left' => $s->daysToLeaseEnd() ?? '—',
                'lease_status' => $label[$status],
                'circuits' => $s->circuits->count(),
                'last_contract_end' => $last?->contract_end_date?->toDateString() ?? '—',
                'decision' => $decision,
                'region' => $s->region ?? '—',
                'lease_notes' => $s->lease_notes ?? '—',
                '_tone' => array_filter([
                    'lease_status' => $tone,
                    'days_left' => $tone,
                    'decision' => $decisionTone,
                    'last_contract_end' => $past ? 'warning' : null,
                ]),
            ];
        })->all();

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'Sites', 'value' => (string) $sites->count()],
                ['label' => 'Leased', 'value' => (string) $sites->reject(fn (Site $s) => $s->isOwned())->count()],
                ['label' => 'Owned', 'value' => (string) $sites->filter(fn (Site $s) => $s->isOwned())->count()],
                // Expired is its own number: folding it into "ends within…" hid the
                // leases that have ALREADY lapsed behind an upcoming-renewals count.
                ['label' => 'Expired', 'value' => (string) $sites->filter(fn (Site $s) => $s->leaseStatus() === 'expired')->count()],
                ['label' => 'Ends within 6 months', 'value' => (string) $sites->filter(fn (Site $s) => in_array($s->leaseStatus(), ['warning', 'notice'], true))->count()],
                ['label' => 'No date on file', 'value' => (string) $sites->filter(fn (Site $s) => $s->leaseStatus() === 'none')->count()],
            ],
        ];
    }

    /**
     * The call this report exists to support, in plain words.
     *
     * Order matters, and two cases used to fall through to "safe to renew" wrongly:
     * a lease ending in DAYS (nothing about that is safe to sign against), and a site
     * with no ISP contract dates at all (nothing was compared, so nothing is proven).
     * Never tell an operator a decision is safe on the strength of absent data.
     */
    private static function leaseDecision(Site $site, bool $contractPastLease, bool $hasContractDates): string
    {
        return self::leaseDecisionWithTone($site, $contractPastLease, $hasContractDates)[0];
    }

    /**
     * The recommendation AND the severity that sentence deserves, decided together.
     * Derived as a pair on purpose: colouring from the lease bucket instead painted
     * "Lease expired" amber, because a separate contract-overrun flag outranked it.
     * The colour must always mean what the words say.
     *
     * @return array{0:string,1:?string} [text, tone]
     */
    private static function leaseDecisionWithTone(Site $site, bool $contractPastLease, bool $hasContractDates): array
    {
        if (! $site->lease_end_date) {
            return ['Add the lease end date', 'muted'];
        }
        $status = $site->leaseStatus();
        if ($status === 'expired') {
            return ['Lease expired — confirm renewal or move', 'critical'];
        }
        if ($status === 'warning') {
            return ['Lease ends soon — settle it before signing any ISP contract', 'warning'];
        }
        if ($contractPastLease) {
            return ['ISP contract runs past the lease — shorten the term', 'warning'];
        }
        if (! $hasContractDates) {
            // A data gap, not an alarm — say so quietly rather than in a warning colour.
            return ['No ISP contract dates on file', 'muted'];
        }

        return ['OK to renew ISP contracts', null];
    }

    private function availabilityEnvelope(array $rows): array
    {
        usort($rows, fn ($a, $b) => $a['uptime_pct'] <=> $b['uptime_pct']); // worst first
        $count = count($rows);
        $avg = $count ? round(array_sum(array_column($rows, 'uptime_pct')) / $count, 3) : 100.0;

        return [
            'rows' => $rows,
            'summary' => [
                ['label' => 'Entities', 'value' => (string) $count],
                ['label' => 'Avg uptime', 'value' => number_format($avg, 3).'%'],
                ['label' => 'With outages', 'value' => (string) count(array_filter($rows, fn ($r) => $r['uptime_pct'] < 100))],
                ['label' => 'SLA breaches', 'value' => (string) count(array_filter($rows, fn ($r) => ($r['sla_status'] ?? '') === 'Breach'))],
            ],
        ];
    }

    private function fmtAvailability(array $spans, CarbonInterface $start, CarbonInterface $end, array $excluded = []): array
    {
        $a = self::availability($spans, $start, $end, $excluded);

        return [
            'uptime_pct' => $a['uptime_pct'],
            'downtime_min' => round($a['downtime_seconds'] / 60, 1),
            'incidents' => $a['incidents'],
            'mttr_min' => $a['mttr_seconds'] !== null ? round($a['mttr_seconds'] / 60, 1) : null,
        ];
    }

    /**
     * SLA columns for an availability row: the target, the downtime budget the period
     * allows at that target, how much of it has been spent, and Met/Breach.
     *
     * @return array{sla_target: float, downtime_budget_min: float, budget_used_pct: int, sla_status: string}
     */
    private function slaFields(float $downtimeMin, float $targetPct, float $periodMinutes): array
    {
        $budget = round($periodMinutes * (1 - $targetPct / 100), 1);
        $used = $budget > 0 ? (int) round(($downtimeMin / $budget) * 100) : ($downtimeMin > 0 ? 999 : 0);

        return [
            'sla_target' => $targetPct,
            'downtime_budget_min' => $budget,
            'budget_used_pct' => $used,
            'sla_status' => $downtimeMin <= $budget ? 'Met' : 'Breach',
        ];
    }

    /**
     * Seconds of the given spans that fall inside [start, end], overlaps merged so an
     * overlapping pair is not subtracted twice.
     *
     * @param  array<int, array{starts_at: CarbonInterface, ends_at: CarbonInterface}>  $spans
     */
    private static function mergedSeconds(array $spans, CarbonInterface $start, CarbonInterface $end): int
    {
        $ranges = [];
        foreach ($spans as $sp) {
            $a = max($sp['starts_at']->getTimestamp(), $start->getTimestamp());
            $b = min($sp['ends_at']->getTimestamp(), $end->getTimestamp());
            if ($b > $a) {
                $ranges[] = [$a, $b];
            }
        }
        if ($ranges === []) {
            return 0;
        }

        usort($ranges, fn ($x, $y) => $x[0] <=> $y[0]);
        $total = 0;
        [$cs, $ce] = $ranges[0];
        foreach (array_slice($ranges, 1) as [$a, $b]) {
            if ($a > $ce) {
                $total += $ce - $cs;
                [$cs, $ce] = [$a, $b];
            } elseif ($b > $ce) {
                $ce = $b;
            }
        }

        return $total + ($ce - $cs);
    }

    /**
     * Overlapping outage spans folded into one, so the same minutes are never counted
     * twice and two records of one outage are one incident. An open span (ended_at null)
     * swallows every span that starts after it.
     *
     * @param  array<int, array{started_at: CarbonInterface, ended_at: ?CarbonInterface}>  $spans
     * @return list<array{started_at: CarbonInterface, ended_at: ?CarbonInterface}>
     */
    private static function mergeSpans(array $spans): array
    {
        usort($spans, fn ($a, $b) => $a['started_at']->getTimestamp() <=> $b['started_at']->getTimestamp());
        $out = [];
        foreach ($spans as $sp) {
            $last = array_key_last($out);
            if ($last !== null && ($out[$last]['ended_at'] === null
                || $sp['started_at']->getTimestamp() <= $out[$last]['ended_at']->getTimestamp())) {
                if ($out[$last]['ended_at'] !== null
                    && ($sp['ended_at'] === null || $sp['ended_at']->greaterThan($out[$last]['ended_at']))) {
                    $out[$last]['ended_at'] = $sp['ended_at'];
                }

                continue;
            }
            $out[] = ['started_at' => $sp['started_at'], 'ended_at' => $sp['ended_at']];
        }

        return $out;
    }

    /** How much of one outage fell inside a maintenance window. */
    private static function overlapSeconds(CarbonInterface $from, CarbonInterface $to, array $spans): int
    {
        return self::mergedSeconds($spans, $from, $to);
    }

    private function periodMinutes(CarbonInterface $start, CarbonInterface $end): float
    {
        return max(1, $end->getTimestamp() - $start->getTimestamp()) / 60;
    }

    /** @return array<int|string, array<int, array{started_at:Carbon, ended_at:?Carbon}>> */
    private function spansByKey(Collection $alerts, string $key): array
    {
        $out = [];
        foreach ($alerts as $alert) {
            $out[$alert->{$key}][] = ['started_at' => $alert->started_at, 'ended_at' => $alert->ended_at];
        }

        return $out;
    }

    /**
     * Uptime %, downtime, incidents and MTTR for a set of outage spans over a window.
     *
     * @param  array<int, array{started_at: Carbon, ended_at: ?Carbon}>  $spans
     * @return array{uptime_pct: float, downtime_seconds: int, incidents: int, mttr_seconds: ?int}
     */
    public static function availability(array $spans, CarbonInterface $start, CarbonInterface $end, array $excluded = []): array
    {
        $windowSeconds = max(1, $end->getTimestamp() - $start->getTimestamp());
        $downtime = 0;
        $incidents = 0;
        $resolvedDurations = [];

        // Planned maintenance is excluded from BOTH sides of the calculation: the time
        // spent in a window is not downtime, and the window itself is not part of the
        // measured period. Subtracting it from downtime alone would still let a long
        // planned job drag the percentage down.
        $excludedSeconds = self::mergedSeconds($excluded, $start, $end);
        $measured = max(1, $windowSeconds - $excludedSeconds);

        foreach (self::mergeSpans($spans) as $span) {
            $s = $span['started_at']->greaterThan($start) ? $span['started_at'] : $start;
            $e = ($span['ended_at'] ?? $end);
            $e = $e->lessThan($end) ? $e : $end;

            if ($e->greaterThan($s)) {
                $seconds = $e->getTimestamp() - $s->getTimestamp();
                // Whatever part of this outage fell inside a maintenance window was
                // planned, and does not count against the device.
                $seconds -= self::overlapSeconds($s, $e, $excluded);
                if ($seconds > 0) {
                    $downtime += $seconds;
                    $incidents++;
                }
            }

            if ($span['ended_at']) {
                $resolvedDurations[] = $span['ended_at']->getTimestamp() - $span['started_at']->getTimestamp();
            }
        }

        $uptime = max(0, min(100, 100 - ($downtime / $measured * 100)));

        return [
            'uptime_pct' => round($uptime, 3),
            'downtime_seconds' => $downtime,
            'incidents' => $incidents,
            'mttr_seconds' => $resolvedDurations ? (int) round(array_sum($resolvedDurations) / count($resolvedDurations)) : null,
        ];
    }
}
