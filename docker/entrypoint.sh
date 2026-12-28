#!/bin/sh
set -e

# Honor an explicit command (e.g. `docker run <image> php artisan ...`) so the
# image can run one-off tasks instead of always booting the full application.
if [ "$#" -gt 0 ]; then
  exec "$@"
fi

# Role of THIS container:
#   all     — web + pollers in one container (default; the classic single-container deploy)
#   web     — nginx + php-fpm only (serves the app + runs migrations)
#   pollers — the monitoring loops + snmptrapd + syslog + queue worker only
# Splitting web and pollers into two containers keeps a heavy SNMP/SSH sweep from
# ever competing with web requests for CPU. Both roles run the SAME image; the
# poller heartbeats live on a volume the web container also mounts so
# /api/health/pollers still sees them.
APP_ROLE="${APP_ROLE:-all}"

# Fail fast with a clear message on a missing/garbage APP_KEY, instead of every
# request returning a blank HTTP 500 from the encrypter.
case "$APP_KEY" in
  "" )
    echo "FATAL: APP_KEY is not set. Generate one with:  echo \"base64:\$(openssl rand -base64 32)\"  and set it as APP_KEY." >&2
    exit 1 ;;
  *" "* )
    echo "FATAL: APP_KEY is invalid (it contains spaces — likely pasted instruction text). Set it to the output of:  echo \"base64:\$(openssl rand -base64 32)\"" >&2
    exit 1 ;;
esac

# Group-writable by default: this script, migrate and the pollers run as root,
# php-fpm workers as www-data, and both write the same storage/ tree (laravel.log,
# file cache). Paired with the setgid dirs below, root-created files land in group
# www-data with g+w instead of locking the web tier out.
umask 0002

php artisan package:discover --ansi
php artisan config:cache

# Migrations + first-boot admin run ONCE, on the primary only. With multiple web
# replicas, only the one with MIGRATE=1 migrates — else replicas race the schema. The
# all-in-one always migrates. pollers/flows/worker never migrate (they wait on the
# primary's healthcheck via compose depends_on).
if [ "$APP_ROLE" = "all" ] || { [ "$APP_ROLE" = "web" ] && [ "${MIGRATE:-0}" = "1" ]; }; then
  php artisan migrate --force
  php artisan app:ensure-admin
fi

# Cache config is baked at boot; clear stale caches so a redis switch takes effect.
php artisan config:clear >/dev/null 2>&1 || true

# Compile the route table and event map once per boot. Without them every request
# registered all ~290 routes from scratch. Config is left uncached on purpose (see
# above). A failure here must not stop the container: the app runs fine uncached.
php artisan route:cache >/dev/null 2>&1 || php artisan route:clear >/dev/null 2>&1 || true
php artisan event:cache >/dev/null 2>&1 || php artisan event:clear >/dev/null 2>&1 || true

# php-fpm workers run as www-data (docker/php-fpm-pool.conf). Hand them the only
# trees the web tier writes, AFTER migrate/config so root-written files from those
# steps (laravel.log, bootstrap/cache/*.php) are included, and BEFORE the pollers
# start. storage/logs is excluded from the image (.dockerignore), so create
# laravel.log here rather than let a root poller create it first. setgid dirs keep
# anything root writes later (pollers) in group www-data.
mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache
touch storage/logs/laravel.log
chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod g+s {} +

