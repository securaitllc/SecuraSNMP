<?php

use App\Http\Controllers\Api\AnomalyController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CircuitAlertController;
use App\Http\Controllers\Api\CircuitController;
use App\Http\Controllers\Api\CircuitImportController;
use App\Http\Controllers\Api\CircuitMetricController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DeviceAlarmController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DeviceCredentialController;
use App\Http\Controllers\Api\DeviceHealthController;
use App\Http\Controllers\Api\DeviceHostnameController;
use App\Http\Controllers\Api\DeviceImportController;
use App\Http\Controllers\Api\DeviceInterfaceController;
use App\Http\Controllers\Api\DeviceLldpController;
use App\Http\Controllers\Api\DeviceMaintenanceController;
use App\Http\Controllers\Api\DeviceMetricController;
use App\Http\Controllers\Api\DeviceNeighborController;
use App\Http\Controllers\Api\DeviceToolController;
use App\Http\Controllers\Api\DeviceVerifyController;
use App\Http\Controllers\Api\DeviceVlanController;
use App\Http\Controllers\Api\DiscoveryScanController;
use App\Http\Controllers\Api\EmailCheckController;
use App\Http\Controllers\Api\FlowController;
use App\Http\Controllers\Api\IncidentController;
use App\Http\Controllers\Api\InterfaceAlertController;
use App\Http\Controllers\Api\InterfaceMetricController;
use App\Http\Controllers\Api\IpamController;
use App\Http\Controllers\Api\IpPrefixController;
use App\Http\Controllers\Api\IpReservationController;
use App\Http\Controllers\Api\IspProviderController;
use App\Http\Controllers\Api\EndpointWatchController;
use App\Http\Controllers\Api\MacAddressController;
use App\Http\Controllers\Api\MailSettingController;
use App\Http\Controllers\Api\MaintenanceWindowController;
use App\Http\Controllers\Api\MapSettingController;
use App\Http\Controllers\Api\NextHopAlertController;
use App\Http\Controllers\Api\NoraController;
use App\Http\Controllers\Api\IspTaskController;
use App\Http\Controllers\Api\RmaController;
use App\Http\Controllers\Api\NotificationChannelController;
use App\Http\Controllers\Api\NotificationLogController;
use App\Http\Controllers\Api\OsintCaseController;
use App\Http\Controllers\Api\OsintController;
use App\Http\Controllers\Api\OsintIntegrationController;
use App\Http\Controllers\Api\PollerHealthController;
use App\Http\Controllers\Api\WatchListController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\SiteImportController;
use App\Http\Controllers\Api\SnmpCredentialController;
use App\Http\Controllers\Api\SnmpTrapController;
use App\Http\Controllers\Api\SshCredentialController;
use App\Http\Controllers\Api\SubnetReservationController;
use App\Http\Controllers\Api\SyslogController;
use App\Http\Controllers\Api\TopologyController;
use App\Http\Controllers\Api\TraceController;
use App\Http\Controllers\Api\AlertConsoleController;
use App\Http\Controllers\Api\TroubleshootingNoteController;
use App\Http\Controllers\Api\TunnelAlertController;
use App\Http\Controllers\Api\TunnelController;
use App\Http\Controllers\Api\TunnelMetricController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\PushController;
use App\Http\Controllers\Api\UpdateController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VulnerabilityController;
use Illuminate\Support\Facades\Route;

