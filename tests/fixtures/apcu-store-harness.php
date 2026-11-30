<?php
/**
 * Runs ApcuStore against tests/fixtures/fake-apcu.php in its own PHP process.
 * Usage: php -n apcu-store-harness.php <scenario> <state dir>. Prints JSON: check name => bool.
 * Two store objects on one fake APCu stand for two web workers; one built with relay => true
 * stands for WP-CLI or system cron.
 *
 * @package AceMedia\RedisCache
 */

if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require __DIR__ . '/fake-apcu.php';
require dirname(__DIR__, 2) . '/includes/class-apcu-store.php';
use AceMedia\RedisCache\ApcuStore;

$scenario = $argv[1] ?? '';
$dir = $argv[2] ?? sys_get_temp_dir();
$p = ApcuStore::site_prefix('site-a');
$web = function ($prefix = null, array $cfg = []) use ($p, $dir) { return new ApcuStore($prefix ?: $p, $dir, $cfg + ['relay' => false]); };
$cli = function () use ($p, $dir) { return new ApcuStore($p, $dir, ['relay' => true]); };
$throws = function (callable $fn) { try { $fn(); return false; } catch (\RuntimeException $e) { return $e->getMessage() !== ''; } };
$c = [];

switch ($scenario) {
    case 'strings':
        $a = $web();
        $b = $web();
        $c['connected'] = $a->isConnected() && $a->ping() === true && $a->rawCommand('PING') === 'PONG';
        $c['miss is false'] = $a->get('k') === false;
        $c['set'] = $a->set('k', 'v') === true;
        $c['other worker sees it'] = $b->get('k') === 'v';
        $c['setex and ttl'] = $a->setex('t', 30, 'x') && $a->ttl('t') === 30 && $a->ttl('k') === -1 && $a->ttl('none') === -2;
        $GLOBALS['now'] += 31;
        $c['lifetime expires'] = $b->get('t') === false && $b->ttl('t') === -2;
        $c['nx refuses existing'] = $a->set('k', 'w', ['nx', 'ex' => 10]) === false && $a->get('k') === 'v';
        $c['nx sets absent'] = $a->set('n', '1', ['nx', 'ex' => 10]) === true && $a->ttl('n') === 10;
        $c['xx needs existing'] = $a->set('nope', '1', ['xx']) === false && $a->set('k', 'w', ['xx']) === true;
        $c['raw set nx ex'] = $a->rawCommand('SET', 'r', 'v', 'NX', 'EX', '20') === true && $a->rawCommand('SET', 'r', 'v', 'NX') === false && $a->ttl('r') === 20;
        $c['expire'] = $a->expire('k', 5) === true && $a->ttl('k') === 5 && $a->rawCommand('EXPIRE', 'missing', '5') === 0;
        $c['exists and del'] = $a->exists('k', 'n', 'zz') === 2 && $a->del('k', 'zz') === 1 && $a->unlink(['n']) === 1 && $a->rawCommand('EXISTS', 'n') === 0;
        $c['incr family'] = $a->incr('c') === 1 && $a->incrBy('c', 5) === 6 && $a->decrBy('c', 2) === 4 && $a->rawCommand('INCR', 'c') === 5 && $b->get('c') === '5';
        $a->set('s', 'text');
        $c['incr on text throws'] = $throws(function () use ($a) { $a->incr('s'); });
        $c['strlen'] = $a->strlen('s') === 4 && $a->strlen('none') === 0;
        $c['mget'] = $a->mget(['s', 'none', 'c']) === ['text', false, '5'] && $a->rawCommand('MGET', 's', 'none') === ['text', false];
        $c['scalars become strings'] = $a->set('i', 12) && $a->get('i') === '12';
        $a->setOption(ApcuStore::OPT_SERIALIZER, 1);
        $c['serializer keeps values'] = $a->set('arr', ['x' => 1]) && $a->get('arr') === ['x' => 1] && $a->getOption(ApcuStore::OPT_SERIALIZER) === 1;
        break;

    case 'collections':
        $a = $web();
        $c['sAdd'] = $a->sAdd('set', 'a', 'b') === 2 && $a->sAdd('set', 'b', 'c') === 1 && $a->rawCommand('SADD', 'set', 'd') === 1;
        $m = $a->sMembers('set');
        sort($m);
        $c['sMembers'] = $m === ['a', 'b', 'c', 'd'];
        $c['SCARD'] = $a->rawCommand('SCARD', 'set') === 4;
        $one = $a->rawCommand('SPOP', 'set');
        $two = $a->rawCommand('SPOP', 'set', '2');
        $c['SPOP'] = is_string($one) && count($two) === 2 && $a->rawCommand('SCARD', 'set') === 1;
        $a->rawCommand('SPOP', 'set', '5');
        $c['empty set is gone'] = $a->exists('set') === 0 && $a->rawCommand('SPOP', 'set') === false;
        $c['hIncrBy and hGetAll'] = $a->hIncrBy('h', 'hits', 2) === 2 && $a->hIncrBy('h', 'hits', 3) === 5 && $a->hIncrBy('h', 'miss', 1) === 1 && $a->hGetAll('h') === ['hits' => '5', 'miss' => '1'];
        $c['wrong type throws'] = $throws(function () use ($a) { $a->sAdd('h', 'x'); });
        $c['path register'] = $a->aceredis_path_register('pi', '/a?x=1', 60, 2) === 1 && $a->aceredis_path_register('pi', '/a?x=2', 120, 2) === 1;
        $c['path limit'] = $a->aceredis_path_register('pi', '/a?x=3', 60, 2) === 0 && $a->aceredis_path_register('pi', '/a?x=1', 60, 2) === 1;
        $c['ZRANGE by expiry'] = $a->rawCommand('ZRANGE', 'pi', '0', '255') === ['/a?x=1', '/a?x=2'] && $a->ttl('pi') === 120;
        $GLOBALS['now'] += 61;
        $c['expired members make room'] = $a->aceredis_path_register('pi', '/a?x=3', 60, 2) === 1 && $a->rawCommand('ZRANGE', 'pi', '0', '-1') === ['/a?x=2', '/a?x=3'];
        break;

    case 'pipeline':
        $a = $web();
        $pipe = $a->multi(1);
        $pipe->setex('p1', 10, 'a');
        $pipe->rawCommand('SET', 'p2', 'b');
        $pipe->get('p1');
        $pipe->incr('p3');
        $c['queued'] = $a->get('p1') instanceof ApcuStore;
        $out = $a->exec();
        $c['exec results'] = $out === [true, true, 'a', 1, 'a'];
        $a->pipeline();
        $a->del('p1');
        $a->discard();
        $c['discard'] = $a->get('p1') === 'a';
        break;

    case 'keyspace':
        $a = $web();
        $other = $web(ApcuStore::site_prefix('site-b'));
        foreach (range(1, 25) as $i) { $a->set('ace:x:page:' . $i, 'v'); }
        $a->set('ace:x:meta', 'm');
        $other->set('ace:x:page:1', 'theirs');
        $it = null;
        $seen = [];
        $calls = 0;
        while (($keys = $a->scan($it, 'ace:x:page:*', 10)) !== false) { $seen = array_merge($seen, $keys); $calls++; if ($it === 0) { break; } }
        $c['scan pages, batches'] = count($seen) === 25 && $calls === 3 && $it === 0;
        $c['scan finished gives false'] = $a->scan($it, 'ace:x:page:*', 10) === false;
        $it = null;
        $all = [];
        do { $all = array_merge($all, (array) $a->scan($it, '*', 1000)); } while ($it > 0);
        $c['scan stays in this site'] = count($all) === 26 && !in_array('theirs', array_map([$a, 'get'], $all), true);
        $c['dbSize'] = $a->dbSize() === 26 && $other->dbSize() === 1;
        $a->flushDb();
        $c['flushDb this site only'] = $a->dbSize() === 0 && $other->get('ace:x:page:1') === 'theirs';
        $c['select 0 only'] = $a->select(0) === true && $throws(function () use ($a) { $a->select(1); });
        $info = $a->info();
        $c['info fields'] = strpos($info['redis_version'], 'APCu') === 0 && $info['maxmemory'] > 0 && isset($info['used_memory'], $info['used_memory_human'], $info['keyspace_hits'], $info['keyspace_misses'], $info['uptime_in_seconds'], $info['db0']);
        $c['config get'] = isset($a->config('GET', 'maxmemory')['maxmemory']) && $a->config('GET', 'maxmemory-policy') === ['maxmemory-policy' => 'apcu-expunge'] && $a->config('GET', 'save') === [];
        $a->set('mu', str_repeat('x', 100));
        $c['memory usage'] = $a->rawCommand('MEMORY', 'USAGE', 'mu') > 100 && $a->rawCommand('MEMORY', 'USAGE', 'none') === false;
        break;

    case 'unsupported':
        $a = $web();
        foreach (['EVAL', 'EVALSHA', 'SENTINEL', 'CLIENT', 'KEYS', 'FLUSHALL', 'SUBSCRIBE'] as $verb) {
            $c[$verb . ' throws'] = $throws(function () use ($a, $verb) { $a->rawCommand($verb, 'x', '0'); }) && strpos((string) $a->getLastError(), $verb) !== false;
        }
        $c['client() throws'] = $throws(function () use ($a) { $a->client('list'); });
        $c['config set throws'] = $throws(function () use ($a) { $a->config('SET', 'maxmemory', '1'); });
        $c['clearLastError'] = $a->clearLastError() && $a->getLastError() === null;
        $GLOBALS['apcu_on'] = false;
        $c['ping throws without APCu'] = $throws(function () use ($a) { $a->ping(); }) && $a->isConnected() === false;
        break;

    case 'caps':
        $a = $web(null, ['max_value' => 2048]);
        $c['too large refused'] = $a->set('big', str_repeat('x', 3000)) === false && strpos((string) $a->getLastError(), 'limit') !== false && $a->stats()['refused_large'] === 1;
        $c['under limit kept'] = $a->set('ok', str_repeat('x', 1000)) === true;
        $t = $web(null, ['max_total' => 4096, 'max_value' => 2048]);
        $t->set('a', str_repeat('x', 2000));
        $t->set('b', str_repeat('x', 2000));
        $t2 = $web(null, ['max_total' => 4096, 'max_value' => 2048]);
        $GLOBALS['now'] += 31; // the site's byte count is re-measured
        $t3 = $web(null, ['max_total' => 4096, 'max_value' => 2048]);
        $c['site total refused'] = $t3->set('c', str_repeat('x', 1500)) === false && $t3->stats()['refused_full'] === 1;
        $GLOBALS['apcu'] = [];
        $GLOBALS['apcu_mem'] = 10000;
        $f = $web(null, ['reserve' => 0.5]);
        $f->set('fill', str_repeat('x', 6000));
        $f2 = $web(null, ['reserve' => 0.5]);
        $c['reserve refuses before APCu is full'] = $f2->set('more', 'x') === false && strpos((string) $f2->getLastError(), 'nearly full') !== false;
        break;

    case 'relay':
        @unlink($dir . '/apcu-' . substr(md5($p), 0, 12) . '.json');
        $w1 = $web();
        $w1->set('ace:k:options:alloptions', 'old');
        $w1->set('ace:k:page:1', 'p1');
        $w1->set('ace:k:page:2', 'p2');
        $w1->set('ace:k:keep', 'kept');
        $cli1 = $cli();
        $c['relay reads miss'] = $cli1->is_relay() && $cli1->get('ace:k:keep') === false && $cli1->dbSize() === 0 && !empty($cli1->info()['apcu_relay']);
        $cli1->set('ace:k:options:alloptions', 'new from cli');
        $it = null;
        $found = $cli1->scan($it, 'ace:k:page:*', 100);
        $c['relay scan gives one stand-in key'] = $found === [ApcuStore::PATTERN_KEY . 'ace:k:page:*'] && $it === 0 && $cli1->scan($it, 'x', 1) === false;
        $c['deleting it queues the pattern'] = $cli1->del($found) === 1;
        $c['relay counters fail loudly'] = $throws(function () use ($cli1) { $cli1->incr('ace:k:count'); });
        $c['relay changes wait for the end of the command'] = $web()->get('ace:k:page:1') === 'p1';
        $cli1->flush_relay();
        $c['web untouched until next request'] = $w1->get('ace:k:options:alloptions') === 'old';
        $w2 = $web(); // next web request
        $c['cli write dropped on web'] = $w2->get('ace:k:options:alloptions') === false;
        $c['cli pattern purge applied'] = $w2->get('ace:k:page:1') === false && $w2->get('ace:k:page:2') === false;
        $c['other keys kept'] = $w2->get('ace:k:keep') === 'kept';
        $w2->set('ace:k:page:1', 'again');
        $c['applied once only'] = $web()->get('ace:k:page:1') === 'again';
        $cli()->flushDb();
        $c['cli flush empties web'] = $web()->get('ace:k:keep') === false && $web()->get('ace:k:page:1') === false;
        // Generation keys live in the file, so both kinds of process agree on key names.
        $c['generation seeded once'] = $w2->rawCommand('SET', 'ace:k:gen', '500', 'NX') === true && $cli()->rawCommand('SET', 'ace:k:gen', '999', 'NX') === false;
        $c['cli reads web generation'] = $cli()->rawCommand('GET', 'ace:k:gen') === '500';
        $c['cli incr reaches web'] = $cli()->rawCommand('INCR', 'ace:k:gen') === 501 && $web()->get('ace:k:gen') === '501';
        $c['web incr reaches cli'] = $web()->incr('ace:k:gen') === 502 && $cli()->get('ace:k:gen') === '502';
        $c['site_version shared too'] = $cli()->rawCommand('SET', 'ace:site_version', '7') === true && $web()->get('ace:site_version') === '7';
        $many = $cli();
        for ($i = 0; $i < ApcuStore::STATE_MAX_OPS + 1; $i++) { $many->del('ace:k:x' . $i); }
        $many->flush_relay();
        $w3 = $web();
        $w3->set('ace:k:after', 'x');
        $c['overflow becomes a flush'] = json_decode(file_get_contents($dir . '/apcu-' . substr(md5($p), 0, 12) . '.json'), true)['ops'] === [];
        $c['state file holds no values from the cache'] = strpos(file_get_contents($dir . '/apcu-' . substr(md5($p), 0, 12) . '.json'), 'old') === false;
        break;

    case 'restart':
        @unlink($dir . '/apcu-' . substr(md5($p), 0, 12) . '.json');
        $cli()->del('ace:k:a');
        $GLOBALS['apcu'] = []; // PHP-FPM restart
        $w = $web();
        $w->set('ace:k:a', 'fresh');
        $c['empty APCu takes the file as read'] = $web()->get('ace:k:a') === 'fresh';
        break;

    default:
        $c = ['unknown scenario' => false];
}

echo json_encode($c);
