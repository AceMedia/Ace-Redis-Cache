# Prefetch a likely next post

WordPress 6.8 and later can prefetch links using speculation rules. ARC can prioritise one existing link on a public post when the site's aggregate counts predict the destination. The feature starts disabled. ARC records no page views, visitor IDs, sessions or paths.

Prepare a local CSV from a source of site-wide counts that you already have permission to use. Each row is the number of transitions between two different WordPress post IDs. Give each pair one row. Keep a later time period separate for evaluation.

```csv
from_post_id,to_post_id,count
101,102,75
101,103,25
```

```sh
wp aceredis navigation train training.csv
wp aceredis navigation evaluate later-period.csv
```

Training replaces this site's model and stores only predicted post IDs. A source needs at least 12 transitions to the same destination and that destination must account for at least 70% of outgoing transitions. The command accepts up to 4,096 distinct pairs in 512 KiB. Evaluation reports correct predictions, attempted predictions and total transitions. Divide correct by attempted for accuracy and attempted by total for coverage. These counts measure predictive accuracy, not page speed.

Enable **Prefetch a likely next post using aggregate navigation counts** under Browser resource hints. Refresh cached post HTML and any external page cache after changing the model or setting. To retire the model, run `wp aceredis navigation clear` and refresh those caches again.

ARC inherits WordPress's existing prefetch exclusions, including opt-out links. It adds an eager rule only on eligible public posts, for links pointing to a same-origin published post without a password. A browser may skip prefetching. ARC leaves WordPress in control when the site disables speculation, uses prerendering, applies additional prefetch rules or already uses eager prefetching. Measure target-site performance and additional requests before enabling it widely.
