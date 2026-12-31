<?php

// Poll intervals (seconds) for the continuous monitors. Defaults keep the
// original 5-minute cadence; lower them (e.g. 60–90s) on WAN-critical edges for
// faster detection/clear, at the cost of more SSH/SNMP load. Floored at 30s.
return [
    // Consecutive missed ICMP polls before a device is declared DOWN (critical
    // alarm). down_threshold × device_interval = detection time. Defaults 3 × 30s =
    // a 90s debounce — fast enough to catch a reboot, still 3 misses so one dropped
    // ping on a flaky WAN link doesn't false-alarm. Tune per network tolerance.
    'down_threshold' => (int) env('DEVICE_DOWN_POLLS', 3),

    // How often each device is pinged (parallel pool, cheap). Lower = faster
    // device-down detection + clear, more ping rows. Floored at 15s.
    'device_interval' => (int) env('DEVICE_POLL_SECONDS', 30),

    // How many devices health:monitor polls concurrently (a subprocess pool). Higher
    // = faster full sweep, more transient memory (~40MB per PHP subprocess). Lower it
    // on a memory-constrained host.
    'health_concurrency' => (int) env('HEALTH_CONCURRENCY', 10),

    // How many devices the interface sweep polls at once (interfaces:poll-device pool).
    // Higher = a faster full sweep, more transient memory (~40MB per PHP subprocess) and
    // SNMP load. 20 keeps the whole fleet's interfaces fresh within ~1 cycle; lower it if
    // the host is memory-constrained, raise it (INTERFACE_CONCURRENCY) for even faster.
    'interface_concurrency' => (int) env('INTERFACE_CONCURRENCY', 20),

    // How many EdgeConnect appliances the SSH sweeps (nexthops:poll + edgeconnect:verify)
    // poll at once. Deliberately CONSERVATIVE — SSH sessions (phpseclib) are heavier than
    // an snmpwalk, and the two SSH sweeps run simultaneously, so 6 keeps their combined
    // subprocess memory modest while still collapsing the ~260s sequential sweep to well
    // under the stale threshold. Raise SSH_CONCURRENCY only if the host has headroom.
    'ssh_concurrency' => (int) env('SSH_CONCURRENCY', 6),
    // circuits:paths — ping out each SD-WAN circuit's WAN from its Silver Peak.
    'circuit_path_interval' => (int) env('CIRCUIT_PATH_SECONDS', 60),
    'circuit_path_concurrency' => (int) env('CIRCUIT_PATH_CONCURRENCY', 8),
    // Polls a circuit anomaly (loss/latency, gateway or SD-WAN path) must hold for.
    // An ISP ticket is closed on our side once its circuit has been healthy this many
    // hours (sooner when Lumen itself reports it resolved). 0 = never close automatically.
    'isp_ticket_stable_hours' => (int) env('ISP_TICKET_STABLE_HOURS', 24),

    'circuit_anomaly_polls' => (int) env('CIRCUIT_ANOMALY_POLLS', 2),

    // When the NOC sees a loss episode start, ask the site's SD-WAN appliance to confirm
    // it (a bounded ping out the circuit's WAN port, over SSH). Set LOSS_AUTO_CONFIRM=false
    // to stop Nodus opening those sessions on its own; the Run loss test button still works.
    'loss_auto_confirm' => (bool) env('LOSS_AUTO_CONFIRM', true),

    // LLDP sweep pools (lldp:discover). SNMP matches the interface sweep. SSH stays
    // below the appliance's session limit, since the next-hop and tunnel sweeps hold
    // up to SSH_CONCURRENCY sessions each at the same time.
    'lldp_snmp_concurrency' => (int) env('LLDP_SNMP_CONCURRENCY', 20),
    'lldp_ssh_concurrency' => (int) env('LLDP_SSH_CONCURRENCY', 10),

    // Most forwarding-table entries stored from one switch in one MAC poll. Far above
    // any real access switch; a table past it is logged and cut to this many.
    'mac_max_entries_per_poll' => (int) env('MAC_MAX_ENTRIES_PER_POLL', 20000),

    'nexthop_interval' => (int) env('POLL_NEXTHOP_SECONDS', 300),
    'interface_interval' => (int) env('POLL_INTERFACE_SECONDS', 300),
    'edgeconnect_interval' => (int) env('POLL_EDGECONNECT_SECONDS', 300),

    // EdgeConnect ALARM reconciliation runs on its own fast loop (raise/clear
    // latency), separate from the heavier 5-minute health poll. Default 90s.
    'edgeconnect_alarm_interval' => (int) env('POLL_EDGECONNECT_ALARM_SECONDS', 90),

    // FortiGate firewalls: VPN tunnel state, HA sync, memory/disk/CPU. Same
    // reasoning as the EdgeConnect cadence — alarms are the operational priority
    // and the walks are light.
    // Switch PoE: budget, draw, port states (SNMP) and the switch's own PoE alarms
    // (`show chassis alarms`, SSH). One switch after another, so it stays light.
    // Days after a replacement arrives by which the failed unit should be shipped
    // back, when the RMA carries no date of its own. Check the vendor's own terms.
    'rma_return_days' => (int) env('RMA_RETURN_DAYS', 10),

    'poe_interval' => (int) env('POLL_POE_SECONDS', 900),

    'fortigate_alarm_interval' => (int) env('POLL_FORTIGATE_ALARM_SECONDS', 90),
];
