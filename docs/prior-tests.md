# What the Page Builder 2.39 tests protect

Updating a site should leave a saved layout usable without a conversion. This index records which version 3 checks exercise the behavior behind each historical PHPUnit suite. Start with [the release checks](ci.md) for setup or [the decision history](history.md) for individual fixes.

## Reading the numbers

The case counts belong to [Page Builder 2.39.0 at cd9cd1f7](https://github.com/siteorigin/siteorigin-panels/tree/cd9cd1f74b7448672048f8db90a1c92a7abfbdef). Its nine PHPUnit configurations contain 44 suites, 483 test methods and 991 cases after expanding data providers. The reference runs recorded 57,007 assertions. One generated-input suite accounts for most of those assertions.

The first run on PHP 8.5.0 reported 13 failures in the Polylang suite because its reflection helper calls a deprecated method. All 976 cases outside that suite passed on 8.5.0. A full PHP 8.4 WebAssembly run stopped in the test harness. Running the 15 Polylang cases separately on PHP 8.4.28 succeeded. Test identities were checked for omissions and duplicates before adding the results.

Version 3 has its own tests. The table maps intent and gives a starting point for investigating regressions. It does not count the old assertions as passes on the new code. Some original tests load particular files or replace private dependencies. For example, the layout ID tests searched the original source for specific expressions. The new checks inspect generated selectors, HTML and filtered output.

## Layout access and programmatic changes

| Historical suite | 2.39 cases | Version 3 tests | Behavior to check |
| --- | ---: | --- | --- |
| Abilities | 119 | [abilities](../tests/abilities.php), [ability-writes](../tests/ability-writes.php), [snapshots](../tests/snapshots.php) | Read and update classic layouts and visible Layout blocks, report refusals and preserve neighboring data. |
| AiExposureRest | 9 | [layout-requests](../tests/layout-requests.php), [classic-maps](../tests/classic-maps.php) | Compare the REST response and the PHP reader for empty, classic, block and mixed documents. Retain object shapes on the wire. |
| AiCallSiteArity | 2 | [extension-api](../tests/extension-api.php), [public-contract](../tests/public-contract.php), [ability-writes](../tests/ability-writes.php) | Check public method arguments and observe callback inputs from actual saves. |
| AiExposureResanitize | 5 | [abilities](../tests/abilities.php), [editor-saves](../tests/editor-saves.php) | Validate changed provider data and keep the author’s own unchanged values. |
| LayoutUpdatePreWrite | 22 | [abilities](../tests/abilities.php), [snapshots](../tests/snapshots.php), [multisite](../tests/multisite.php) | Offer a complete proposed classic layout to extensions and stop if the review becomes stale or is refused. |
| LayoutUpdateUnchanged | 37 | [abilities](../tests/abilities.php), [widget-identity](../tests/widget-identity.php), [snapshots](../tests/snapshots.php) | Keep old settings for unaffected widgets across a reorder or an edit to a neighbor. |
| LayoutBlockAiSeam | 9 | [block-writes](../tests/block-writes.php) | Run the provider once on a save. Preserve the author’s edit when the provider declines. Test nested and interrupted writes. |
| LayoutBlockLayoutUpdatePreWrite | 31 | [ability-writes](../tests/ability-writes.php), [abilities](../tests/abilities.php), [multisite](../tests/multisite.php) | Check the selected block after WordPress filters, before saving. Refuse a competing edit or site switch. |
| LayoutBlockLayoutUpdateUnchanged | 16 | [ability-writes](../tests/ability-writes.php), [block-writes](../tests/block-writes.php), [stored-layouts](../tests/stored-layouts.php) | Use stored identity and order to protect untouched settings and resolve ambiguous matches conservatively. |
| LayoutBlockUntrustedWriteE2E | 7 | [ability-writes](../tests/ability-writes.php), [abilities](../tests/abilities.php), [markup](../tests/markup.php) | Apply restrictions to programmatic changes, retain other blocks and report removed formatting. |

## Classic data and imports

| Historical suite | 2.39 cases | Version 3 tests | Behavior to check |
| --- | ---: | --- | --- |
| CopyContentParity | 6 | [mirrors](../tests/mirrors.php), [sources](../tests/sources.php), [revision-compat](../tests/revision-compat.php) | Honor the copy setting, use the expected update method and keep a readable version without overwriting mixed content. |
| DecodePanelsData | 24 | [layout](../tests/layout.php), [editor-saves](../tests/editor-saves.php), [library-import](../tests/library-import.php) | Accept older JSON encodings within the decoding limit and reject malformed or excessive nesting. |
| ImportLayoutGuards | 3 | [library-import](../tests/library-import.php), [importer](../tests/importer.php) | Check identity, permissions, input shape and the result of import filters before applying a new layout. |
| ValidateLayoutStructure | 67 | [layout](../tests/layout.php), [keyed-layouts](../tests/keyed-layouts.php), [damaged-layouts](../tests/damaged-layouts.php), [reconnect-columns](../tests/reconnect-columns.php) | Check row and column membership, historical keys and malformed layouts. Leave a recovery route when placement is uncertain. |
| SavePostMalformedPayload | 24 | [editor-saves](../tests/editor-saves.php), [sources](../tests/sources.php) | Distinguish a deliberate clear from an incomplete or invalid edit. |
| SavePostPreSaveFilterNullStyle | 2 | [editor-saves](../tests/editor-saves.php), [styles](../tests/styles.php) | Support missing style data when a provider or extension supplies a layout. |
| SavePostRawFlagSanitization | 4 | [editor-saves](../tests/editor-saves.php), [block-writes](../tests/block-writes.php) | Treat transient widget flags as form bookkeeping. Enforce the caller’s save permissions. |
| MetaCap | 107 | [metadata-policy](../tests/metadata-policy.php), [wordpress](../tests/wordpress.php) | Exercise seven protected fields, account-specific decisions, independent keys and the effect of changing database answers. |
| KsesDeep | 33 | [block-writes](../tests/block-writes.php), [entity-order](../tests/entity-order.php) | Keep plain query parameters and scalar types while processing markup and entities through WordPress. |

## Block saves and notifications

| Historical suite | 2.39 cases | Version 3 tests | Behavior to check |
| --- | ---: | --- | --- |
| LayoutBlockCoreKsesAmpersandRepair | 15 | [block-writes](../tests/block-writes.php), [entity-order](../tests/entity-order.php) | Undo only the relevant WordPress pass and preserve literal entities, escaped classes and query keys. |
| LayoutBlockCustomizerSanitize | 15 | [block-writes](../tests/block-writes.php) | Exercise changeset ownership, the current request, errors returned by WordPress and nested Layout blocks. |
| LayoutBlockInsertPostDataValidation | 6 | [layout-hooks](../tests/layout-hooks.php), [block-writes](../tests/block-writes.php) | Check the insert filter and save slashed content through WordPress with revisions and changesets kept separate. |
| LayoutBlockRenderTrust | 2 | [block-writes](../tests/block-writes.php), [stored-layouts](../tests/stored-layouts.php) | Handle incomplete block attributes without granting new permissions or rewriting saved data on display. |
| LayoutBlockWidgetBlockOption | 4 | [layout-hooks](../tests/layout-hooks.php), [rollback](../tests/rollback.php) | Validate widget area updates once. Keep the previous option for an unreadable submission and preserve unrelated widgets. |
| LayoutBlockWpBlockValidation | 3 | [wordpress-patterns](../tests/wordpress-patterns.php), [entity-order](../tests/entity-order.php), [pattern-indexing](../tests/pattern-indexing.php) | Use saved and synced patterns through the core block routes, including embedded Layout blocks. |
| MarkupRemoval | 48 | [markup](../tests/markup.php), [abilities](../tests/abilities.php) | Compare markup before and after a change, preserve the source of a removal and avoid logging field contents. |
| LayoutBlockMarkupRemoved | 26 | [markup](../tests/markup.php), [block-writes](../tests/block-writes.php) | Exercise REST writes, interrupted widget processing, document order, editor permissions and failing listeners. |
| LayoutBlockMarkupRemovedMigration | 5 | [markup](../tests/markup.php) | Distinguish moves from losses, keep ambiguous reports anonymous and release one-time observers after failures. |

## Widget identity, queries and translations

| Historical suite | 2.39 cases | Version 3 tests | Behavior to check |
| --- | ---: | --- | --- |
| GetWidgetsInstanceKey | 6 | [legacy](../tests/legacy.php), [widget-identity](../tests/widget-identity.php) | Recognize the hash, numeric and prefixed object keys used by different WordPress versions. Preserve explicit aliases. |
| GetWidgetsInstanceKeyFuzz | 3 | [legacy](../tests/legacy.php) | Rotate mixed registrations through 24 catalogs and check duplicate handling, key types and display names. |
| PostLoopViewerCanRead | 11 | [loop-visibility](../tests/loop-visibility.php), [post-loop](../tests/post-loop.php) | Resolve IDs, partial rows and posts. Test public, private and draft items and inherited attachment status as two users. |
| PolylangTranslationsUnserialize | 15 | [translation-groups](../tests/translation-groups.php), [polylang](../tests/polylang.php) | Read cached terms as data, reject ambiguous sync groups and test independent drafts and linked copies with Polylang installed. |
| SidebarsEmulatorWpmlPrefix | 10 | [languages](../tests/languages.php) | Handle translated home pages, escaped language directories, fallback locales and temporary sidebar registration. |
| WpRocketCompat | 19 | [cache](../tests/cache.php) | Exercise cache callbacks during editing and ordinary updates, plus real and simulated lazy image loading. |

## CSS, design settings and output

| Historical suite | 2.39 cases | Version 3 tests | Behavior to check |
| --- | ---: | --- | --- |
| ContainerBreakerGate | 14 | [containers](../tests/containers.php), [grid](../tests/grid.php), [renderer-modes](../tests/renderer-modes.php) | Check the active container, available theme support, stretch behavior and rendering in widget areas. |
| CssBuilderSelectorIndex | 193 | [css](../tests/css.php), [renderer-modes](../tests/renderer-modes.php), [stored-layouts](../tests/stored-layouts.php) | Check selectors for historical keys, numeric positions and filtered IDs through the public builder. |
| FooterLayoutCss | 6 | [footer](../tests/footer.php), [block-styles](../tests/block-styles.php) | Collect sheets for late, repeated and nested layouts without losing a required rule. |
| LayoutIdCanonicalisation | 29 | [renderer-modes](../tests/renderer-modes.php), [layout-hooks](../tests/layout-hooks.php), [block-styles](../tests/block-styles.php) | Match layout identifiers in HTML and scoped styles across old and current rendering modes. |
| StoredLayoutCssSelector | 7 | [stored-layouts](../tests/stored-layouts.php), [keyed-layouts](../tests/keyed-layouts.php) | Match CSS to the rendered widget position even when historic IDs or array keys differ. |
| SettingsThemeSupport | 8 | [preferences](../tests/preferences.php) | Respect explicit site choices before theme support and plugin defaults, including missing and null entries. |
| StylesAdminColdRegistry | 2 | [styles](../tests/styles.php), [style-forms](../tests/style-forms.php) | Keep settings belonging to controls that have not registered or are temporarily unavailable. |
| StylesAdminImageSizeField | 2 | [styles](../tests/styles.php), [media-review](../tests/media-review.php) | Retain theme-defined image size choices and review a missing size before conversion. |
| StylesAdminNullStyle | 8 | [styles](../tests/styles.php), [style-hooks](../tests/style-hooks.php) | Handle absent and null style data and keep unknown extension keys when editing other fields. |
| StylesHeadingColor | 7 | [style-hooks](../tests/style-hooks.php), [grid](../tests/grid.php), [renderer-modes](../tests/renderer-modes.php) | Use the configured heading color in the correct scope and retain extension controls. |

## Where the checks differ

- Old import tests asserted cleanup of a PHP upload. The current editor sends JSON for review. The library and importer checks cover rejecting the request before a write.
- A malformed block widget option retains its previous value. The original unit harness passed the invalid input back to its caller. Test the stored widget area when reviewing upgrades.
- Malformed translation members are ignored without constructing classes. The original test suite also examined PHP warning text. The new checks examine the sync decision and whether a class callback ran.
- Polylang tests that call its metadata API require the plugin and configured languages. WPML directory and commercial WP Rocket callback tests use local stand-ins. An installed copy of each commercial plugin and its production configuration still need a staging check.
- Match real customer layouts visually as well as structurally. Keep Classic CSS for the initial upgrade. Use [the upgrade guide](upgrade.md) to review Modern CSS and any conversion separately.
