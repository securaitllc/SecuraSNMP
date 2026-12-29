<?php

namespace App\Services;

use App\Models\Site;

/**
 * Brings each site's contacts in line with the company directory.
 *
 * The directory lists every service center with its phone, fax and people. Nodus keeps
 * one general manager, one office manager and one service manager per site, and hands
 * them to the carrier as the site contact, so a manager who left is worse than none.
 *
 * Rules:
 *   - a center is matched to a site by its number only; nothing is ever created;
 *   - only contact fields change (main phone, fax, the three managers), never the
 *     site's name, address, hours or lease;
 *   - a role the directory no longer lists is cleared;
 *   - with several service managers (Pest, Termite, Lawn ...) the plain "Service
 *     Manager" is kept, else the first one listed;
 *   - a person's phone is the mobile number when there is one, else the direct line.
 */
class DirectoryContactRefresh
{
    public const FIELDS = [
        'main_phone', 'fax',
        'gm_name', 'gm_phone', 'gm_ext',
        'om_name', 'om_phone', 'om_ext',
        'sm_name', 'sm_phone', 'sm_ext',
    ];

    private const ROLES = ['gm' => 'general manager', 'om' => 'office manager', 'sm' => 'service manager'];

    private const LABELS = [
        'main_phone' => 'Main phone', 'fax' => 'Fax',
        'gm_name' => 'General manager', 'gm_phone' => 'General manager phone', 'gm_ext' => 'General manager ext',
        'om_name' => 'Office manager', 'om_phone' => 'Office manager phone', 'om_ext' => 'Office manager ext',
        'sm_name' => 'Service manager', 'sm_phone' => 'Service manager phone', 'sm_ext' => 'Service manager ext',
    ];

    /**
     * @param  list<array<string, mixed>>  $centers  the directory's service center list
     * @return array{matched: int, unmatched_centers: int, sites_changed: int, roles_cleared: int, changes: list<array<string, mixed>>}
     */
    public function run(array $centers, bool $apply): array
    {
        $sites = Site::whereNotNull('site_number')->get()->keyBy(fn (Site $s) => $this->pad((string) $s->site_number));
        $matched = 0;
        $unmatched = 0;
        $cleared = 0;
        $changes = [];
        $seen = [];

        foreach ($centers as $center) {
            $number = $this->pad((string) ($center['serviceCenterNumber'] ?? ''));
            $site = $number === null ? null : $sites->get($number);
            // A number listed twice says nothing certain about either entry.
            if (! $site || isset($seen[$number])) {
                $unmatched++;

                continue;
            }
            $seen[$number] = true;
            $matched++;

            $fields = [];
            foreach ($this->contacts($center) as $key => $new) {
                $old = $this->clean($site->{$key});
                if ($this->same($key, $old, $new)) {
                    continue;
                }
                $fields[] = ['field' => $key, 'label' => self::LABELS[$key], 'from' => $old, 'to' => $new];
                if ($new === null && str_ends_with($key, '_name')) {
                    $cleared++;
                }
            }
            if ($fields === []) {
                continue;
            }
            $changes[] = ['site_id' => $site->id, 'site' => $site->name, 'number' => $site->site_number, 'fields' => $fields];
            if ($apply) {
                $site->update(array_column($fields, 'to', 'field'));
            }
        }

        return ['matched' => $matched, 'unmatched_centers' => $unmatched, 'sites_changed' => count($changes), 'roles_cleared' => $cleared, 'changes' => $changes];
    }

    /**
     * One directory center as Nodus contact fields.
     *
     * @param  array<string, mixed>  $center
     * @return array<string, ?string>
     */
    public function contacts(array $center): array
    {
        $out = ['main_phone' => $this->clean($center['phoneNumber'] ?? null), 'fax' => $this->clean($center['fax'] ?? null)];
        $people = array_values(array_filter((array) ($center['employees'] ?? []), 'is_array'));

        foreach (self::ROLES as $key => $title) {
            $role = array_values(array_filter($people, fn ($p) => str_starts_with($this->title($p), $title) && $this->clean($p['name'] ?? null) !== null));
            $exact = array_values(array_filter($role, fn ($p) => $this->title($p) === $title));
            $p = $exact[0] ?? $role[0] ?? null;

            $out[$key.'_name'] = $p ? $this->clean($p['name']) : null;
            $out[$key.'_phone'] = $p ? ($this->clean($p['mobileNumber'] ?? null) ?? $this->clean($p['directNumber'] ?? null)) : null;
            $out[$key.'_ext'] = $p ? $this->clean($p['extension'] ?? null) : null;
        }

        return $out;
    }

    /** The title in lower case, with the directory's own misspelling read as meant. */
    private function title(array $p): string
    {
        return str_replace('manger', 'manager', strtolower(trim((string) ($p['title'] ?? ''))));
    }

    private function clean(mixed $v): ?string
    {
        $v = trim((string) preg_replace('/\s+/', ' ', (string) ($v ?? '')));

        return $v === '' ? null : $v;
    }

    /** Phone numbers compare by digits, names without regard to case: neither is a change worth a row. */
    private function same(string $key, ?string $old, ?string $new): bool
    {
        if ($old === null || $new === null) {
            return $old === $new;
        }
        if (str_ends_with($key, '_name')) {
            return strcasecmp($old, $new) === 0;
        }

        return preg_replace('/\D/', '', $old) === preg_replace('/\D/', '', $new);
    }

    private function pad(string $n): ?string
    {
        $digits = preg_replace('/\D/', '', $n);

        return $digits === '' || strlen($digits) > 4 ? null : str_pad(ltrim($digits, '0'), 3, '0', STR_PAD_LEFT);
    }
}
