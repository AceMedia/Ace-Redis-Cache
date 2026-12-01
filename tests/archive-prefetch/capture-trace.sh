#!/bin/bash
set -euo pipefail
umask 077
core=${1:?Supply a WordPress core directory containing Twenty Twenty-Five}
arc_root=$(cd "$(dirname "$0")/../.." && pwd)
test -f "$core/wp-includes/version.php"
test -d "$core/wp-content/themes/twentytwentyfive"
command -v wp >/dev/null
php_bin=${ARC_TEST_PHP:-php8.4}
lab=$(mktemp -d /tmp/arc-public-archive.XXXXXXXX)
dbpid=
rpid=
cleanup() {
    for pid in "$dbpid" "$rpid"; do
        if [[ -n "$pid" ]]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" || true
        fi
    done
    # Only paths in our freshly-created, private lab are removed.
    rm -rf -- "$lab"
}
trap cleanup EXIT
site="$lab/site"
mkdir "$site"
cp -r "$core/wp-admin" "$core/wp-includes" "$site/"
cp "$core/index.php" "$site/"
for f in "$core"/wp-*.php; do
    if [[ "$(basename "$f")" != wp-config.php ]]; then
        cp "$f" "$site/"
    fi
done
mkdir -p "$site/wp-content/themes"
cp -r "$core/wp-content/themes/twentytwentyfive" "$site/wp-content/themes/"
mariadb-install-db --no-defaults --datadir="$lab/db" --auth-root-authentication-method=normal > "$lab/install.log" 2>&1
mariadbd --no-defaults --datadir="$lab/db" --socket="$lab/sql.sock" --pid-file="$lab/mysql.pid" --skip-networking --log-error="$lab/db.log" &
dbpid=$!
redis-server --port 0 --unixsocket "$lab/redis.sock" --save '' --appendonly no --dir "$lab" > "$lab/redis.log" &
rpid=$!
for i in $(seq 1 240); do
    if mariadb --socket="$lab/sql.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && [[ -S "$lab/redis.sock" ]]; then
        break
    fi
    sleep .05
done
mariadb --socket="$lab/sql.sock" -uroot -e 'create database archive_lab'
cat > "$site/wp-config.php" <<PHP
<?php
define('DB_NAME', 'archive_lab');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:$lab/sql.sock');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('ACEREDIS_SOCKET', '$lab/redis.sock');
define('ACEREDIS_PORT', 0);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_DEFAULT_THEME', 'twentytwentyfive');
define('WP_DEBUG', false);
\$table_prefix='arc_';
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
require_once ABSPATH . 'wp-settings.php';
PHP
wp=("$php_bin" "$(command -v wp)" --path="$site")
"${wp[@]}" core install --url='http://arc.invalid' --title='Public archive' --admin_user=lab --admin_email=lab@example.test --admin_password="$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')" --skip-email >/dev/null
"${wp[@]}" eval 'for($i=1;$i<=12;++$i) { $p=wp_insert_post(["post_title"=>"Public fixture ".$i,"post_status"=>"publish"]); wp_set_post_terms($p,["Public tag ".($i%5)],"post_tag"); }'
cp "$arc_root/assets/dropins/object-cache.php" "$site/wp-content/object-cache.php"
python3 - "$site/wp-content/object-cache.php" <<'PY'
import sys,pathlib
f=pathlib.Path(sys.argv[1])
s=f.read_text()
# Record numeric term lookups at the public API, excluding repeat reads during analysis.
i=s.index('function wp_cache_get(')
j=s.index('{',i)+1
s=s[:j]+"""
    if ($group === 'terms' && ctype_digit((string)$key)) { $GLOBALS['arc_trace'][] = [(int)$key]; }
"""+s[j:]
i=s.index('function wp_cache_get_multiple(')
j=s.index('{',i)+1
s=s[:j]+"""
    if ($group === 'terms') { $GLOBALS['arc_trace'][] = array_values(array_map('intval', array_filter($keys, static function($id){return ctype_digit((string)$id);}))); }
"""+s[j:]
f.write_text(s)
PY
cat > "$lab/render.php" <<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'arc.invalid';
$_SERVER['REQUEST_URI'] = '/?cat=1';
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_PORT'] = 80;
$_GET = $_REQUEST = ['cat' => '1'];
$GLOBALS['arc_trace'] = [];
register_shutdown_function(static function () {
    $consumed = [];
    $waves = [];
    foreach ($GLOBALS['arc_trace'] as $wave) {
        $ids = array_values(array_diff(array_unique($wave), array_keys($consumed)));
        if ($ids) {
            $waves[] = $ids;
            foreach ($ids as $id) {
                $consumed[$id] = true;
            }
        }
    }
    $details = [
        'wp' => $GLOBALS['wp_version'],
        'theme' => get_stylesheet(),
        'archive' => is_archive(),
        'posts' => count($GLOBALS['wp_query']->posts),
        'waves' => $waves,
        'observed_calls' => count($GLOBALS['arc_trace']),
    ];
    file_put_contents(__DIR__ . '/trace.json', json_encode($details, JSON_THROW_ON_ERROR));
});
chdir(__DIR__ . '/site');
require 'index.php';
PHP
for i in 1 2 3; do "$php_bin" "$lab/render.php" > "$lab/response.html"; done
python3 - "$lab/trace.json" <<'PYTRACE'
import json, sys
with open(sys.argv[1]) as f:
    trace = json.load(f)
assert trace["archive"] and trace["posts"] == 10 and trace["waves"], trace
print(json.dumps(trace, indent=2))
PYTRACE
wc -c "$lab/response.html"
key_count=$(redis-cli -s "$lab/redis.sock" dbsize)
[[ "$key_count" -gt 0 ]]
echo "Private Redis keys: $key_count"
