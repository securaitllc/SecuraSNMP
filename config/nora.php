<?php

return [
    // Lumen NORA — Network Operations Response Agent. An email-driven service agent:
    // open a repair ticket, run service checks, check status, escalate, close — all by
    // email, threaded. Replies come back in the same thread with the ticket number.
    'enabled' => (bool) env('NORA_ENABLED', false),

    'address' => env('NORA_ADDRESS', 'NORA@lumen.com'),

    // Where an answer to a Lumen ticket update may be sent: the address in the
    // update's own reply link, and only if it is listed here.
    'portal_reply_to' => env('NORA_PORTAL_REPLY_TO', 'smc@lumen.com'),

    // NORA only acts on mail from an address registered in Lumen SMCM. A human does
    // that registration ONCE from this mailbox; every message Nodus sends is from it.
    'from_address' => env('NORA_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
    'from_name' => env('NORA_FROM_NAME', 'Massey Services NOC'),

    // Microsoft Graph, app-only, for sending from and reading the NOC mailbox. The app
    // registration is limited in Exchange (RBAC for Applications) to that one mailbox,
    // so these credentials cannot read any other mailbox in the tenant. When unset,
    // sending falls back to the Laravel mailer and replies are not read.
    'graph' => [
        'tenant_id' => env('NORA_GRAPH_TENANT_ID'),
        'client_id' => env('NORA_GRAPH_CLIENT_ID'),
        'client_secret' => env('NORA_GRAPH_CLIENT_SECRET'),
    ],

    // The exact Lumen addresses whose mail Nodus acts on (NORA, the ticket portal's
    // notifier), comma-separated. Empty = any authenticated @lumen.com sender, as before.
    // The NORA mailbox page lists the sender of every mail received: fill this from it.
    'trusted_senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('NORA_TRUSTED_SENDERS', ''))))),

    // Other addresses that deliver into the NOC mailbox (an alias or a distribution
    // list Lumen writes to), comma-separated. Lumen mail outside our own threads is
    // acted on only when it was addressed (To or Cc) to the mailbox or one of these.
    'recipient_aliases' => array_values(array_filter(array_map('trim', explode(',', (string) env('NORA_RECIPIENT_ALIASES', ''))))),

    // How often the inbox reader looks for NORA's replies.
    'poll_seconds' => (int) env('NORA_POLL_SECONDS', 120),

    // Carrier names on circuits that route to NORA. Matched case-insensitively.
    'carriers' => ['lumen', 'level3', 'level 3', 'centurylink'],

    // Advisory gates shown on the preview. Phase 1 is human-in-the-loop, so they warn
    // rather than block — but the breaker warning is the one that matters: NORA filters
    // "suspicious" senders, and a burst of tickets from one address would get this
    // mailbox flagged, after which nothing from Nodus reaches Lumen at all.
    'sustained_minutes' => (int) env('NORA_SUSTAINED_MINUTES', 10),
    'breaker_pct' => (int) env('NORA_BREAKER_PCT', 5),
    'breaker_min' => (int) env('NORA_BREAKER_MIN', 3),

    // When a verified NORA reply asks only for facts Nodus has on file (site address,
    // site contact, account number, circuit ID), answer it without waiting for a
    // person. Anything else becomes a task with a draft. Capped per circuit per day so
    // a confused exchange can never turn into a mail loop with the carrier.
    'auto_answer' => (bool) env('NORA_AUTO_ANSWER', true),
    'auto_answer_daily_cap' => (int) env('NORA_AUTO_ANSWER_DAILY_CAP', 2),
    // "May we perform remote intrusive testing?" is answered from the circuit's state
    // (NOC decision of 2026-12-25): any time while it is down, after hours only while it
    // carries traffic. See NoraLossFacts::intrusiveTesting. A value set here replaces
    // that rule with one fixed answer for every request.
    'intrusive_testing' => env('NORA_INTRUSIVE_TESTING', ''),
];
