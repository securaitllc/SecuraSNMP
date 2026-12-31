<?php

namespace App\Support;

use App\Models\RoleAccess;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What each role may use, option by option.
 *
 * The role ladder (App\Support\Roles) stays the default: every option below names
 * the lowest role that has it out of the box. A super admin can then give an
 * option to a lower role or take it away from a role that has it. Only those
 * differences are stored (role_access).
 *
 * An option is a set of API routes. Routes that are not listed here are not
 * affected: they follow the role ladder alone. That covers the core pages nobody
 * can work without, and the parts that are never handed down: users, credentials,
 * notification and mail settings, the audit log, OSINT.
 *
 * super_admin always has every option. display is a wall screen and has none.
 */
final class Access
{
    /** Roles whose options can be changed, lowest first. */
    public const ROLES = ['viewer', 'helpdesk', 'analyst', 'admin'];

    private const CACHE_KEY = 'role_access.overrides';

    /**
     * key => [label, group, lowest role that has it by default, routes].
     * A route is "METHOD uri" as Laravel names it, without the api/ prefix; a
     * trailing * matches the rest of the path.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    public const FEATURES = [
        // Pages
        'view.topology' => ['Topology', 'Pages', 'viewer', ['GET topology', 'GET sites/{site}/topology']],
        'view.flows' => ['Flows', 'Pages', 'viewer', ['GET flows/*', 'GET devices/{device}/flows/*']],
        'view.reports' => ['Reports', 'Pages', 'viewer', ['GET reports/*']],
        'view.trace' => ['Trace', 'Pages', 'viewer', ['GET trace']],
        'view.mac' => ['MAC Search', 'Pages', 'viewer', ['GET mac-addresses']],
        'view.unknown' => ['Unknown Devices', 'Pages', 'viewer', ['GET endpoint-watch', 'GET endpoint-watch/*']],
        'view.rma' => ['RMA Tracking', 'Pages', 'viewer', ['GET rmas', 'GET rmas/{rma}']],
        'view.ipam' => ['IPAM', 'Pages', 'viewer', ['GET ipam/*']],
        'view.providers' => ['ISP Providers', 'Pages', 'viewer', ['GET isp-providers', 'GET isp-providers/{isp_provider}/overview']],
        'view.anomalies' => ['Anomalies', 'Pages', 'viewer', ['GET anomalies']],
        'view.vulns' => ['Vulnerabilities', 'Pages', 'viewer', ['GET vulnerabilities', 'GET vulnerabilities/*', 'GET devices/{device}/vulnerabilities']],
        'view.syslog' => ['Syslog and traps', 'Pages', 'viewer', ['GET syslog', 'GET devices/{device}/traps']],
        'view.poe' => ['PoE watch', 'Pages', 'viewer', ['GET poe/issues', 'GET devices/{device}/poe']],

        // First-line work
        'tools' => ['Device tools: traceroute, SNMP test, PoE refresh', 'First-line work', 'helpdesk', ['POST devices/{device}/tools/{tool}', 'POST devices/{device}/poe/refresh']],
        'notes' => ['Write notes and flag a circuit for watch', 'First-line work', 'helpdesk', ['POST circuits/{circuit}/notes', 'POST devices/{device}/notes', 'POST circuits/{circuit}/watch', 'DELETE circuits/{circuit}/watch']],
        'carrier.read' => ['Read carrier mail history and loss tests', 'First-line work', 'helpdesk', ['GET circuits/{circuit}/nora', 'GET circuits/{circuit}/loss-tests']],
        'isp_tasks' => ['ISP Tasks: see, claim, finish, dismiss', 'First-line work', 'helpdesk', ['GET isp-tasks', 'POST isp-tasks/{task}/claim', 'POST isp-tasks/{task}/dismiss', 'POST isp-tasks/{task}/done']],

        // NOC actions
        'alarms.act' => ['Acknowledge and clear alarms', 'NOC actions', 'analyst', [
            'POST alarms/bulk-clear', 'POST alarms/{alarm}/acknowledge', 'POST alarms/{alarm}/clear', 'POST alerts/acknowledge', 'POST alerts/clear',
            'POST circuits/{circuit}/acknowledge', 'POST circuits/{circuit}/clear', 'POST interface-alerts/{alert}/acknowledge', 'POST interface-alerts/{alert}/clear',
            'POST tunnel-alerts/{alert}/acknowledge', 'POST tunnel-alerts/{alert}/clear', 'POST interfaces/{interface}/ack-health', 'POST interfaces/{interface}/note',
        ]],
        'tickets' => ['Tickets and dispatch on a circuit', 'NOC actions', 'analyst', ['POST circuits/{circuit}/ticket', 'POST circuits/{circuit}/isp-ticket', 'POST circuits/{circuit}/dispatch', 'POST circuits/{circuit}/isp-dispatch']],
        'carrier.send' => ['Send mail to the carrier (NORA)', 'NOC actions', 'analyst', ['POST circuits/{circuit}/nora/send', 'POST circuits/{circuit}/nora/{noraRequest}/ticket', 'POST isp-tasks/{task}/send', 'POST isp-tasks/{task}/reply']],
        'tests' => ['Run loss tests, path traces, LLDP refresh, topology refresh, verify a device', 'NOC actions', 'analyst', ['POST circuits/{circuit}/loss-tests', 'POST circuits/{circuit}/trace', 'POST devices/{device}/lldp/refresh', 'POST devices/{device}/verify', 'POST sites/{site}/topology/refresh']],
        'maintenance' => ['Put a device in maintenance', 'NOC actions', 'analyst', ['POST devices/{device}/maintenance', 'DELETE devices/{device}/maintenance']],
        'rma.edit' => ['Open and update RMAs', 'NOC actions', 'analyst', ['POST rmas', 'PUT rmas/{rma}']],
        'vulns.ack' => ['Acknowledge vulnerabilities', 'NOC actions', 'analyst', ['POST vulnerabilities/bulk-acknowledge', 'POST vulnerabilities/{vulnerability}/acknowledge', 'POST vulnerabilities/{vulnerability}/unacknowledge']],
        'topology.arrange' => ['Arrange the topology map', 'NOC actions', 'analyst', ['POST sites/{site}/topology/positions', 'DELETE sites/{site}/topology/positions']],

        // Changes to records
        'sites.edit' => ['Add, edit, import and delete sites', 'Changes to records', 'admin', ['POST sites', 'PUT sites/{site}', 'DELETE sites/{site}', 'POST sites/import', 'POST sites/geocode']],
        'circuits.edit' => ['Add, edit, import and delete circuits', 'Changes to records', 'admin', [
            'POST circuits', 'PUT circuits/{circuit}', 'DELETE circuits/{circuit}', 'POST circuits/import', 'POST circuits/dedupe',
            'POST circuits/{circuit}/monitoring', 'POST circuits/{circuit}/renew', 'PUT circuits/{circuit}/alerts/{alert}',
        ]],
        'ipam.edit' => ['Change IPAM prefixes and reservations', 'Changes to records', 'admin', [
            'POST ipam/prefixes', 'PUT ipam/prefixes/{ipPrefix}', 'DELETE ipam/prefixes/{ipPrefix}',
            'POST ipam/reservations', 'PUT ipam/reservations/{ipReservation}', 'DELETE ipam/reservations/{ipReservation}',
            'POST ipam/subnet-reservations', 'PUT ipam/subnet-reservations/{subnetReservation}', 'DELETE ipam/subnet-reservations/{subnetReservation}',
            'POST ipam/subnet-reservations/{subnetReservation}/release',
        ]],
        'unknown.manage' => ['Approve, import and judge Unknown Devices', 'Changes to records', 'admin', ['POST endpoint-watch/baseline', 'POST endpoint-watch/import', 'POST endpoint-watch/verdict']],
        'ports.suppress' => ['Silence alarms on a port', 'Changes to records', 'admin', ['POST interfaces/suppress-down', 'POST interfaces/{interface}/suppress', 'POST interfaces/{interface}/unsuppress']],
        'windows' => ['Maintenance windows', 'Changes to records', 'admin', ['GET maintenance-windows', 'POST maintenance-windows', 'PUT maintenance-windows/{maintenance_window}', 'DELETE maintenance-windows/{maintenance_window}']],
    ];

    /**
     * An option that shows what another option guards is only held together with it.
     * ISP tasks carry the carrier's mail text.
     *
     * @var array<string, string>
     */
    private const NEEDS = ['isp_tasks' => 'carrier.read'];

