<?php
/** Aggregate next-post predictions for native WordPress speculation rules. */
namespace AceMedia\RedisCache;

if (!defined('ABSPATH')) { exit; }

final class NavigationPredictions {
    const OPTION = 'aceredis_navigation_model';

    /** Accept only aggregate post IDs and counts. Never ingest visitor identifiers or URLs. */
    public static function read_counts($path) {
        $path = realpath($path);
        if (!$path || !is_file($path) || !is_readable($path) || filesize($path) > 524288) {
            throw new \RuntimeException('Provide a readable local CSV of at most 512 KiB.');
        }
        $file = new \SplFileObject($path, 'r');
        if (['from_post_id', 'to_post_id', 'count'] !== $file->fgetcsv(',', '"', '')) {
            throw new \RuntimeException('Expected the header from_post_id,to_post_id,count.');
        }
        $counts = [];
        $rows = 0;
        while (!$file->eof()) {
            $row = $file->fgetcsv(',', '"', '');
            if ([null] === $row) { continue; }
            if (++$rows > 4096 || !is_array($row) || count($row) !== 3) {
                throw new \RuntimeException('Expected at most 4096 three-column rows.');
            }
            foreach ($row as $field) {
                if (!is_string($field) || !preg_match('/^[1-9][0-9]{0,8}$/D', $field)) {
                    throw new \RuntimeException('Each field must be a positive integer of at most nine digits.');
                }
            }
            list($from, $to, $count) = array_map('intval', $row);
            if ($from === $to || isset($counts[$from][$to])) {
                throw new \RuntimeException('Supply unique pairs of different post IDs.');
            }
            $counts[$from][$to] = $count;
        }
        if (!$counts) { throw new \RuntimeException('The file has no transitions.'); }
        return $counts;
    }

    public static function train(array $counts) {
        $model = [];
        foreach ($counts as $from => $destinations) {
            $support = max($destinations);
            if ($support >= 12 && $support >= 0.7 * array_sum($destinations)) {
                $model[$from] = array_search($support, $destinations, true);
            }
        }
        return $model;
    }

    public static function evaluate(array $model, array $counts) {
        $total = $attempts = $correct = 0;
        foreach ($counts as $from => $destinations) {
            $visits = array_sum($destinations);
            $total += $visits;
            if (isset($model[$from])) {
                $attempts += $visits;
                $correct += $destinations[$model[$from]] ?? 0;
            }
        }
        return [$correct, $attempts, $total];
    }

    /**
     * Train, evaluate or remove the aggregate next-post model for this site.
     *
     * ## OPTIONS
     *
     * <action>
     * : train, evaluate or clear.
     *
     * [<csv>]
     * : Local aggregate transition counts, with header from_post_id,to_post_id,count.
     */
    public static function cli($args) {
        $action = $args[0] ?? '';
        if ('clear' === $action && count($args) === 1) {
            delete_option(self::OPTION);
        } elseif (in_array($action, ['train', 'evaluate'], true) && count($args) === 2) {
            try {
                $counts = self::read_counts($args[1]);
            } catch (\RuntimeException $error) {
                \WP_CLI::error($error->getMessage());
                return;
            }
            if ('evaluate' === $action) {
                list($correct, $attempts, $total) = self::evaluate((array) get_option(self::OPTION, []), $counts);
                \WP_CLI::log(sprintf('Correct %d/%d attempted. Coverage %d/%d transitions.', $correct, $attempts, $attempts, $total));
                return;
            }
            $model = self::train($counts);
            update_option(self::OPTION, $model, false);
            if (get_option(self::OPTION) !== $model) { \WP_CLI::error('Could not save the model.'); }
            \WP_CLI::log(sprintf('Stored predictions for %d posts.', count($model)));
        } else {
            \WP_CLI::error('Use train <csv>, evaluate <csv> or clear.');
            return;
        }
        \WP_CLI::success('Refresh cached post HTML to apply this change.');
    }

    public static function add_rule($rules) {
        if (!is_singular('post') || is_user_logged_in() || is_preview() || is_customize_preview()
            || !empty($_SERVER['QUERY_STRING']) || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION'])
            || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || isset($_SERVER['PHP_AUTH_USER'])
            || !$rules->has_rule('prefetch', 'main')) { return; }
        $prefetch = $rules->jsonSerialize()['prefetch'];
        if (count($prefetch) !== 1 || empty($prefetch[0]['where'])
            || !in_array($prefetch[0]['eagerness'] ?? '', ['conservative', 'moderate'], true)) { return; }
        $source = get_queried_object();
        if (!$source instanceof \WP_Post || 'publish' !== $source->post_status || '' !== $source->post_password) { return; }
        $model = get_option(self::OPTION, []);
        $id = $model[$source->ID] ?? 0;
        if (!$id || !is_int($id)) { return; }
        $target = get_post($id);
        if (!$target || 'post' !== $target->post_type || 'publish' !== $target->post_status || '' !== $target->post_password) { return; }
        $url = get_permalink($target);
        $origin = wp_parse_url(home_url('/'));
        $parts = $url ? wp_parse_url($url) : false;
        if (!$parts || empty($parts['path']) || !preg_match('#^/[a-zA-Z0-9/._~%-]+$#D', $parts['path'])
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) { return; }
        foreach (['scheme', 'host', 'port'] as $part) {
            if (($origin[$part] ?? null) !== ($parts[$part] ?? null)) { return; }
        }
        $rules->add_rule('prefetch', 'aceredis-next-post', [
            'source' => 'document',
            'where' => ['and' => [$prefetch[0]['where'], ['href_matches' => $url]]],
            'eagerness' => 'eager',
        ]);
    }
}
