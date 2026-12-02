<?php

namespace App\Services\Osint;

/**
 * The indicators a lookup result yields, each with the reason it matters. Built on
 * the server from the stored result, so a case never depends on what a browser sent.
 */
class OsintIocs
{
    /** @return list<array{type: string, value: string, confidence: string, source: string, note: string}> */
    public static function fromHeaders(array $result): array
    {
        $iocs = [];
        $from = $result['summary']['from'] ?? [];
        $roles = ['from' => 'Sender shown in the From line', 'reply_to' => 'Address replies are sent to', 'return_path' => 'Bounce address (Return-Path)'];
        foreach ($roles as $k => $role) {
            if ($a = $result['summary'][$k]['address'] ?? null) {
                $iocs[$a] ??= ['type' => 'email', 'value' => $a, 'confidence' => 'high', 'source' => 'header', 'note' => $role.'.'];
            }
        }
        if ($base = $from['base'] ?? null) {
            $d = $result['sender_domain'] ?? null;
            $iocs[$base] = ['type' => 'domain', 'value' => $base, 'confidence' => 'high', 'source' => 'header',
                'note' => $d ? self::domainNote($d) : 'Domain of the sender shown in the From line.'];
        }
        if ($ip = $result['origin']['ip'] ?? null) {
            $iocs[$ip] = ['type' => 'ip', 'value' => $ip, 'confidence' => 'medium', 'source' => 'header',
                'note' => trim('IP the message was sent from. '.self::ipNote($result['origin']))];
        }

        return array_values($iocs);
    }

    /** Why a domain is on a case, in one line: verdict first, then the reasons. */
    public static function domainNote(array $r): string
    {
        $why = $r['risk']['reasons'] !== [] ? implode('; ', $r['risk']['reasons']) : ($r['profile'][0] ?? 'No strong signals');

        return mb_substr(ucfirst($r['risk']['verdict'])." {$r['risk']['score']}/100. {$why}.", 0, 500);
    }

    public static function ipNote(array $ip): string
    {
        $where = implode(', ', array_filter([$ip['org'] ?? null, $ip['city'] ?? null, $ip['country'] ?? null]));
        $flags = implode(', ', array_keys(array_filter([
            'on threat lists' => $ip['is_threat'] ?? false, 'proxy' => $ip['is_proxy'] ?? false,
            'VPN' => $ip['is_vpn'] ?? false, 'Tor exit' => $ip['is_tor'] ?? false,
        ])));

        return trim(($where !== '' ? $where.'.' : '').($flags !== '' ? ' Flagged: '.$flags.'.' : ''));
    }
}
