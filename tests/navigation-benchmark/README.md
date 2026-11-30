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

## Warm Redis and mobile-network simulation

Use the shipped release ZIP in a disposable WordPress installation. Verify its SHA-256 against the release checksum before extracting it. Enable Redis page caching, install ARC's matching advanced-cache.php drop-in and configure its Redis host, port and database for the same isolated Redis instance as the plugin. Set `WP_CACHE` and `ACEREDIS_EARLY_SERVE` to true. Use a fresh Redis database for each run, since the settings and fixture posts affect cached HTML.

For this mode set WordPress home and site URL to `http://127.0.0.1` in a private network namespace. The proxy binds to the loopback interface on port 80. ARC rejects HTML containing local development-server asset URLs on nonstandard ports. The upstream PHP server still listens on loopback port 19320. Within that disposable environment run:

```sh
wp --path="$site" eval-file "$suite/fixture.php" warm
php -S 127.0.0.1:19320 -t "$site" "$suite/router.php"
# In a second terminal within the same network namespace
node "$suite/run.cjs" 3 --warm > navigation-warm.json
```

Each combination of payload and arm gets a distinct source, predicted post and alternative post. Their permalinks select different ARC cache keys. The two destination payloads add 4 KiB and 96 KiB of generated post text to the same theme. The proxy requests identity encoding and measures actual destination document body bytes. Warm-up fetches each of the twelve pages until ARC reports a hit. Every measured source, speculative destination and chosen destination must return ARC's hit header and an identity-encoded document. A failed assertion stops the run. The JSON includes those response headers, paths and byte counts.

The proxy adds a fixed 120 ms response delay and meters each response body at 400,000 bytes per second (3.2 Mbit/s). Parallel responses have independent allowances. This models an RTT and per-response throughput on loopback. It does not simulate radio scheduling, shared-link congestion, packet loss or mobile CPU speed. Each size and outcome has three paired repetitions by default when running the command above. Examine the individual deltas as well as their medians.

The fixture prints prediction accuracy and coverage separately, using a synthetic held-out table of aggregate counts, including a source without a stored prediction. Browser journeys deliberately cover equal numbers of hits and misses to measure both costs. Their hit ratio cannot estimate model accuracy or the proportion of correct predictions on a real website.

### Recorded warm-cache run on ARC 0.13.1

On WordPress 7.1.3 and Chromium 150, all 54 measured document requests across 24 navigations were early Redis hits. Three matched pairs ran per row. The timing column is the median difference in completed navigation time with ARC prefetch enabled.

| Predicted document | Visitor chose | Load time difference | Unused HTML per treatment visit |
|---|---|---:|---:|
| Smaller page | Predicted link | 264.6 ms faster | 0 bytes |
| Larger page | Predicted link | 461.5 ms faster | 0 bytes |
| Smaller page | Other link | 0.8 ms slower | 73,353 bytes |
| Larger page | Other link | 24.3 ms slower | 167,561 bytes |

All six correctly predicted treatment visits reused the prefetched document. One small-page hit was 0.2 ms slower than its control. Miss timings varied in both directions. The missed predictions consistently fetched one unused document, and the separate fixture URLs introduced a 14–18 byte difference in the comparison. The run used uncompressed HTML, 120 ms of simulated response latency and 3.2 Mbit/s per response.

On a separate synthetic table of 100 transitions, the model attempted 80 predictions and got 60 right (75% accuracy among attempts, 80% coverage). These figures describe the fixture. Operators should evaluate their own aggregate counts before opting in. ARC accepts post IDs and counts and stores the resulting predicted post IDs. It collects no individual journeys.

[Raw browser observations](results/0.13.1/observations.json) · [Release and fixture details](results/0.13.1/environment.json)
