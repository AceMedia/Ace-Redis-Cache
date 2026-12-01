# Public archive object prefetch experiment

The question is whether predicting recurring public term IDs saves Redis round trips once WordPress bulk reads are batched. Both the capture and the replay are test fixtures. The plugin does not load either one.

## Reproduce

From the plugin root, supply a WordPress core directory containing the Twenty Twenty-Five theme. The capture builds a disposable copy, seeds twelve public posts and five tags, installs ARC's object-cache drop-in, and renders the first category page three times. It uses separate MariaDB and Redis instances on private Unix sockets. It requires PHP with phpredis and mysqli, WP-CLI, MariaDB server and client, Redis server and client, Python 3 and bash. Set `ARC_TEST_PHP` to select another installed PHP binary.

```sh
bash tests/archive-prefetch/capture-trace.sh /path/to/wordpress
php8.4 tests/archive-prefetch/benchmark.php
```

The trace records numeric IDs from the `terms` group at the WordPress API. Repeat reads of the same term in a request are removed when forming the first-read waves. The replay uses the recorded wave shape below, plus three synthetic scenarios. It creates a new Redis socket for each run. Each arm starts with an empty in-request object map and warm Redis values. Within each pair the script checks that both return the same values for requested objects.

The predictor stores up to 32 IDs in a manifest scoped to the synthetic site, category, page and group, with a five-minute TTL. It reads that manifest, fetches the predicted objects in a single MGET, then reads missing objects on demand. It updates the manifest only when the list changes. The reported calls include those manifest reads and writes. Unused bytes count the actual value payload fetched for predicted objects the render never used. Wire overhead and the manifest itself are excluded.

## Results on 1 December 2026

WordPress 7.1.3 and Twenty Twenty-Five displayed ten posts on the archive. Across 67 term API calls, new IDs occurred in just two waves, `[1]` then `[6,2,3,4,5]`. The replay used PHP 8.4, Redis 7.0.15 over a private Unix socket, twenty warm-up pairs and 240 measured pairs per case. Timings cover the Redis/manifest work with synthetic term payloads. They do not measure WordPress response time.

| Archive pattern | Calls, bulk / prefetch | Median µs, bulk / prefetch | p95 µs, bulk / prefetch | Mean unused bytes, prefetch |
| --- | ---: | ---: | ---: | ---: |
| WordPress category trace | 2 / 2 | 82 / 79 | 275 / 448 | 0 |
| Already fetched in one batch | 1 / 2 | 75 / 116 | 194 / 282 | 0 |
| Four stable batches | 4 / 2 | 209 / 122 | 995 / 434 | 0 |
| Four batches, alternating between disjoint sets | 4 / 7 | 210 / 387 | 838 / 1,733 | 12,068 |

The stock archive gained no round trips. A stable four-wave pattern benefited, while rotating results cost both time and data. Keep this experiment outside the runtime until a representative public archive repeatedly exhibits enough distinct reads to pay for the manifest. A pilot should then confirm lower p95 page-generation time under both stable and changing inventory.

Any future runtime integration must use ARC's normal object-cache reads and group eligibility, so exclusions, non-persistent groups and site namespaces still apply. Limit collection to a reviewed public archive and public numeric IDs, bypass authenticated and personalised requests, and cap predicted bytes as well as the number of IDs.