    /** @var array<string, string>|null "METHOD uri" => feature, exact routes */
    private static ?array $exact = null;

    /** @var list<array{0: string, 1: string}>|null [prefix, feature] */
    private static ?array $prefixes = null;

    /** The option a route belongs to, or null when it follows the role ladder alone. */
    public static function featureFor(string $method, string $uri): ?string
    {
        if (self::$exact === null) {
            self::$exact = [];
            self::$prefixes = [];
            foreach (self::FEATURES as $key => [, , , $routes]) {
                foreach ($routes as $route) {
                    if (str_ends_with($route, '*')) {
                        self::$prefixes[] = [substr($route, 0, -1), $key];
                    } else {
                        self::$exact[$route] = $key;
                    }
                }
            }
        }

        // A HEAD request is answered by the GET route, so it is judged as one.
        $method = strtoupper($method) === 'HEAD' ? 'GET' : strtoupper($method);
        $route = $method.' '.preg_replace('#^api/#', '', $uri);
        if (isset(self::$exact[$route])) {
            return self::$exact[$route];
        }
        foreach (self::$prefixes as [$prefix, $key]) {
            if (str_starts_with($route, $prefix)) {
                return $key;
            }
        }

        return null;
    }

    /** Whether the role has the option out of the box. */
    public static function byDefault(string $role, string $feature): bool
    {
        return Roles::rank($role) >= Roles::rank(self::FEATURES[$feature][2]);
    }

