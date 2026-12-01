#!/bin/bash
# Compare full WordPress category pages using a clean WordPress copy with Twenty Twenty-Five.
# Requirements: MariaDB server/client, Redis, PHP with phpredis and mysqli, WP-CLI and Python 3.
# Example: PHP_BIN=php8.4 bash tests/benchmark-object-bulk-archive.sh /path/to/wordpress
# Both arms share a disposable site's data. Only the object-cache drop-in changes.
set -eu
src=${1:?Pass a WordPress directory with the Twenty Twenty-Five theme}
test -f "$src/wp-includes/version.php"
test -f "$src/wp-content/themes/twentytwentyfive/style.css"
repo=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
php_bin=${PHP_BIN:-php}
wp_cli=$(command -v wp)
"$php_bin" -r 'exit(extension_loaded("redis") && extension_loaded("mysqli") ? 0 : 1);'
control=${ARC_BENCH_CONTROL:-v0.13.1}
git -C "$repo" cat-file -e "$control:assets/dropins/object-cache.php"
lab=$(mktemp -d)
export BULK_LAB="$lab"
w="$lab/wp"
mdb=
redis=
http=
cleanup() {
    for pid in "$http" "$redis" "$mdb"; do
        if test -n "$pid"; then kill "$pid" 2>/dev/null || true; fi
    done
    wait || true
    rm -rf -- "$lab"
}
trap cleanup EXIT
mkdir -p "$w/wp-content/themes" "$w/wp-content/plugins" "$w/wp-content/mu-plugins" "$lab/db"
cp -r "$src/wp-admin" "$src/wp-includes" "$w/"
for file in "$src/"*.php; do
    if test "$(basename "$file")" != wp-config.php; then cp "$file" "$w/"; fi
done
cp -r "$src/wp-content/themes/twentytwentyfive" "$w/wp-content/themes/"
cat >"$w/wp-config.php" <<'PHP'
<?php
define('DB_NAME','bench');
define('DB_USER','root');
define('DB_PASSWORD','');
define('DB_HOST','localhost:'.getenv('BULK_LAB').'/db.sock');
define('WP_ENVIRONMENT_TYPE','local');
define('DISABLE_WP_CRON',true);
define('AUTOMATIC_UPDATER_DISABLED',true);
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('ACEREDIS_SOCKET',getenv('BULK_LAB').'/redis.sock');
define('ACEREDIS_HOST','127.0.0.1');
define('ACEREDIS_PORT',1);
$table_prefix='wp_';
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__.'/'); }
require_once ABSPATH.'wp-settings.php';
PHP
mariadb-install-db --no-defaults --datadir="$lab/db" --auth-root-authentication-method=normal >"$lab/install.log" 2>&1
mariadbd --no-defaults --datadir="$lab/db" --skip-networking --socket="$lab/db.sock" --pid-file="$lab/db.pid" --log-error="$lab/db.log" &
mdb=$!
for i in $(seq 1 100); do test -S "$lab/db.sock" && break; sleep .1; done
mariadb --no-defaults --socket="$lab/db.sock" -u root -e 'CREATE DATABASE bench'
redis-server --port 0 --unixsocket "$lab/redis.sock" --unixsocketperm 700 --save '' --appendonly no --dir "$lab" >"$lab/redis.log" 2>&1 &
redis=$!
port=$(python3 -c "import socket;s=socket.socket();s.bind(('127.0.0.1',0));print(s.getsockname()[1])")
"$php_bin" "$wp_cli" --path="$w" core install --url="http://127.0.0.1:$port" --title=Archive --admin_user=lab --admin_email=ops@example.invalid --skip-email >"$lab/wp-install.log"
"$php_bin" "$wp_cli" --path="$w" eval 'for($i=1;$i<=50;$i++){$id=wp_insert_post(["post_title"=>"Event $i","post_content"=>"Fixture","post_status"=>"publish"]);update_post_meta($id,"venue","venue-$i");} update_option("posts_per_page",50);'
git -C "$repo" show "$control:assets/dropins/object-cache.php" >"$lab/control.php"
cp "$repo/assets/dropins/object-cache.php" "$lab/candidate.php"
cat >"$w/wp-content/object-cache.php" <<'PHP'
<?php
require getenv('BULK_LAB').(($_SERVER['HTTP_X_BENCH_ARM']??'')==='candidate'?'/candidate.php':'/control.php');
PHP
cat >"$w/wp-content/mu-plugins/bench.php" <<'PHP'
<?php
add_filter('template_include',static function($template) {
    return is_category() ? getenv('BULK_LAB').'/archive.php' : $template;
});
PHP
cat >"$lab/archive.php" <<'PHP'
<?php
$rows = [];
while (have_posts()) {
    the_post();
    $rows[] = [get_the_ID(),get_the_title(),get_post_meta(get_the_ID(), 'venue', true)];
}
header('Content-Type: application/json');
echo wp_json_encode($rows);
PHP
"$php_bin" -S "127.0.0.1:$port" -t "$w" >"$lab/http.log" 2>&1 &
http=$!
sleep .3
python3 - "$port" "$lab/redis.sock" "${ARC_BENCH_PAIRS:-35}" <<'PY'
import json
import math
import statistics
import subprocess
import sys
import time
import urllib.request

port, redis_socket, requested_pairs = sys.argv[1:]
pairs = int(requested_pairs)
if pairs < 1:
    raise ValueError('ARC_BENCH_PAIRS must be positive')
url = 'http://127.0.0.1:' + port + '/?cat=1'

def fetch(arm):
    request = urllib.request.Request(url, headers={'X-Bench-Arm': arm})
    started = time.perf_counter()
    with urllib.request.urlopen(request, timeout=5) as response:
        body = response.read()
    elapsed = 1000 * (time.perf_counter() - started)
    rows = json.loads(body)
    assert len(rows) == 50 and all(row[2].startswith('venue-') for row in rows)
    return elapsed, rows

def counts():
    stats = subprocess.check_output(['redis-cli', '-s', redis_socket, 'info', 'commandstats'], text=True)
    calls = {}
    for line in stats.splitlines():
        if line.startswith('cmdstat_'):
            name, fields = line.split(':', 1)
            calls[name] = int(dict(field.split('=') for field in fields.split(','))['calls'])
    return [calls.get('cmdstat_get', 0), calls.get('cmdstat_mget', 0)]

for _ in range(4):
    expected = fetch('control')[1]
    assert fetch('candidate')[1] == expected

times = {'control': [], 'candidate': []}
commands = {arm: [] for arm in times}
for trial in range(pairs):
    order = ['candidate', 'control'] if trial % 2 else ['control', 'candidate']
    for arm in order:
        before = counts()
        elapsed, rows = fetch(arm)
        after = counts()
        assert rows == expected
        times[arm].append(elapsed)
        commands[arm].append([end - start for start, end in zip(before, after)])
for arm, samples in times.items():
    p95 = sorted(samples)[math.ceil(0.95 * len(samples)) - 1]
    print(f'{arm}, {pairs} full HTTP category pages (50 posts): median {statistics.median(samples):.3f} ms,'
          f' p95 {p95:.3f} ms, median GET/MGET {list(map(statistics.median, zip(*commands[arm])))}')
PY
