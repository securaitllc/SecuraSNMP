<?php

return [
    /*
     * VLANs whose endpoints are never judged: guest and visitor networks, where
     * strangers are expected. Matched against the VLAN label or tag the switch
     * reports, case-insensitive, comma-separated.
     */
    'ignore_vlans' => array_values(array_filter(array_map(
        fn (string $v) => strtolower(trim($v)),
        explode(',', (string) env('ENDPOINT_WATCH_IGNORE_VLANS', '999,guest,visitor'))
    ))),

    /*
     * VLANs of a staff "personal devices" Wi-Fi. A made-up (randomised) address seen
     * only there is somebody's own phone: set aside, never judged. A real, fixed
     * address on the same VLAN is still judged, so company devices that should be on
     * an inventory list keep showing until they are. Empty unless set.
     */
    'personal_vlans' => array_values(array_filter(array_map(
        fn (string $v) => strtolower(trim($v)),
        explode(',', (string) env('ENDPOINT_WATCH_PERSONAL_VLANS', ''))
    ))),

    /*
     * Active probing. Both switches are OFF unless set, because they send traffic the
     * network has not seen from this host before.
     *
     * probe: ask each unjudged endpoint what it is (ping, reverse DNS, a few TCP
     * ports). A handful of packets per endpoint, once a day.
     *
     * sweep: ping every address of every LAN range a site is seen using, once a day,
     * so that quiet devices show up in the gateway ARP tables and get an address.
     */
    'probe' => [
        'enabled' => (bool) env('ENDPOINT_PROBE_ENABLED', false),
        'per_pass' => (int) env('ENDPOINT_PROBE_PER_PASS', 40),
        'recheck_hours' => (int) env('ENDPOINT_PROBE_RECHECK_HOURS', 24),
    ],
    'sweep' => [
        'enabled' => (bool) env('ENDPOINT_SWEEP_ENABLED', false),
        'every_hours' => (int) env('ENDPOINT_SWEEP_HOURS', 24),
        'ranges_per_site' => (int) env('ENDPOINT_SWEEP_RANGES_PER_SITE', 8),
        'concurrency' => (int) env('ENDPOINT_SWEEP_CONCURRENCY', 24),
    ],
];
