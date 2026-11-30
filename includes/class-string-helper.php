<?php
namespace AceMedia\RedisCache;
if (!defined('ABSPATH')) exit;
class StringHelper {
    public static function starts_with($haystack, $needle) {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }

    /** Quality of a supported HTTP content coding. Keep in sync with the standalone drop-in. */
    public static function encoding_quality($header, $coding) {
        $wildcard = 0.0;
        $explicit = null;
        foreach (explode(',', strtolower((string) $header)) as $item) {
            $parts = explode(';', trim($item), 2);
            $token = trim($parts[0]);
            if ($token !== $coding && $token !== '*') {
                continue;
            }
            $quality = 1.0;
            if (isset($parts[1])) {
                $quality = preg_match('/^q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/D', trim($parts[1]), $match) ? (float) $match[1] : 0.0;
            }
            if ($token === $coding) {
                // A refusal takes precedence if a proxy repeats the token.
                $explicit = $explicit === null ? $quality : min($explicit, $quality);
            } else {
                $wildcard = $quality;
            }
        }
        return $explicit ?? $wildcard;
    }
}
