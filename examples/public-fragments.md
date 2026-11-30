# Public text fragments with Varnish

Configure the Varnish backend and canonical host in `public-fragments.vcl`. Set the same dedicated random token of at least 32 bytes in that configuration and in the `ACEREDIS_PUBLIC_ESI_TOKEN` string constant in wp-config.php. Restrict access to the origin. The PURGE ACL must admit only the actual origin. If public traffic reaches Varnish through another loopback proxy, reject public PURGE requests there as well. For a subdirectory installation, include its path before `/aceredis-public-fragment/` in the VCL. Only enable public caching on pages already safe for every guest.

In ARC's **Varnish** settings, select **Serve registered public text fragments through Varnish ESI** (`enable_esi`). Sites upgrading from token-only configuration retain their previous behaviour until an explicit value is saved. A site without a valid token cannot serve fragments, even with the setting on. To turn off assembly, clear the checkbox and save. ARC queues a site ban with its Varnish bridge. Check the Varnish status or purge existing shells and fragments at the proxy if the bridge cannot reach it. The origin then serves ordinary inline text.

Register a short lowercase slug, a positive lifetime in seconds (capped at 3,600), and a callback that returns public plain text. Template code prints the escaped result.

```php
add_filter('aceredis_public_fragments', static function ($fragments) {
    $fragments['opening-times'] = [
        'ttl'  => 60,
        'text' => static function () { return get_option('shop_public_hours', ''); },
    ];
    return $fragments;
});
```

```php
echo \AceMedia\RedisCache\PublicFragments::render('opening-times');
```

Give the callback a visitor-independent result. Keep personal information, account details, forms, security tokens and shopping carts out of fragments. With a configured Varnish purge bridge, call `PublicFragments::invalidate('opening-times')` when the value changes. Configure the Varnish server address in ARC to send those purges. Otherwise Varnish refreshes it when its lifetime expires. Use the normal page purge when the inline fallback must also change immediately.

ARC caches the inline page. A trusted Varnish fetch passes the pre-WordPress drop-in and can reuse that same page in WordPress. ARC transforms only complete public HTML responses without cookies, user credentials, private cache directives or existing ESI instructions. The example VCL issues a no-store response downstream for assembled pages so browsers cannot reuse the shell past a fragment’s lifetime. Cookie-bearing and authenticated requests pass through.

### Recognising a registered WordPress block

A public text fragment can also name an existing dynamic WordPress block. Add `'block' => 'my-store/opening-hours'` beside the `text` and `ttl` fields in its registration. ARC recognises that exact block when its render callback returns the same escaped public text, either on its own or inside a single paragraph, span or div. The original wrapper stays intact.

Blocks with attributes, inner blocks, a declared context or other markup keep their original rendering, as do signed-in requests. Each block type can identify one fragment. For a more elaborate block, call `PublicFragments::render()` at the specific position that contains the public text. Keep personalised values outside the fragment callback.
