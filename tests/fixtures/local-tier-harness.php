<?php
/**
 * Runs LocalTier against a fake APCu, in its own PHP process so the apcu_* stubs never meet
 * a real APCu or other tests. Usage: php -n local-tier-harness.php <scenario>. Prints JSON.
 *
 * The fake keeps entries in one array that stands for the shared memory every worker sees;
 * a second LocalTier object stands for a second worker. Time is faked through $GLOBALS['now'].
 *
 * @package AceMedia\RedisCache
 */

if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
$GLOBALS['apcu'] = [];
$GLOBALS['apcu_on'] = true;
$GLOBALS['now'] = 1000.0;

if (($argv[1] ?? '') !== 'no-apcu') {
    function apcu_enabled() { return $GLOBALS['apcu_on']; }
    function apcu_fetch($k, &$ok = null) {
        $e = $GLOBALS['apcu'][$k] ?? null;
        if ($e === null || ($e[1] > 0 && $GLOBALS['now'] >= $e[1])) { $ok = false; return false; }
        $ok = true;
        return $e[0];
    }
    function apcu_store($k, $v, $ttl = 0) { $GLOBALS['apcu'][$k] = [$v, $ttl ? $GLOBALS['now'] + $ttl : 0]; return true; }
    function apcu_add($k, $v, $ttl = 0) { apcu_fetch($k, $ok); if ($ok) { return false; } return apcu_store($k, $v, $ttl); }
    function apcu_delete($k) { $had = isset($GLOBALS['apcu'][$k]); unset($GLOBALS['apcu'][$k]); return $had; }
    function apcu_inc($k, $step = 1) {
        $v = apcu_fetch($k, $ok);
        if (!$ok) { return false; }
        $GLOBALS['apcu'][$k][0] = (int) $v + $step;
        return $GLOBALS['apcu'][$k][0];
    }
}

// The class calls microtime() unqualified inside its namespace; this function is found first.
eval('namespace AceMedia\\RedisCache; function microtime($as_float = false) { return $GLOBALS[\'now\']; }');
require dirname(__DIR__, 2) . '/includes/class-local-tier.php';
use AceMedia\RedisCache\LocalTier;

$cfg = ['enabled' => true, 'ttl' => 5];
$ns = 'ace:abc:';
$rk = function ($gen) use ($ns) { return $ns . 'v' . $gen . ':1:options:alloptions'; };
$out = [];