// Rate-limit login to blunt credential brute-forcing — per-account AND per-IP
// (see the 'login' limiter in AppServiceProvider).
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware(['auth:sanctum', 'active', \App\Http\Middleware\EnforceRoleAccess::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/password', [AuthController::class, 'changePassword'])->middleware('throttle:8,1');
    Route::post('/avatar', [AuthController::class, 'updateAvatar']);

    // Two-factor enrolment (reachable while un-enrolled so forced setup can finish).
    Route::get('/2fa/status', [TwoFactorController::class, 'status']);
    Route::post('/2fa/enroll', [TwoFactorController::class, 'enroll'])->middleware('throttle:12,1');
    Route::post('/2fa/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:12,1');
    Route::post('/2fa/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1');

    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/dashboard/insights', [DashboardController::class, 'insights']);
    Route::get('/anomalies', [AnomalyController::class, 'index']);

    Route::get('/version', [UpdateController::class, 'version']);

    // Alarm push to the signed-in user's own phones (Web Push). Personal, not org-wide.
    Route::get('/push', [PushController::class, 'status']);
    Route::post('/push/subscribe', [PushController::class, 'subscribe'])->middleware('throttle:12,1');
    Route::delete('/push/subscribe', [PushController::class, 'unsubscribe'])->middleware('throttle:12,1');
    Route::post('/push/test', [PushController::class, 'test'])->middleware('throttle:6,1');

    // Reports — live, selectable reports (availability, alarm summary, inventory)
    // with field selection + spreadsheet export.
    Route::get('/reports/catalog', [ReportController::class, 'catalog']);
    Route::get('/reports/{type}/export', [ReportController::class, 'export']);
    Route::get('/reports/{type}', [ReportController::class, 'generate']);

    Route::get('/sites', [SiteController::class, 'index']);
    // Registered before the /sites/{site} wildcard is fine (distinct suffix), but
    // kept adjacent for clarity: per-site NOC overview (devices + circuits + health).
    Route::get('/sites/{site}/overview', [SiteController::class, 'overview']);
    // Real polled uplink ports, so a circuit's WAN port is chosen, not typed.
    Route::get('/sites/{site}/wan-interfaces', [SiteController::class, 'wanInterfaces']);
    Route::get('/sites/{site}/topology', [TopologyController::class, 'site']);
    // Operator-arranged topology layout (global per site) — a NOC action, analyst+.
    Route::post('/sites/{site}/topology/refresh', [TopologyController::class, 'refresh'])->middleware(['role:analyst', 'throttle:6,1']);
    Route::post('/sites/{site}/topology/positions', [TopologyController::class, 'savePositions'])->middleware('role:analyst');
    Route::delete('/sites/{site}/topology/positions', [TopologyController::class, 'resetPositions'])->middleware('role:analyst');
    Route::get('/sites/{site}', [SiteController::class, 'show']);

    // Poller liveness — heartbeat freshness for every long-running loop, so a
    // stalled poller (a recovered circuit that never re-pings and never clears)
    // is visible in seconds instead of silently dead for hours.
    Route::get('/health/pollers', [PollerHealthController::class, 'index']);

    // Passive vulnerability posture — device firmware correlated against the CVE
    // catalog (no device scanning). Read = viewer; acknowledge = analyst.
    Route::get('/vulnerabilities/summary', [VulnerabilityController::class, 'summary']);
    Route::get('/vulnerabilities', [VulnerabilityController::class, 'index']);
    Route::get('/devices/{device}/vulnerabilities', [VulnerabilityController::class, 'forDevice']);
    // Grouped by the upgrade that fixes them: 133 findings on this fleet collapse to
    // nine OS versions, so the NOC makes nine decisions rather than one per CVE.
    Route::get('/vulnerabilities/remediation', [VulnerabilityController::class, 'remediation']);
    Route::post('/vulnerabilities/{vulnerability}/acknowledge', [VulnerabilityController::class, 'acknowledge'])->middleware('role:analyst');
    // Acknowledging was a one-way door — a mis-click hid a finding permanently.
    Route::post('/vulnerabilities/{vulnerability}/unacknowledge', [VulnerabilityController::class, 'unacknowledge'])->middleware('role:analyst');
    Route::post('/vulnerabilities/bulk-acknowledge', [VulnerabilityController::class, 'bulkAcknowledge'])->middleware(['role:analyst', 'throttle:30,1']);

    // Organization-wide topology roll-up (all sites, chain status).
    Route::get('/topology', [TopologyController::class, 'organization']);

    Route::get('/devices', [DeviceController::class, 'index']);
    // Registered before the /devices/{device} wildcard so "hostname-drift" is not
    // read as a device id.
    Route::get('/devices/hostname-drift', [DeviceHostnameController::class, 'drift']);
    Route::post('/devices/adopt-hostnames', [DeviceHostnameController::class, 'adopt'])->middleware('role:admin');
    // The trail of what a device used to be — serial, name, model, OS.
    Route::get('/devices/hardware-changes', [DeviceHostnameController::class, 'changes']);
    // The devices whose serial actually changed — the candidate set for a credential
    // reassignment after a hardware swap. It names the shared SSH profile and its login,
    // so it is for admins, like the credentials page that is its only caller.
    Route::get('/devices/replaced', [DeviceCredentialController::class, 'replaced'])->middleware('role:admin');
    // Registered before the /devices/{device} wildcard so "metrics" is not
    // captured as a device id.
    Route::get('/devices/metrics/summary', [DeviceMetricController::class, 'summary']);
    Route::get('/devices/metrics', [DeviceMetricController::class, 'index']);
    Route::get('/devices/{device}', [DeviceController::class, 'show']);
    // NetFlow/sFlow — the Flows tab: KPI summary, top talkers, per-app DPI, KQL search.
    Route::get('/devices/{device}/flows/summary', [FlowController::class, 'summary']);
    Route::get('/devices/{device}/flows/top-talkers', [FlowController::class, 'topTalkers']);
    Route::get('/devices/{device}/flows/apps', [FlowController::class, 'apps']);
    Route::get('/flows/exporters', [FlowController::class, 'exporters']);
    Route::get('/flows/overview', [FlowController::class, 'overview']);
    Route::get('/flows/timeseries', [FlowController::class, 'timeseries']);
    Route::get('/flows/values', [FlowController::class, 'values']);
    Route::get('/flows/resolve', [FlowController::class, 'resolve'])->middleware('throttle:10,1'); // MISC-02: each call can block on DNS
    Route::get('/flows/search', [FlowController::class, 'search']);
    // Put a device under maintenance / take it back out — a NOC action, analyst+.
    Route::post('/devices/{device}/maintenance', [DeviceMaintenanceController::class, 'store'])->middleware('role:analyst');
    Route::delete('/devices/{device}/maintenance', [DeviceMaintenanceController::class, 'destroy'])->middleware('role:analyst');

    Route::get('/devices/{device}/next-hop-alerts', [NextHopAlertController::class, 'index']);
    Route::get('/devices/{device}/vlans', [DeviceVlanController::class, 'index']);
    // What LLDP says is plugged into each port — surfaced on the device panel,
    // not only inside the topology payload.
    Route::get('/devices/{device}/neighbors', [DeviceNeighborController::class, 'index']);
    // Pull the latest LLDP neighbors for one device on demand (spawns snmpwalk).
    Route::post('/devices/{device}/lldp/refresh', [DeviceLldpController::class, 'refresh'])->middleware(['role:analyst', 'throttle:10,1']);
    Route::get('/devices/{device}/traps', [SnmpTrapController::class, 'index']);
    // Interface alert history for a device — cleared ones included, so a clear
    // leaves a record instead of the alert simply disappearing.
    Route::get('/devices/{device}/interface-alerts', [InterfaceAlertController::class, 'forDevice']);
    Route::get('/devices/{device}/health-history', [DeviceHealthController::class, 'history']);
    Route::get('/devices/{device}/poe', [DeviceHealthController::class, 'poe']);
    Route::post('/devices/{device}/poe/refresh', [DeviceHealthController::class, 'poeRefresh'])->middleware(['role:helpdesk', 'throttle:10,1']);
    Route::get('/poe/issues', [DeviceHealthController::class, 'poeIssues']);
    Route::post('/devices/{device}/verify', [DeviceVerifyController::class, 'store'])->middleware(['throttle:20,1', 'role:analyst']);
    // One live ICMP probe for the device page's live graph (read-only, poll-friendly).
    Route::post('/devices/{device}/ping', [DeviceController::class, 'ping'])->middleware('throttle:60,1');
    // Live CPU/memory read for the live health graph (ICMP-gated, no DB write).
    Route::post('/devices/{device}/health-live', [DeviceController::class, 'healthLive'])->middleware('throttle:40,1');
    // Looking glass — on-demand ping/traceroute/SNMP (rate-limited: each call spawns a
    // process). Help Desk and up; DeviceToolController limits which tools each may run.
    // Own counter (third argument): the live ping graph's plain throttle above would
    // otherwise eat this limit and refuse the first manual ping.
    Route::post('/devices/{device}/tools/{tool}', [DeviceToolController::class, 'run'])->middleware(['role:helpdesk', 'throttle:15,1,device-tools:']);
    // Troubleshooting log ("rebooted the cable modem"): everyone reads, Help Desk and up
    // append. Append-only — no edit or delete route.
    Route::get('/circuits/{circuit}/notes', [TroubleshootingNoteController::class, 'forCircuit']);
    Route::get('/devices/{device}/notes', [TroubleshootingNoteController::class, 'forDevice']);
    Route::get('/sites/{site}/notes', [TroubleshootingNoteController::class, 'forSite']);
    Route::post('/circuits/{circuit}/notes', [TroubleshootingNoteController::class, 'storeForCircuit'])->middleware(['role:helpdesk', 'throttle:30,1,notes:']);
    // "Under watch": circuits acting up with no alarm (dashboard). Flagging is a NOC note, Help Desk and up.
    Route::get('/watchlist', [WatchListController::class, 'index']);
    Route::post('/circuits/{circuit}/watch', [WatchListController::class, 'watch'])->middleware(['role:helpdesk', 'throttle:30,1,watch:']);
    Route::delete('/circuits/{circuit}/watch', [WatchListController::class, 'unwatch'])->middleware(['role:helpdesk', 'throttle:30,1,watch:']);
    Route::post('/devices/{device}/notes', [TroubleshootingNoteController::class, 'storeForDevice'])->middleware(['role:helpdesk', 'throttle:30,1,notes:']);

    Route::get('/interfaces', [DeviceInterfaceController::class, 'index']);
    // Literal routes before any /interfaces/{wildcard}.
    Route::get('/interfaces/top', [DeviceInterfaceController::class, 'top']);
    Route::get('/interfaces/sparklines', [DeviceInterfaceController::class, 'sparklines']);
    Route::get('/interfaces/{interface}/alerts', [InterfaceAlertController::class, 'index']);
    // NOC actions on an interface-down alert (analyst or admin — not read-only viewers).
    Route::post('/interface-alerts/{alert}/acknowledge', [InterfaceAlertController::class, 'acknowledge'])->middleware('role:analyst');
    Route::post('/interface-alerts/{alert}/clear', [InterfaceAlertController::class, 'clear'])->middleware('role:analyst');
    // Proactive health actions on an interface (errors/discards/flapping pill).
    Route::post('/interfaces/{interface}/note', [DeviceInterfaceController::class, 'saveNote'])->middleware('role:analyst');
    Route::post('/interfaces/{interface}/ack-health', [DeviceInterfaceController::class, 'acknowledgeHealth'])->middleware('role:analyst');
    Route::get('/interfaces/metrics', [InterfaceMetricController::class, 'index']);

    Route::get('/alarms', [DeviceAlarmController::class, 'index']);
    // Dependency-aware root-cause incidents (upstream failure + suppressed downstream cascade).
    Route::get('/incidents', [IncidentController::class, 'index']);
    // Searchable Active + history alarm log (dedicated Alarms page).
    Route::get('/alarms/log', [DeviceAlarmController::class, 'log']);
    // Active alarms grouped by site → ISP circuit (per-provider ticket/dispatch view).
    Route::get('/alarms/grouped', [DeviceAlarmController::class, 'grouped']);
    // Learned-MAC lookup (search by MAC / vendor, or scoped to a device/interface).
    Route::get('/mac-addresses', [MacAddressController::class, 'index']);
    // Endpoints nobody has said are ours: the baseline-and-judge list built on the MAC store.
    Route::get('/endpoint-watch', [EndpointWatchController::class, 'index']);
    Route::get('/endpoint-watch/alerts', [EndpointWatchController::class, 'alerts']);
    Route::get('/endpoint-watch/foreign', [EndpointWatchController::class, 'foreign']);
    // Hop-by-hop path for a MAC, an IP or a device, from stored MAC, ARP and LLDP data.
    Route::get('/trace', [TraceController::class, 'show'])->middleware('throttle:60,1');

    // IPAM — read-only, derived from ARP, the switch FDB, devices and circuit subnets.
    Route::get('/ipam/ranges', [IpamController::class, 'ranges']);
    Route::get('/ipam/range', [IpamController::class, 'detail']);
    Route::get('/ipam/space', [IpamController::class, 'space']);
    Route::get('/ipam/reservations', [IpReservationController::class, 'index']);
    // Operator-recorded subnet masks. ARP cannot report a mask, so where the inferred
    // /24 is wrong (10.11.0.0 is a /23) it is corrected by hand.
    Route::get('/ipam/prefixes', [IpPrefixController::class, 'index']);
    // Whole blocks held for sites that do not exist yet — the only record on this page
    // that describes intent rather than what the network reports.
    Route::get('/ipam/subnet-reservations', [SubnetReservationController::class, 'index']);
    Route::post('/alarms/{alarm}/acknowledge', [DeviceAlarmController::class, 'acknowledge'])->middleware('role:analyst');
    Route::post('/alarms/{alarm}/clear', [DeviceAlarmController::class, 'clear'])->middleware('role:analyst');
    // Bulk clear — registered before the {alarm} wildcard so "bulk-clear" is not
    // captured as an alarm id.
    Route::post('/alarms/bulk-clear', [DeviceAlarmController::class, 'bulkClear'])->middleware('role:analyst');

    // Syslog viewer (read; searchable).
    Route::get('/syslog', [SyslogController::class, 'index']);

    Route::get('/search', [SearchController::class, 'index']);

    Route::get('/tunnels', [TunnelController::class, 'index']);
    Route::get('/tunnels/{tunnel}/alerts', [TunnelAlertController::class, 'index']);
    Route::post('/tunnel-alerts/{alert}/acknowledge', [TunnelAlertController::class, 'acknowledge'])->middleware('role:analyst');
    Route::post('/tunnel-alerts/{alert}/clear', [TunnelAlertController::class, 'clear'])->middleware('role:analyst');
    Route::get('/tunnels/metrics', [TunnelMetricController::class, 'index']);

    // Unified alarm console — one list + one clear/ack path across every alert type
    // (device, tunnel, interface, circuit, next-hop). Read = any authed user; the
    // ack/clear NOC actions = analyst.
    Route::get('/alerts', [AlertConsoleController::class, 'index']);
    Route::post('/alerts/acknowledge', [AlertConsoleController::class, 'acknowledge'])->middleware(['role:analyst', 'throttle:60,1']);
    Route::post('/alerts/clear', [AlertConsoleController::class, 'clear'])->middleware(['role:analyst', 'throttle:60,1']);

    Route::get('/isp-providers', [IspProviderController::class, 'index']);
    Route::get('/isp-providers/{isp_provider}/overview', [IspProviderController::class, 'overview']);

    Route::get('/circuits', [CircuitController::class, 'index']);
    // Registered before the /circuits/{circuit} wildcard so "metrics" is not
    // captured as a circuit id.
    Route::get('/circuits/metrics/summary', [CircuitMetricController::class, 'summary']);
    Route::get('/circuits/metrics', [CircuitMetricController::class, 'index']);
    Route::get('/circuits/{circuit}', [CircuitController::class, 'show']);
    Route::get('/circuits/{circuit}/bandwidth', [CircuitController::class, 'bandwidth']);
    // One live SNMP counter read for the circuit's live bandwidth graph (no DB write).
    Route::post('/circuits/{circuit}/bandwidth-live', [CircuitController::class, 'bandwidthLive'])->middleware('throttle:60,1');
    Route::get('/circuits/{circuit}/alerts', [CircuitAlertController::class, 'index']);
    // Merged outage story: circuit + EdgeConnect + next-hop alerts, envelope, flapping.
    Route::get('/circuits/{circuit}/history', [CircuitController::class, 'history']);
    Route::get('/circuits/{circuit}/path-metrics', [CircuitMetricController::class, 'path']);
    // A loss test run from the site's SD-WAN appliance: evidence for the carrier. It
    // opens SSH to production gear for a few minutes, so starting one is a NOC action.
    Route::get('/circuits/{circuit}/loss-tests', [\App\Http\Controllers\Api\CircuitLossTestController::class, 'index'])->middleware('role:helpdesk');
    Route::post('/circuits/{circuit}/loss-tests', [\App\Http\Controllers\Api\CircuitLossTestController::class, 'store'])->middleware(['role:analyst', 'throttle:6,1,loss-test:']);
    // Contract renewal history (accountability trail) — readable by any role.
    Route::get('/circuits/{circuit}/renewals', [CircuitController::class, 'renewals']);
    // NOC actions on a circuit outage (analyst or admin, mirroring the alarm
    // ack/clear workflow): record the ISP ticket, acknowledge, clear, dispatch.
    Route::post('/circuits/{circuit}/ticket', [CircuitAlertController::class, 'ticket'])->middleware('role:analyst');
    // Current ISP ticket + field-dispatch ETA on the circuit (work even when there's no
    // open outage — e.g. an SD-WAN transport degrade). Single source of truth for both pages.
    // The trail behind the current number: every ticket raised on this circuit, what
    // it was raised for, by whom, and when it closed. Read-only, so viewer may see it.
    Route::get('/circuits/{circuit}/isp-tickets', [CircuitController::class, 'ispTicketHistory']);
    // Hop-by-hop path probes and loss episodes — what the carrier asks for. Reads
    // are open to every role; tracing on demand is a NOC action and rate-limited.
    Route::get('/circuits/{circuit}/traces', [CircuitController::class, 'traces']);
    Route::get('/circuits/{circuit}/loss-episodes', [CircuitController::class, 'lossEpisodes']);
    // Lumen NORA — email-driven carrier ticketing. The carrier's mail is read by Help
    // Desk and up (the full mailbox stays super admin); sending and recording the reply
    // are NOC actions.
    Route::get('/circuits/{circuit}/nora', [NoraController::class, 'history'])->middleware('role:helpdesk');
    Route::get('/circuits/{circuit}/nora/preview', [NoraController::class, 'preview']);
    Route::post('/circuits/{circuit}/nora/send', [NoraController::class, 'send'])->middleware(['role:analyst', 'throttle:20,1']);
    Route::post('/circuits/{circuit}/nora/{noraRequest}/ticket', [NoraController::class, 'recordTicket'])->middleware('role:analyst');
    // Can this deployment reach the NOC mailbox through Graph? Reads only; sends nothing.
    Route::get('/nora/graph-check', [NoraController::class, 'graphCheck'])->middleware(['role:admin', 'throttle:6,1']);
    // Every NORA email and reply, in full, across circuits. Super admin only.
    Route::get('/nora/mailbox', [NoraController::class, 'mailbox'])->middleware('role:super_admin');

    // Which options each role has. Only a super admin sets it: an admin who could
    // would hand their own role whatever it lacks.
    Route::get('/role-access', [\App\Http\Controllers\Api\RoleAccessController::class, 'show'])->middleware('role:super_admin');
    Route::put('/role-access', [\App\Http\Controllers\Api\RoleAccessController::class, 'update'])->middleware('role:super_admin');

    // Work Lumen asked of us, read off verified NORA replies. Help Desk and up.
    // Hardware returns. Anyone signed in can read them; changing one is NOC work.
    Route::get('/rmas', [RmaController::class, 'index']);
    Route::get('/rmas/{rma}', [RmaController::class, 'show']);
    Route::post('/rmas', [RmaController::class, 'store'])->middleware(['role:analyst', 'throttle:30,1']);
    Route::put('/rmas/{rma}', [RmaController::class, 'update'])->middleware(['role:analyst', 'throttle:60,1']);
    Route::delete('/rmas/{rma}', [RmaController::class, 'destroy'])->middleware('role:admin');

    Route::get('/isp-tasks', [IspTaskController::class, 'index'])->middleware('role:helpdesk');
    Route::post('/isp-tasks/{task}/claim', [IspTaskController::class, 'claim'])->middleware(['role:helpdesk', 'throttle:30,1,isp-tasks:']);
    Route::post('/isp-tasks/{task}/done', [IspTaskController::class, 'done'])->middleware(['role:helpdesk', 'throttle:30,1,isp-tasks:']);
    Route::post('/isp-tasks/{task}/dismiss', [IspTaskController::class, 'dismiss'])->middleware(['role:helpdesk', 'throttle:30,1,isp-tasks:']);
    // Emailing the carrier as the NOC is an analyst action everywhere else; here too.
    Route::post('/isp-tasks/{task}/reply', [IspTaskController::class, 'reply'])->middleware(['role:analyst', 'throttle:10,1,isp-tasks-send:']);
    Route::post('/isp-tasks/{task}/send', [IspTaskController::class, 'send'])->middleware(['role:analyst', 'throttle:10,1,isp-tasks-send:']);
    Route::post('/circuits/{circuit}/trace', [CircuitController::class, 'trace'])->middleware(['role:analyst', 'throttle:10,1']);
    Route::post('/circuits/{circuit}/isp-ticket', [CircuitController::class, 'setIspTicket'])->middleware('role:analyst');
    Route::post('/circuits/{circuit}/isp-dispatch', [CircuitController::class, 'setDispatch'])->middleware('role:analyst');
    Route::post('/circuits/{circuit}/acknowledge', [CircuitAlertController::class, 'acknowledge'])->middleware('role:analyst');
    Route::post('/circuits/{circuit}/clear', [CircuitAlertController::class, 'clear'])->middleware('role:analyst');
    Route::post('/circuits/{circuit}/dispatch', [CircuitAlertController::class, 'dispatch'])->middleware('role:analyst');
    // Take a circuit in/out of monitoring (planned disconnect / maintenance) —
    // a config change, so admin-only (the ack/clear NOC actions above stay open).
    Route::post('/circuits/{circuit}/monitoring', [CircuitController::class, 'setMonitoring'])->middleware('role:admin');

    Route::middleware('role:admin')->group(function () {
        // Saying which endpoints are ours decides what the network treats as a stranger.
        Route::post('/endpoint-watch/baseline', [EndpointWatchController::class, 'baseline']);
        Route::post('/endpoint-watch/verdict', [EndpointWatchController::class, 'verdict']);
        Route::post('/endpoint-watch/import', [EndpointWatchController::class, 'import']);
        // Sends pings and port checks onto the site's LAN, so it is rate-limited.
        Route::post('/endpoint-watch/probe', [EndpointWatchController::class, 'probe'])->middleware('throttle:6,1');
        // Recording an address by hand is a config action: the NAT pools and VIPs that
        // no protocol reports, without which the space reads as free.
        // Changing a mask re-groups every address inside it and re-bases capacity —
        // configuration, so admin, like the rest of IPAM's CRUD.
        Route::post('/ipam/prefixes', [IpPrefixController::class, 'store']);
        Route::put('/ipam/prefixes/{ipPrefix}', [IpPrefixController::class, 'update']);
        Route::delete('/ipam/prefixes/{ipPrefix}', [IpPrefixController::class, 'destroy']);
        Route::post('/ipam/subnet-reservations', [SubnetReservationController::class, 'store']);
        Route::put('/ipam/subnet-reservations/{subnetReservation}', [SubnetReservationController::class, 'update']);
        Route::post('/ipam/subnet-reservations/{subnetReservation}/release', [SubnetReservationController::class, 'release']);
        Route::delete('/ipam/subnet-reservations/{subnetReservation}', [SubnetReservationController::class, 'destroy']);
        Route::post('/ipam/reservations', [IpReservationController::class, 'store']);
        Route::put('/ipam/reservations/{ipReservation}', [IpReservationController::class, 'update']);
        Route::delete('/ipam/reservations/{ipReservation}', [IpReservationController::class, 'destroy']);

        Route::post('/sites/geocode', [SiteController::class, 'geocode']);
        Route::post('/sites/import', [SiteImportController::class, 'import']);
        Route::post('/sites/contacts/refresh', [SiteImportController::class, 'refreshContacts']);
        Route::get('/sites/contacts/status', [SiteImportController::class, 'contactsStatus']);
        Route::post('/devices/import', [DeviceImportController::class, 'import']);
        Route::post('/circuits/import', [CircuitImportController::class, 'import']);
        Route::post('/circuits/dedupe', [CircuitController::class, 'dedupe']);
        Route::post('/sites', [SiteController::class, 'store']);
        Route::put('/sites/{site}', [SiteController::class, 'update']);
        Route::delete('/sites/{site}', [SiteController::class, 'destroy']);

        Route::post('/devices', [DeviceController::class, 'store']);
        Route::put('/devices/{device}', [DeviceController::class, 'update']);
        Route::delete('/devices/{device}', [DeviceController::class, 'destroy']);
        Route::post('/devices/{device}/lldp/enable', [DeviceLldpController::class, 'enable']);

        // Mute false "interface down" alarms (unused admin-up ports) at onboarding.
        Route::post('/interfaces/suppress-down', [DeviceInterfaceController::class, 'suppressDown']);
        Route::post('/interfaces/{interface}/suppress', [DeviceInterfaceController::class, 'suppress']);
        Route::post('/interfaces/{interface}/unsuppress', [DeviceInterfaceController::class, 'unsuppress']);

        Route::post('/isp-providers', [IspProviderController::class, 'store']);
        Route::put('/isp-providers/{isp_provider}', [IspProviderController::class, 'update']);
        Route::delete('/isp-providers/{isp_provider}', [IspProviderController::class, 'destroy']);

        Route::post('/circuits', [CircuitController::class, 'store']);
        Route::post('/circuits/{circuit}/renew', [CircuitController::class, 'renew']);
        Route::put('/circuits/{circuit}', [CircuitController::class, 'update']);
        Route::delete('/circuits/{circuit}', [CircuitController::class, 'destroy']);
        Route::put('/circuits/{circuit}/alerts/{alert}', [CircuitAlertController::class, 'update']);

        // Reusable SNMP credential profiles (secrets encrypted at rest, never
        // returned by the API). Discovery is an admin/NOC-engineer function.
        Route::get('/snmp-credentials', [SnmpCredentialController::class, 'index']);
        Route::post('/snmp-credentials', [SnmpCredentialController::class, 'store']);
        Route::put('/snmp-credentials/{snmp_credential}', [SnmpCredentialController::class, 'update']);
        Route::delete('/snmp-credentials/{snmp_credential}', [SnmpCredentialController::class, 'destroy']);

        // Shared SSH credential profiles (password encrypted at rest, never
        // returned). Devices link to one instead of storing inline creds.
        Route::get('/ssh-credentials', [SshCredentialController::class, 'index']);
        Route::post('/ssh-credentials', [SshCredentialController::class, 'store']);
        Route::put('/ssh-credentials/{ssh_credential}', [SshCredentialController::class, 'update']);
        Route::delete('/ssh-credentials/{ssh_credential}', [SshCredentialController::class, 'destroy']);

        // Move many devices onto one profile at once — what a hardware swap needs.
        // Each device is authenticated with the new credential before its row is
        // written, so a wrong profile cannot silently take the SSH pollers down
        // across a swathe of the fleet.
        Route::post('/devices/bulk-ssh-credential', [DeviceCredentialController::class, 'bulkAssign']);

        // Alerting & notifications.
        Route::get('/notification-channels', [NotificationChannelController::class, 'index']);
        Route::post('/notification-channels', [NotificationChannelController::class, 'store']);
        Route::put('/notification-channels/{notification_channel}', [NotificationChannelController::class, 'update']);
        Route::delete('/notification-channels/{notification_channel}', [NotificationChannelController::class, 'destroy']);
        Route::post('/notification-channels/{notification_channel}/test', [NotificationChannelController::class, 'test'])->middleware('throttle:15,1');

        Route::get('/mail-settings', [MailSettingController::class, 'show']);
        Route::put('/mail-settings', [MailSettingController::class, 'update']);
        Route::post('/mail-settings/test', [MailSettingController::class, 'test'])->middleware('throttle:6,1');

        // Dashboard basemap provider key (CARTO watermarks keyless tiles).
        Route::get('/map-settings', [MapSettingController::class, 'show']);
        Route::put('/map-settings', [MapSettingController::class, 'update']);
        Route::post('/map-settings/test', [MapSettingController::class, 'test'])->middleware('throttle:10,1');
        Route::post('/map-settings/flush', [MapSettingController::class, 'flush'])->middleware('throttle:6,1');

        Route::get('/maintenance-windows', [MaintenanceWindowController::class, 'index']);
        Route::post('/maintenance-windows', [MaintenanceWindowController::class, 'store']);
        Route::put('/maintenance-windows/{maintenance_window}', [MaintenanceWindowController::class, 'update']);
        Route::delete('/maintenance-windows/{maintenance_window}', [MaintenanceWindowController::class, 'destroy']);

        Route::get('/notification-logs', [NotificationLogController::class, 'index']);

        Route::get('/discovery/scans', [DiscoveryScanController::class, 'index']);
        Route::post('/discovery/scans', [DiscoveryScanController::class, 'store']);
        Route::get('/discovery/scans/{discovery_scan}', [DiscoveryScanController::class, 'show']);
        Route::delete('/discovery/scans/{discovery_scan}', [DiscoveryScanController::class, 'destroy']);
        Route::post('/discovery/scans/{discovery_scan}/import', [DiscoveryScanController::class, 'import']);
        Route::post('/discovery/discovered/{discovered_device}/ignore', [DiscoveryScanController::class, 'ignore']);

        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        // Admin unenroll — reset a user's 2FA so they register a fresh authenticator.
        Route::post('/users/{user}/reset-two-factor', [UserController::class, 'resetTwoFactor']);
        Route::delete('/users/{user}', [UserController::class, 'destroy']);

        Route::get('/updates/check', [UpdateController::class, 'check']);

        Route::get('/audit-logs', [AuditLogController::class, 'index']);
    });

    // Email check — for Help Desk staff given the per-user permission (and super-admins).
    // It runs the header analysis and can hand the result to security as a case; it
    // gives no access to cases, other lookups or the rest of OSINT.
    // The limit has its own counter (third argument). Without it every plain
    // `throttle:n,m` in this file counts into ONE per-user total, so a user who had
    // just loaded a few pages was refused on the first check.
    Route::middleware(['email-check', 'throttle:20,1,email-check:'])->prefix('email-check')->group(function () {
        Route::post('/analyze', [EmailCheckController::class, 'analyze']);
        Route::post('/escalate', [EmailCheckController::class, 'escalate']);
    });

    // OSINT tool — SUPER-ADMIN only (a tier above admin; existing admins are excluded).
    // Lookups shell out to local tools + external APIs and are audit-logged. Domain/phone
    // lookups spawn a process or hit a provider, so they're rate-limited.
    Route::middleware('role:super_admin')->prefix('osint')->group(function () {
        Route::get('/integrations', [OsintIntegrationController::class, 'index']);
        Route::post('/integrations/{provider}', [OsintIntegrationController::class, 'update']);
        Route::post('/integrations/{provider}/test', [OsintIntegrationController::class, 'test']);

        Route::middleware('throttle:30,1,osint-lookup:')->group(function () {
            Route::post('/lookup/domain', [OsintController::class, 'domain']);
            Route::post('/lookup/email', [OsintController::class, 'email']);
            Route::post('/lookup/headers', [OsintController::class, 'headers']);
            Route::post('/lookup/ip', [OsintController::class, 'ip']);
            Route::post('/lookup/phone', [OsintController::class, 'phone']);
        });

        Route::get('/reports', [OsintCaseController::class, 'reports']);
        Route::post('/cases/{case}/acknowledge', [OsintCaseController::class, 'acknowledge']);
        Route::get('/cases', [OsintCaseController::class, 'index']);
        Route::post('/cases', [OsintCaseController::class, 'store']);
        Route::get('/cases/{case}', [OsintCaseController::class, 'show']);
        Route::post('/cases/{case}/iocs', [OsintCaseController::class, 'addIoc']);
        Route::post('/cases/{case}/status', [OsintCaseController::class, 'updateStatus']);
        Route::get('/cases/{case}/export', [OsintCaseController::class, 'export']);
    });
});