# --- Poller supervision (pollers role, or the all-in-one) ---------------------
if [ "$APP_ROLE" != "web" ]; then
  # Each poller is its own process (independent — one crashing never touches the
  # others). supervise() runs one in a background subshell and:
  #   * restarts it if the process EXITS (PHP fatal, OOM-kill, crash);
  #   * for heartbeat pollers ($hb=1), kills+restarts it when its heartbeat file
  #     goes stale past max(3*interval, 180s) — the HANG case try/catch can't cover.
  # Heartbeat files are written by RunsPollLoop; /api/health/pollers reports them.
  POLLER_DIR=/var/www/html/storage/app/pollers
  mkdir -p "$POLLER_DIR"

  supervise() {
    label="$1"; hb="$2"; shift 2
    (
      set +e   # a failing kill/cut must never end the supervisor subshell itself
      while true; do
        php artisan "$@" &
        pid=$!
        started=$(date +%s)
        while kill -0 "$pid" 2>/dev/null; do
          sleep 30
          [ "$hb" = "1" ] || continue
          now=$(date +%s)
          beat="$POLLER_DIR/$label.beat"
          if [ ! -f "$beat" ]; then
            if [ $((now - started)) -gt 300 ]; then
              echo "[supervisor] $label: no heartbeat 300s after start — restarting" >&2
              kill "$pid" 2>/dev/null; sleep 5; kill -9 "$pid" 2>/dev/null
              break
            fi
            continue
          fi
          ts=$(cut -d' ' -f1 "$beat" 2>/dev/null); interval=$(cut -d' ' -f2 "$beat" 2>/dev/null)
          [ -n "$ts" ] || ts=0
          [ -n "$interval" ] || interval=60
          threshold=$((interval * 3)); [ "$threshold" -lt 180 ] && threshold=180
          age=$((now - ts))
          if [ "$age" -gt "$threshold" ]; then
            echo "[supervisor] $label: heartbeat stale ${age}s (>${threshold}s) — killing pid $pid to restart" >&2
            kill "$pid" 2>/dev/null; sleep 5; kill -9 "$pid" 2>/dev/null
            break
          fi
        done
        wait "$pid" 2>/dev/null
        echo "[supervisor] $label exited — restarting in 5s" >&2
        sleep 5
      done
    ) &
  }

  # Flow subsystem (flows role or all-in-one) — a DEDICATED container so a high-volume
  # NetFlow/sFlow burst can never compete with or starve the SNMP alarm pollers (the
  # critical raise/clear path). goflow2 decodes into the shared volume; these ingest it.
  if [ "$APP_ROLE" = "flows" ] || [ "$APP_ROLE" = "all" ]; then
    # goflow2 runs NON-root and shares the flow-spool volume; the volume is root-owned,
    # so make the spool dir writable here (this container is root) instead of running
    # goflow2 as root. goflow2 may restart a couple times until this runs on first boot.
    mkdir -p /flows && chmod 0777 /flows 2>/dev/null || true
    supervise flows-ingest  1  flows:ingest
    supervise flow-rollup   1  flows:rollup
  fi

  # Dedicated queue workers — scale alert/notification/discovery jobs off the pollers.
  # 'worker' role runs several; 'all' already runs one in the SNMP block below.
  if [ "$APP_ROLE" = "worker" ]; then
    n=$(( ${QUEUE_WORKERS:-4} ))
    echo "[entrypoint] role=worker — starting ${n} queue workers"
    i=1
    # Alert notifications ride their own queue and are drained first. The first
    # worker takes nothing else, so a full set of long scans cannot delay an alert.
    while [ "$i" -le "$n" ]; do
      if [ "$i" -eq 1 ] && [ "$n" -gt 1 ]; then
        supervise "queue-$i" 0 queue:work --queue=alerts --sleep=1 --tries=1 --timeout=3600
      else
        supervise "queue-$i" 0 queue:work --queue=alerts,default --sleep=1 --tries=1 --timeout=3600
      fi
      i=$((i + 1))
    done
  fi

  # SNMP/SSH monitoring loops — pollers role (or all-in-one) ONLY. flows + worker skip.
  if [ "$APP_ROLE" = "pollers" ] || [ "$APP_ROLE" = "all" ]; then
  #         label        heartbeat?  artisan command
  supervise circuits     1  circuits:monitor --once
  supervise devices      1  devices:monitor
  supervise interfaces   1  interfaces:monitor
  supervise health       1  health:monitor
  supervise ec-alarms    1  edgeconnect:alarms
  supervise fg-alarms    1  fortigate:alarms
  supervise poe          1  poe:monitor
  supervise lldp         1  lldp:discover
  supervise arp          1  arp:poll
  supervise addresses    1  addresses:poll
  supervise tunnels-ssh  1  edgeconnect:verify
  supervise nexthops     1  nexthops:poll
  supervise circuit-paths 1 circuits:paths
  supervise macs         1  mac:monitor
  supervise endpoints    1  endpoints:watch
  supervise prune        1  metrics:prune --loop
  supervise vuln         1  vuln:refresh
  supervise anomaly      1  anomaly:monitor
  supervise nora-inbox   1  nora:inbox
  supervise contacts     1  contacts:remind --loop
  supervise rma          1  rma:watch --loop
  supervise syslog       0  syslog:listen
  supervise queue        0  queue:work --queue=alerts,default --sleep=3 --tries=1 --timeout=3600

  # SNMP trap daemon: only traps bearing the configured community are accepted
  # (UDP source addresses are still spoofable — keep udp/162 firewalled to the
  # device management network).
  cat > /etc/snmp/snmptrapd.conf <<CONF
authCommunity log,execute ${TRAP_COMMUNITY:-public}
traphandle default /var/www/html/docker/trap-handler.sh
disableAuthorization no
CONF
  snmptrapd -f -Lo -c /etc/snmp/snmptrapd.conf -m '' 162 &
  fi
fi

# --- Foreground process (keeps the container alive) ---------------------------
if [ "$APP_ROLE" = "pollers" ] || [ "$APP_ROLE" = "flows" ] || [ "$APP_ROLE" = "worker" ]; then
  # Supervisors run in the background; hold PID 1 open.
  echo "[entrypoint] role=${APP_ROLE} — background loops running"
  exec tail -f /dev/null
else
  # web / all: concurrent php-fpm worker pool + nginx (replaces single-threaded
  # `php artisan serve`, so concurrent requests no longer serialize).
  echo "[entrypoint] role=${APP_ROLE} — starting php-fpm + nginx"
  # Master stays root (it must, to drop workers to www-data); no
  # --allow-to-run-as-root, so a pool regressed to user=root fails loudly.
  php-fpm --daemonize
  exec nginx -g 'daemon off;'
fi
