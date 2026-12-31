# Checking a Page Builder release

Use the [2.39 test index](prior-tests.md) to find the version 3 checks for a historical behavior and the [decision history](history.md) to see why that behavior matters.

Install Node 22.14 or newer, npm, Composer and a current PHP CLI with DOM, JSON, mbstring, XML and SQLite support. On a developer machine, install the locked dependencies once. The build uses WordPress's own copy of React on the site.

```sh
npm ci
composer install
npm run ci
```

The check builds a temporary copy of the working tree, rebuilds the tracked assets from scratch and compares every byte. It runs the native PHP checks, WordPress coding standards, PHP compatibility checks, TypeScript tests, WPML field generation and packaging. Packing a second time in another time zone must produce an identical ZIP. Use `composer format` to apply PHP formatting, `npm run build` to update compiled assets and `npm run translations` after changing translatable text or source locations.

With WP-CLI on the path, or `WP_CLI_PHAR` set to an absolute PHAR path, the local checks also regenerate and compare the translation template and compile a small test language pack. The WordPress fixtures below always run this step.

## Reproducing ZIP timestamps

For a tagged release, set `SOURCE_DATE_EPOCH` to the release commit time before packaging. Keep the same value when checking the staged ZIP. For example, in a clean checkout at that commit, run `export SOURCE_DATE_EPOCH="$(git log -1 --format=%ct)"` before `npm run package`. Use a distinct timestamp for each different release. ZIP records have two-second precision.

Local builds without that variable derive a stable timestamp from the shipped paths and bytes. The file dates in these development archives are synthetic. The same source produces identical bytes across time zones.

Test an in-place upgrade and a rollback under an active PHP process if the installer preserves file dates. Reusing a single timestamp for different builds left the old PHP class in OPcache in our local test. Even when file dates changed, the first request after each replacement could still run the previous code until PHP checked the files again. Refresh OPcache in the serving PHP workers before reopening traffic. On a managed host, use the host’s deployment or cache controls. A separate PHP command running in a terminal may use a different cache. Verify both the upgrade and the rollback over HTTP.

## Testing a release ZIP in WordPress

The runner checks each script’s output as well as the WordPress debug log after PHP and browser tests. A warning, notice or deprecation from Page Builder, Widgets Bundle, Premium or a test run through WP-CLI’s `eval-file` command fails the run even when all assertions pass. Fatal errors, parse errors, uncaught exceptions and database errors fail the run regardless of origin.

Use trusted, unconfigured WordPress archives and the SQLite Database Integration release from WordPress.org. Put these inputs in a separate directory. The runner does not download software or use an existing WordPress site.

| File | Purpose |
| --- | --- |
| `wp-cli.phar` | WP-CLI with its i18n commands |
| `wordpress.zip` | Current WordPress with bundled default themes |
| `sqlite.zip` | Current SQLite Database Integration with its db.copy drop-in |
| `wp66.zip` through `wp69.zip`, `wp70.zip`, `wp71.zip` | Optional WordPress 6.6 through 7.1 installations |
| `wp59.zip`, `wp60.zip` through `wp65.zip`, `sqlite2.zip` | Optional WordPress 5.9 through 6.5 installations with the 2.1.16 SQLite drop-in |
| `wp-cli-legacy.phar` | Compatible WP-CLI for PHP below 7.2.24. An absolute path in `WP_CLI_LEGACY_PHAR` also works. |

```sh
npm run package
npm run ci -- --fixtures=/path/to/fixtures \
  --panels=dist/siteorigin-panels-3.0.0.zip \
  --widgets=/path/to/so-widgets-bundle-2.0.0.zip \
  --premium=/path/to/siteorigin-premium.2.0.0.zip
```