    /** Whether a super admin gave or took this option for the role; null when untouched. */
    public static function override(?string $role, string $feature): ?bool
    {
        return self::overrides()[$role ?? ''][$feature] ?? null;
    }

    public static function allows(?User $user, string $feature): bool
    {
        if ($user === null || ! isset(self::FEATURES[$feature])) {
            return false;
        }
        if ($user->role === 'super_admin') {
            return true;
        }
        if (! in_array($user->role, self::ROLES, true)) {
            return false;
        }

        if (isset(self::NEEDS[$feature]) && ! self::allows($user, self::NEEDS[$feature])) {
            return false;
        }

        return self::override($user->role, $feature) ?? self::byDefault($user->role, $feature);
    }

    /** Every option for one account, for the interface. @return array<string, bool> */
    public static function map(?User $user): array
    {
        $out = [];
        foreach (array_keys(self::FEATURES) as $key) {
            $out[$key] = self::allows($user, $key);
        }

        return $out;
    }

    /** @return array<string, array<string, bool>> role => feature => allowed */
    public static function overrides(): array
    {
        // Kept for a minute at most, so a copy read while a save was under way
        // cannot outlive it for long.
        return Cache::remember(self::cacheKey(), 60, fn () => self::read());
    }

    /** @return array<string, array<string, bool>> */
    private static function read(): array
    {
        $out = [];
        foreach (RoleAccess::all(['role', 'feature', 'allowed']) as $row) {
            if (in_array($row->role, self::ROLES, true) && isset(self::FEATURES[$row->feature])) {
                $out[$row->role][$row->feature] = (bool) $row->allowed;
            }
        }

        return $out;
    }

    /**
     * Store the wanted state of every option for every role. A value equal to the
     * default is not kept, so the table holds differences only.
     *
     * @param  array<string, array<string, bool>>  $wanted  role => feature => allowed
     */
    public static function save(array $wanted): void
    {
        DB::transaction(function () use ($wanted) {
            foreach (self::ROLES as $role) {
                foreach (array_keys(self::FEATURES) as $feature) {
                    if (! isset($wanted[$role][$feature])) {
                        continue;
                    }
                    $allowed = (bool) $wanted[$role][$feature];
                    if ($allowed === self::byDefault($role, $feature)) {
                        RoleAccess::where('role', $role)->where('feature', $feature)->delete();
                    } else {
                        RoleAccess::updateOrCreate(['role' => $role, 'feature' => $feature], ['allowed' => $allowed]);
                    }
                }
            }
        });
        // A new key per save: a request that read the table before this commit can
        // only store its older copy under the key nobody reads any more.
        Cache::forever(self::CACHE_KEY.'.version', (int) Cache::get(self::CACHE_KEY.'.version', 0) + 1);
        Cache::put(self::cacheKey(), self::read(), 60);
    }

    private static function cacheKey(): string
    {
        return self::CACHE_KEY.'.'.(int) Cache::get(self::CACHE_KEY.'.version', 0);
    }

    /**
     * The first option in the wanted state that is on while the option it depends
     * on is off, as [option, needed option]; null when the state is consistent.
     *
     * @param  array<string, array<string, bool>>  $wanted
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function unmetNeed(array $wanted): ?array
    {
        foreach (self::ROLES as $role) {
            $on = fn (string $f) => $wanted[$role][$f] ?? self::override($role, $f) ?? self::byDefault($role, $f);
            foreach (self::NEEDS as $feature => $needed) {
                if ($on($feature) && ! $on($needed)) {
                    return [$role, $feature, $needed];
                }
            }
        }

        return null;
    }

    public static function forget(): void
    {
        Cache::forget(self::cacheKey());
    }
}