switch ($argv[1] ?? '') {
    case 'no-apcu':
        $t = new LocalTier($ns, $cfg);
        $out = ['active' => $t->is_active(), 'store' => $t->store('options', 'alloptions', $rk(1), 1, 'x'), 'fetch' => $t->fetch('options', 'alloptions', $rk(1), 1)];
        $t->forget('options', 'alloptions', $rk(1));
        $t->clear();
        $out['ok'] = true;
        break;
    case 'apc-disabled':
        $GLOBALS['apcu_on'] = false;
        $t = new LocalTier($ns, $cfg);
        $out = ['active' => $t->is_active(), 'store' => $t->store('options', 'alloptions', $rk(1), 1, 'x'), 'size' => count($GLOBALS['apcu'])];
        break;
    case 'gates':
        foreach (['off' => ['enabled' => false], 'cli' => ['cli' => true], 'cron' => ['cron' => true], 'runtime_only' => ['runtime_only' => true], 'on' => []] as $name => $extra) {
            $out[$name] = (new LocalTier($ns, $extra + $cfg))->is_active();
        }
        break;
    case 'allow-list':
        $t = new LocalTier($ns, $cfg + ['groups' => ['site-options']]);
        $out = [
            'alloptions' => $t->wants('options', 'alloptions'),
            'notoptions' => $t->wants('options', 'notoptions'),
            'other_option' => $t->wants('options', 'blogname'),
            'group' => $t->wants('site-options', '1:notoptions'),
            'posts' => $t->wants('posts', '1'),
            'store_other' => $t->store('posts', '1', $ns . 'v1:1:posts:1', 1, 'x'),
            'notoptions_forced' => (new LocalTier($ns, $cfg + ['keys' => ['options:notoptions']]))->wants('options', 'notoptions'),
        ];
        break;
    case 'round-trip':
        $a = new LocalTier($ns, $cfg);
        $b = new LocalTier($ns, $cfg); // second worker
        $out['miss'] = $a->fetch('options', 'alloptions', $rk(1), 1);
        $out['stored'] = $a->store('options', 'alloptions', $rk(1), 1, 'PAYLOAD');
        $out['other_worker'] = $b->fetch('options', 'alloptions', $rk(1), 1);
        $out['non_string'] = $a->store('options', 'alloptions', $rk(1), 1, ['x']);
        $out['unknown_gen'] = $a->fetch('options', 'alloptions', $rk(1), false);
        $out['stats'] = $b->stats();
        break;
    case 'expiry':
        $a = new LocalTier($ns, $cfg);
        $a->store('options', 'alloptions', $rk(1), 1, 'OLD');
        $GLOBALS['now'] += 4.9;
        $out['before'] = $a->fetch('options', 'alloptions', $rk(1), 1);
        $GLOBALS['now'] += 0.2;
        $out['after'] = $a->fetch('options', 'alloptions', $rk(1), 1);
        break;
    case 'generation':
        $a = new LocalTier($ns, $cfg);
        $a->store('options', 'alloptions', $rk(1), 1, 'G1');
        // Same APCu key, other generation (a caller that keyed without the generation).
        $out['other_gen'] = $a->fetch('options', 'alloptions', $rk(1), 2);
        $out['deleted'] = !isset($GLOBALS['apcu']['aceredis_lt:' . substr(md5($ns), 0, 12) . ':' . $rk(1)]);
        $a->store('options', 'alloptions', $rk(1), 1, 'G1');
        $out['new_key'] = $a->fetch('options', 'alloptions', $rk(2), 2);
        break;
    case 'forget':
        $a = new LocalTier($ns, $cfg);
        $b = new LocalTier($ns, $cfg);
        $a->store('options', 'alloptions', $rk(1), 1, 'V');
        $b->forget('options', 'alloptions', $rk(1));
        $out['after_forget'] = $a->fetch('options', 'alloptions', $rk(1), 1);
        // A request where reads are off (admin, runtime-only) still forgets.
        $a->store('options', 'alloptions', $rk(1), 1, 'V');
        (new LocalTier($ns, $cfg + ['runtime_only' => true]))->forget('options', 'alloptions', $rk(1));
        $out['after_inactive_forget'] = $a->fetch('options', 'alloptions', $rk(1), 1);
        break;
    case 'clear':
        $a = new LocalTier($ns, $cfg);
        $a->store('options', 'alloptions', $rk(1), 1, 'V');
        $b = new LocalTier($ns, $cfg);
        $b->clear();
        $out['same_request_old_epoch'] = $a->fetch('options', 'alloptions', $rk(1), 1);
        $c = new LocalTier($ns, $cfg); // next request on any worker
        $out['next_request'] = $c->fetch('options', 'alloptions', $rk(1), 1);
        $out['store_after'] = $c->store('options', 'alloptions', $rk(1), 1, 'W');
        $out['fetch_after'] = (new LocalTier($ns, $cfg))->fetch('options', 'alloptions', $rk(1), 1);
        $other = new LocalTier('ace:other:', $cfg);
        $other->store('options', 'alloptions', 'ace:other:v1:1:options:alloptions', 1, 'O');
        $b->clear();
        $out['other_site_kept'] = (new LocalTier('ace:other:', $cfg))->fetch('options', 'alloptions', 'ace:other:v1:1:options:alloptions', 1);
        break;
    case 'caps':
        $t = new LocalTier($ns, $cfg + ['max_value' => 2048, 'max_total' => 5000]);
        $out['too_large'] = $t->store('options', 'alloptions', $rk(1), 1, str_repeat('a', 3000));
        $out['first'] = $t->store('options', 'alloptions', $rk(1), 1, str_repeat('a', 2000));
        $out['second'] = $t->store('options', 'alloptions', $rk(2), 2, str_repeat('a', 2000));
        $out['third_over_budget'] = $t->store('options', 'alloptions', $rk(3), 3, str_repeat('a', 2000));
        $GLOBALS['now'] += 6; // budget window over
        $out['after_window'] = $t->store('options', 'alloptions', $rk(3), 3, str_repeat('a', 2000));
        $s = $t->stats();
        $out['skipped_large'] = $s['skipped_large'];
        $out['skipped_full'] = $s['skipped_full'];
        break;
    case 'settings':
        $out['default'] = LocalTier::settings_from([]);
        $out['on'] = LocalTier::settings_from(['local_tier_enabled' => '1', 'local_tier_ttl' => '120']);
        $out['zero'] = LocalTier::settings_from(['local_tier_ttl' => 0]);
        $out['junk'] = LocalTier::settings_from(['local_tier_ttl' => 'soon']);
        define('ACEREDIS_LOCAL_TIER', false);
        define('ACEREDIS_LOCAL_TIER_TTL', 2);
        $out['constants'] = LocalTier::settings_from(['local_tier_enabled' => 1, 'local_tier_ttl' => 9]);
        break;
    default:
        $out = ['error' => 'unknown scenario'];
}

echo json_encode($out);