The optional `--panels` argument requires a byte-for-byte match with the fresh build. Omit either companion ZIP to test without it. With both companions available the runner checks standalone, Widgets Bundle, Premium and all three together. Use `--profiles=standalone,both` to select a subset. On WordPress 5.9 through 6.5 only standalone and Premium apply because Widgets Bundle 2 requires WordPress 6.6. The PHP matrix accepts repeated `--php=/absolute/path/to/php` arguments. Build tooling and code formatting always use the default PHP.

Each installation gets a private folder, its own SQLite database and local administrator, random authentication material, blocked outgoing WordPress HTTP requests, suppressed mail and disabled scheduled jobs. The older profiles disallow file modifications. Tests load the packaged plugin, with a separate sample extension for template and preset overrides. The temporary tree is removed on normal completion and on failed checks.

The runner records each release from its own `wp-includes/version.php` and rejects a mislabeled archive. A maintenance release can occupy the matching series slot. For example, `wp69.zip` accepts WordPress 6.9.x. Include this fixture to test the first core version of the [Abilities API](https://developer.wordpress.org/apis/abilities-api/). Earlier core versions report a skip if the API is absent.

Multisite, WooCommerce, Polylang, additional SEO providers, downgrade rehearsals and language packs in a browser need separate configured installations. See [upgrade checks](upgrade.md) and [translations](translations.md).

## Checking callbacks used by Page Builder 2.39

Run the [extension check](hooks.md) on the current standalone WordPress fixture. Add the Ditty, Events Manager, Popup Maker and WP Event Manager plugin archives to that directory to exercise their integrations as well.

```sh
npm run ci -- --fixtures=/path/to/fixtures --profiles=standalone --hooks
```

## Editing during a staged upgrade

Run this optional check from the Page Builder repository on a disposable loopback site with the original Premium metabox, Custom Body Class and Toggle Visibility active. Repeat with Widgets Bundle 1 and 2. The second profile simulates an editor that still has the original numbered controls open.

```sh
wp --path=/path/to/local/wordpress --context=admin --user=builder eval-file tests/fixtures/legacy-premium.php
```

The check creates two drafts and a real revision, then exercises the original save callbacks. It verifies explicit clears, a shorter list, absent extension data, a nested page save, a later revision and a competing writer. It deletes the temporary pages on exit. A third-party metadata sanitizer registered specifically for the Premium key keeps control of its own storage rules.

To check the visible document controls, use an English, single-site installation with Page Builder 3, both companions and the same add-ons active. Set `WP_ENVIRONMENT_TYPE` to `local` on that site. Supply a local test administrator's password through `WP_PASSWORD` in your environment. Repeat with each combination of Widgets Bundle 1 or 2 and Premium 1 or 2.

```sh
export WP_ROOT=/path/to/local/wordpress WP_CLI_PATH=/path/to/wp-cli.phar
export WP_BASE_URL=http://127.0.0.1:8080 WP_USER=builder
for browser in chromium firefox webkit
do
  WP_BROWSER="$browser" WP_ALLOW_WRITES=1 WP_TEST_DOCUMENT_CONTROLS=1 \
    node --test tests/fixtures/document-controls.mjs || break
done
```

The test sets and clears **Advanced → Body Classes** on two disposable drafts. It reopens each save through the actual editor and compares the database record. Check that an unrecognized extension property, a previous body class key, and a Layout block ID survive. The Gutenberg test edits the paragraph beside the Layout to trigger a normal block save. Each draft is removed after its test if its title and draft status still match.

## Checking WordPress Importer URL rewriting

The import fixtures include pages marked for publication that have lost their Layout settings or their closing comment. Expect repair warnings for these pages. Check that the original is available from the draft, a blank Layout still imports normally, and an ordinary editor save never creates an import backup. The browser test downloads the source from Classic and Gutenberg and compares it byte for byte.

Use a disposable WordPress 6.7 or later installation on 127.0.0.1. Set the environment type to `local` and `WP_HTTP_BLOCK_EXTERNAL` to true. Activate WordPress Importer 0.9.7 and Page Builder. Repeat with the companion plugins active.

```sh
wp --user=builder --exec='define("WP_LOAD_IMPORTERS",true);' eval-file tests/access/import-links.php
wp --user=builder --exec='define("WP_LOAD_IMPORTERS",true); define("DISALLOW_UNFILTERED_HTML",true);' eval-file tests/access/import-links.php
```

The test streams a bundled WordPress image from disk. It imports a native Image and a Layout from a site in a subdirectory, with the rewrite option on and off. A local attachment already occupies the source number. A second draft changes during import and must keep that edit. Three more pages compare public, restricted and scheduled copies before and after the photo arrives. The second run checks the same pages with WordPress HTML filtering enabled. The native block must keep one image, its address and its alternative text even if the filter changes the order of the attributes. The test removes its own documents and files.

With Widgets Bundle 2 and its Button widget active, run the following two imports with and without Premium. They cover a Classic page and a draft containing two Layouts, a nested Layout Builder, adjacent text and a standalone Button. One destination has to move and the other keeps its number. Verify the selected values, saved copies and live URLs for both arrival orders. The regular `tests/importer.php` suite also covers an intervening edit, a duplicate match and a change to the destination’s visibility while saving.

```sh
wp --user=builder --exec='define("WP_LOAD_IMPORTERS",true);' eval-file tests/access/import-post-links.php
wp --user=builder --exec='define("WP_LOAD_IMPORTERS",true); define("DISALLOW_UNFILTERED_HTML",true);' eval-file tests/access/import-post-links.php
```

With the matching Widgets Bundle 2 importer, these tests also run Post Loop queries on the imported documents. Compare the actual ordered results for an array, a URL query and an exclusion in additional arguments. A missing post must leave the whole selection intact. Two simulated save filters change a nearby paragraph or a widget title. The import should reject those changes even on a site where WordPress escapes the query separators.

## Checking public metadata

Run this check separately with Yoast SEO, Rank Math, SEOPress or All in One SEO. Use a disposable local site with both WordPress URLs set to the same `http://127.0.0.1` address including the port, pretty permalinks enabled, outbound HTTP blocked, and a separate web server running. Leave automatic descriptions and social cards enabled. The script publishes five temporary pages and removes them after the checks.

```sh
WP_ALLOW_WRITES=1 wp eval-file tests/providers/public-metadata.php --user=builder
```

The requests check visible and hidden text, a chosen excerpt, an image inside a restricted Group, and an entire page hidden from guests. For Yoast and All in One SEO, the script also checks REST responses for a single page, a field subset and a list. For Yoast it tests the dedicated preview endpoint with a conflicting post ID in the query. Only the synthetic pages use a portless indexing URL. The HTTP requests always use the fixture server’s local port.

## Testing All in One SEO image storage

On disposable sites with All in One SEO active, run both `wp eval-file tests/sitemap-images.php --user=builder` and `wp eval-file tests/media-review.php --user=builder` as a local administrator. Run them once with SQLite and once with MariaDB or MySQL. Both runs check the provider’s final image selection. The MariaDB or MySQL run also reads the saved images back and checks that a previously public photo stays out of the record.

The SQLite adapter used in these tests lacks the MySQL function `LAST_INSERT_ID()`. AIOSEO 5.0.7 uses that function to store a scan even on a plain post with all SiteOrigin plugins inactive. On SQLite the tests end the scan at the image filter, before that write. Use the MariaDB or MySQL run to verify persistence.

## Testing the WordPress MCP adapter

Supply a trusted local release ZIP to test discovery and editing over HTTP. The reference checks used [WordPress MCP Adapter 0.6.1](https://github.com/WordPress/mcp-adapter/releases/tag/v0.6.1). Its published release archive has SHA-256 `1c3cd47c32e99b4e7d8690a44a7890256e92a8b96f61776cbe1894e5483cf676`. The adapter stays outside the Page Builder package.

```sh
npm run ci -- --fixtures=/path/to/fixtures --mcp=/path/to/mcp-adapter.zip
```

The last compatible profile on the default PHP binary runs the adapter checks after the other scripts. This requires PHP 7.4 or later and WordPress 6.9 or later. The Playwright HTTP client signs in to the temporary site and opens an MCP session using protocol `2025-11-25`. No browser installation, external provider or permanent credential is needed.

The [transport test](../tools/ci/mcp.mjs) creates three draft pages and checks a Classic layout, a single Layout block and the second of two Layout blocks. The pre-write listener must see exactly what WordPress stores. The response must match the filtered WordPress read, which can include extra widget fields. A declined save must preserve the post, metadata and revisions without rendering the proposed widget. A logged-out session and subscriber calls also check permission enforcement. The adapter can log those expected denials.

## Browser checks

Install the Playwright browser you want to test. Then append `--browser`, `--browser=webkit` or `--browser=firefox` to the WordPress command. The default is Chromium.

```sh
npx playwright install chromium
npm run ci -- --fixtures=/path/to/fixtures --browser
```

These checks use the last selected profile on `wordpress.zip` and the default PHP binary. A temporary server listens on the loopback address. The browser exercises drafts, the classic editor, Gutenberg, rendering, conversion, post lists and settings. It also checks container edges with scripting disabled, the responsive grid, embedded video, widget sizing and both parallax engines. The runner imports a WordPress media icon into the disposable site for these checks.

Each run edits layouts saved with named, sparse or reordered keys. It checks nested widgets, recovery after an interrupted session, duplication, the native block menu, Code editor changes and cloning. To repeat these cases on a disposable single site with the browser settings below, run `WP_TEST_EDITOR_ORDER=1 node --test tests/editor-surfaces.browser.mjs`. Keep Code editing enabled for the test administrator.

Set `WP_BROWSER` to `chromium`, `firefox` or `webkit` when running a browser test directly. Each suite uses this setting. Restart the server between plugin archives if you extract files with preserved timestamps, since an existing PHP opcode cache can retain an earlier build.

When the browser profile includes Widgets Bundle, CI also tests deactivation on the fresh install. It reads a Classic page and a Layout block in all four states of the free plugins. With Premium active at startup it exercises all eight combinations. It checks responsive images, public links, conditional content and an unavailable form notice. It changes an article while Page Builder is off, then verifies the live list after reactivation, unchanged saved content and restoration of the original plugins.

With Widgets Bundle 2 active, the runner also checks pending form changes in Classic and Gutenberg. Preview should show the latest input without saving it. Apply and Save must wait for validation, and the icon picker must keep its own keyboard shortcuts.

For manual runs of the following suites, use disposable loopback sites with `WP_ALLOW_WRITES=1`, `WP_ROOT`, `WP_CLI_PATH`, `WP_BASE_URL` and an administrator login name in `WP_USER`. Run them one at a time.

The editor browser tests sign in with `WP_PASSWORD`. The widget setup check in `tests/requests.browser.mjs` installs a temporary local widget script provider and removes it after the run. It checks both page editors and the dashboard. On classic themes it also opens the native Widgets screen.

* `WP_TEST_BUNDLE_FLUSH=1 node --test tests/browser/editor-bundle-flush.mjs` requires the Button and Editor widgets in Widgets Bundle 2.
* `WP_TOGGLE_PLUGINS=1 node --test tests/portability.browser.mjs` starts with Page Builder and Widgets Bundle active. Activate Premium before the run to include it in the deactivation checks.
* `WP_TEST_LAZY_LOAD=1 node --test tests/backgrounds.browser.mjs` requires Lazy Load by WP Rocket with images enabled and a local image in the media library. Run it with each parallax setting. It checks ordinary, transparent and parallax backgrounds with scripting enabled and disabled.
