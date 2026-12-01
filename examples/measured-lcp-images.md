# Measure the image that determines LCP

Run the source checkout's measurement tool on a build machine with Playwright and Chromium installed. Start with a public page and save the report outside the theme.

```sh
node bin/measure-lcp-image.cjs https://example.org/events/ ./candidate-profiles > before.json
```

The tool makes three anonymous visits each with mobile and desktop Chromium, always using a fresh browser context. Each sample reports the largest contentful paint, the image selected by the browser and the matching resource request count. Its clock stops 2.5 seconds after the load event. This measures a lab visit. A text LCP, different winning elements, an existing image preload or another high-priority image makes the page ineligible. A single responsive image may select different image files at different widths, including Lens picture sources. Profiles expire after seven days.

For a staging trial, put the generated JSON file in the active theme's `arc-lcp-images/` directory and register theme support during `after_setup_theme`:

```php
add_action('after_setup_theme', static function () {
    add_theme_support('aceredis-measured-lcp');
});
```

Measure and trial the same HTTPS host and path. Once the page has been purged and filled by an anonymous visit, inspect its served HTML. ARC sets `fetchpriority="high"` on the measured image and changes native lazy loading to eager where necessary. It keeps the existing picture, source URLs, sizes and srcset. It skips ambiguous matches, competing image hints, automatic image sizing, changed markup and guest documents that need dynamic placeholders.

Repeat the command without a profile directory for an after report. Compare per-viewport median LCP, the selected responsive asset and its request count against the baseline. Keep the profile only if repeated comparisons show a benefit and both viewports still request the intended image once. If both sizes already load the image promptly, leave the page alone. Rebuild the profile after template, stylesheet or image changes. To withdraw a trial, remove its profile and purge that page's cached HTML.
