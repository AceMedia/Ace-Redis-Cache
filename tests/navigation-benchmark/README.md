# Measure the next-post predictor in Chromium

This opt-in benchmark compares ARC's aggregate next-post predictor with WordPress's regular conservative prefetch rule. It uses real WordPress pages, fresh Chromium profiles and the Navigation Timing API. The fixture contains three public posts and synthetic aggregate counts of 75 transitions to the predicted post and 25 to the alternative. It collects no visitor data.

## Prepare a disposable site

Use a clean single-site WordPress installation with pretty permalinks, the Twenty Twenty-Five theme, a working local Redis connection and ARC active. Set its home and site URL to `http://127.0.0.1:19319` and `WP_ENVIRONMENT_TYPE` to `local`. Use the default conservative speculation rules, with page caching and other prefetching plugins disabled. The fixture checks the site URL and environment, writes three posts, changes its permalink structure, enables ARC and replaces its saved navigation model.

Install Node.js and Playwright in your development environment. With the matching Playwright Chromium installed, the runner uses it by default. To use system Chromium, export `CHROMIUM_PATH` with its executable path. If Playwright is installed outside the checkout, set `NODE_PATH` to that installation's `node_modules` directory.

Run these from the plugin checkout, substituting the disposable WordPress directory.

```sh
site=/absolute/path/to/disposable-wordpress
suite="$PWD/tests/navigation-benchmark"
wp --path="$site" eval-file "$suite/fixture.php"
php -S 127.0.0.1:19320 -t "$site" "$suite/router.php"
```

From another terminal in the checkout, run the paired trials.

```sh
node tests/navigation-benchmark/run.cjs 5 > navigation-results.json
```

The runner listens on loopback port 19319 and forwards each request to the WordPress development server on port 19320. Its arm header controls only the in-memory `enable_ml_preloading` preference for that request. The script checks that both arms receive WordPress's conservative rule and that only the treatment arm receives ARC's eager rule for the predicted post. No script is installed in WordPress.

## Read the results

Each pair contains four navigations. For each destination, one fresh browser profile visits the source with the predictor on and one with it off. Each visitor hovers over the predicted link for 1.2 seconds, then focuses and activates the chosen link with Enter. In the miss case the visitor chooses the alternative after the same dwell. Arm and outcome order alternate between successive pairs. All trials use the same local server and theme. Each run measures these specific browser journeys.

The JSON includes the browser version and every observation. TTFB runs from navigation start to the first response byte. Load duration runs through the load event. A `navigational-prefetch` delivery means Chromium used a prefetched response. The proxy records response purpose, status and encoded body bytes for both destination documents, including the unused prediction on a miss. This is document payload cost. HTTP headers, TLS overhead, the source page and static assets are outside that measure. Negative paired timing deltas mean treatment was faster. A positive body-byte delta means it transferred more data.

Use the raw observations to check prefetch reuse, duplicate transfers and wasted bytes. Five pairs show local behaviour and variance. They do not estimate field latency, visitor engagement, model accuracy or privacy-law compliance. Evaluate prediction accuracy separately against held-out aggregate counts with `wp aceredis navigation evaluate`. Stop the local PHP server after the run.


### Recorded local run

With WordPress 7.1.3, ARC 0.13.0 and Chromium 150.0.7871.114, five paired correct predictions each reused the prefetched document. The five controls fetched it during navigation. The median paired difference was 465.5 ms less time to first byte and 132.5 ms less time to load, with the same total destination HTML bytes. Each of the five missed predictions fetched an unused 69,363-byte document. Timing on misses varied. The page size, hover time and local server workload are specific to this fixture.
