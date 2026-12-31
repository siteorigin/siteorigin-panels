# Page Builder 2.39 browser workflows in version 3

The [2.39.0 browser tests at cd9cd1f7](https://github.com/siteorigin/siteorigin-panels/tree/cd9cd1f74b7448672048f8db90a1c92a7abfbdef/tests/e2e) contain 37 files ending in `.test.js`. Look up the old filename without that suffix below. Each row points to a place to investigate the same behavior today. It does not claim that the old Playwright suite ran against the new interface.

The [test setup](ci.md) explains how to use disposable WordPress sites. The [editor history](editor-history.md) lists required plugins, site types and environment variables for optional checks. See also the [PHPUnit coverage map](prior-tests.md) and the [manual editor checklist](editor-parity.md).

## Building and saving pages

| Earlier file | Current checks | What they exercise |
| --- | --- | --- |
| `builder-classic` | [Authoring](../tests/browser/editor-authoring.mjs), [page round trip](../tests/browser/editor-roundtrip.mjs) | Create rows, place and move widgets, save a draft and reopen the page. |
| `builder-layout-block` | [WordPress saves](../tests/browser/editor-saving.mjs), [previews](../tests/browser/editor-live.mjs), [round trip](../tests/browser/editor-roundtrip.mjs) | Keep blocks valid after edits. Wait for required widget validation, handle cancellation and failures, and ignore late preview replies. |
| `builder-history` | [Authoring](../tests/browser/editor-authoring.mjs), [Undo and Redo](../tests/browser/editor-roundtrip.mjs) | Restore the first document after deleting or moving an item, keep partially completed drags out of history and undo changes to one of several similar widgets. |
| `builder-home-page` | [Vantage Home Page](../tests/browser/editor-home.mjs), [home settings](../tests/home.php) | Save a draft, publish, preserve a page template, then restore the previous front page and reading preferences. |
| `builder-live-editor` | [Live editing](../tests/browser/editor-live.mjs), [page round trip](../tests/browser/editor-roundtrip.mjs), [preview documents](../tests/preview.test.mjs), [isolated block editor](../tests/browser/editor-isolation.mjs) | Edit from the preview, compare geometry and content with a fresh render, retain scroll and handle slow requests, errors and changes to another block. Verify Live Editor, History and inline editing under WordPress media isolation. |
| `builder-nested` | [Nested dialogs](../tests/browser/editor-panes.mjs), [nested data](../tests/nested.php) | Edit and save a child layout without publishing an incomplete parent widget. Check mobile editing and nested styles. |
| `builder-pane-widget` | [Pane controls](../tests/browser/editor-panes.mjs), [nested model](../tests/nested.test.mjs) | Initialize a numbered widget after cloning, reuse its controller on repeated events and reattach after a field replacement. Handle empty inner fields across paste, history and imports. A broken pane retains its source, including all seven widget records in the partial-load case. |
| `builder-pane-fuzz` | [Generated panes](../tests/browser/editor-pane-inputs.mjs), [pane controls](../tests/browser/editor-panes.mjs), [damaged layouts](../tests/damaged-layouts.php) | Check 2,000 inputs inside a widget dialog and the first 300 again inside sidebar markup. Compare lock state, detached snapshots and unchanged source. This new deterministic set differs from the original generator. [History notes](editor-history.md#updating-page-builder-first) describe the differences observed against 2.39.0. |
| `builder-description-escape` | [Widget cards](../tests/browser/editor-widgets.mjs) | Decode a caption or description once, retain quoted text and avoid inserting executable markup. |
| `builder-instance-widget` | [Registered sidebar widget](../tests/browser/editor-sidebar.mjs), [widget identity](../tests/widget-identity.php) | Save, reopen and render a widget registered as an object. Keep the resolved class and the stored identity separate. |

Version 3 records the edited Layout block attributes locally. A preview is a view of that edit. It cannot restore older attributes when a slower response arrives. WordPress still waits for any required widget validation before saving.

Live Editor uses [an isolated preview document](../editor/preview-document.ts). It replaces the rendered content and managed CSS together. Only plain layouts can reuse the surrounding document. Scripts cannot run there and embedded frames become placeholders. The earlier tests for preserving active scripts and swapping individual DOM fragments do not apply directly. Test interactive embeds on a normal frontend preview. The [older preview routes](../tests/requests.browser.mjs) retain their isolation header checks.

## Other WordPress editors and add-ons

| Earlier file | Current checks | What they exercise |
| --- | --- | --- |
| `builder-widget-area` | [Sidebars](../tests/browser/editor-sidebar.mjs), [sidebar rows](../tests/editor-area.browser.mjs), [containers](../tests/containers.browser.mjs) | Add a Layout Builder widget, save its option, view the sidebar and reopen it. Check the body class for active and inactive areas. Before the script runs, backgrounds stay inside their own sidebar and links remain usable. After measurement, stretched rows reach the selected edges. |
| `layout-block-widgets-screen` | [Sidebar saves](../tests/browser/editor-sidebar.mjs) | Check the save shortcut and the temporarily disabled Update control during validation. Compare REST storage with the editor across a layout save, a widget change and an unrelated Paragraph edit. Check the published Button, Image Grid, Post Carousel and Slider with Widgets Bundle 2 active. |
| `layout-block-customizer` | [Customizer](../tests/browser/editor-sidebar.mjs), [changeset authors](../tests/browser/editor-customizer.mjs), [block writes](../tests/block-writes.php) | Mark an edit dirty, switch sections, check navigation warnings, preview and publish. Preserve bare ampersands. Compare a restricted author's preview with an anonymous link and an administrator review. Schedule the edit, verify the WordPress event and trigger the publication transition without waiting for cron. |
| `layout-block-site-editor` | [Site Editor](../tests/browser/editor-site.mjs), [entity order](../tests/entity-order.php), [template settings](../tests/template-objects.php) | Edit templates, template parts, synced patterns and pages. Check the edited entity and historical key order. Edit a paragraph in a theme file template and inspect the first saved copy for empty and numeric-keyed objects in a direct Layout and a named pattern. |
| `layout-slider-editor` | [Panes](../tests/browser/editor-panes.mjs), [older bundle fields](../tests/browser/editor-bundle.mjs) | Retain new frame defaults, explicit blank values and the correct nested layout after removing a sibling. |
| `layout-slider-stretch` | [Layout Slider](../tests/browser/editor-slider.mjs), [pane settings](../tests/browser/editor-panes.mjs) | Save sliders in Classic and Gutenberg. Change slides on desktop, resize and return on a phone. Check the edges of both a Full Width row and its nested Layout Builder, the selected color and padding, link opacity, clipping and hit targets. The narrow slider uses centered links because stretching the content to the viewport can clip text aligned to either edge. |
| `widget-dialog-cache` | [Widget picker](../tests/browser/editor-catalog.mjs) | Toggle bundled and recommended widgets, add and remove a theme recommendation, and keep stored widgets editable through those changes. |
| `layouts-directory` | [Source picker](../tests/browser/editor-authoring.mjs), [file review](../tests/browser/editor-files.mjs), [library](../tests/library.php) | Check consent, search, pagination, opt-out and local file handling. The remote directory responses are simulated. |
| `settings-search` | [Preferences](../tests/preferences.browser.mjs) | Search, clear a query, show no results, save a change and check narrow screens. The current UI filters controls in place. |
| `dialog-search-fields` | [Control measurements](../tests/browser/editor-controls.mjs) | Check 32-pixel search boxes in the widget picker and layout library. |
| `dialog-selects` | [Control measurements](../tests/browser/editor-controls.mjs) | Check arrow clearance, multiple selections, RTL and a long background image size label on desktop and mobile. |

The scheduling check uses Twenty Twenty-One. On Vantage 1.20.33, late Customizer registration through WP-CLI failed to load `SiteOrigin_Customize_Fonts_Control` even with all plugins skipped. The Vantage sidebar check covers interactive publishing only.

## Public page appearance

| Earlier file | Current checks | What they exercise |
| --- | --- | --- |
| `css-container-breaker` | [Theme wrappers](../tests/containers.php), [browser dimensions](../tests/containers.browser.mjs) | Keep a row full width inside a fixed container with a child selector and avoid a singular page override on archives. |
| `full-width-delayed-settings` | [First frame](../tests/editor-stretch.browser.mjs), [frontend assets](../tests/frontend-assets.php) | Measure without the old settings global. Supply it after the first frame and repeat the check on resize. |
| `full-width-initialization` | [First frame](../tests/editor-stretch.browser.mjs), [containers](../tests/containers.browser.mjs), [responsive grid](../tests/grid.browser.mjs) | Check the initial body class while loading, at DOM ready and on the first measurement frame. Compare fills with scripting disabled and after changing the viewport. |
| `nested-stretch-initialization` | [Nested widths](../tests/editor-stretch.browser.mjs), [nested rendering](../tests/browser/editor-panes.mjs), [containers](../tests/containers.browser.mjs) | Check overflow before DOM ready, measure three levels of stretched rows on desktop and mobile in both writing directions, reveal a hidden tab and verify a narrower container. |
| `heading-color` | [Editor and public page](../tests/browser/editor-headings.mjs), [renderers](../tests/renderer-modes.php), [conversion](../tests/browser/editor-conversion.mjs) | Set and clear heading colors, compare the nearest column and widget choices and keep explicit link and widget colors in Classic and Modern styling, including float layouts. |
| `layout-css-footer` | [Footer layouts](../tests/browser/editor-footer.mjs), [late styles](../tests/footer.php), [asset queues](../tests/frontend-assets.php) | Check Layout blocks and sidebar widgets at priorities 10, 20, 100 and the maximum integer for all three CSS locations. Exercise unchanged, revised and discarded markup separately. The browser fixture uses a temporary theme response with no other layout. |

## Permissions, requests and integrations

| Earlier file | Current checks | What they exercise |
| --- | --- | --- |
| `abilities-registration` | [Abilities API](../tests/abilities.php) | Inspect registered abilities, discovery metadata and schemas, then read through the REST handler on supported WordPress versions. |
| `abilities-mcp` | [Abilities API](../tests/abilities.php), [ability writes](../tests/ability-writes.php), [adapter session](../tools/ci/mcp.mjs) | Check MCP metadata and run the underlying WordPress operations. Supply the optional `--mcp` adapter ZIP to test discovery, Classic and Gutenberg posts, reviewer vetoes and denied access over HTTP. |
| `layout-update-pre-write` | [Classic review](../tests/abilities.php), [block review](../tests/ability-writes.php), [snapshots](../tests/snapshots.php) | Review changes, honor vetoes and reject stale writes before replacing saved content. |
| `layout-update-structure` | [Layout data](../tests/layout.php), [keyed documents](../tests/keyed-layouts.php), [ability writes](../tests/ability-writes.php) | Resolve references, reject incomplete layouts and distinguish clearing content from invalid data. |
| `layout-update-unchanged-widgets` | [Widget identity](../tests/widget-identity.php), [abilities](../tests/abilities.php), [block writes](../tests/ability-writes.php) | Preserve unchanged and moved widgets while filtering edits to a neighbor. |
| `layout-block-markup-removed` | [Markup reports](../tests/markup.php) | Compare unrestricted, restricted and unauthored writes. Verify reports, affected blocks, stopped writes and listener errors. |
| `meta-key-authorization` | [Metadata policy](../tests/metadata-policy.php), [WordPress](../tests/wordpress.php) | Reserve aliases of the layout key and keep unrelated fields under the normal WordPress policy. |
| `meta-write-authorization` | [Metadata policy](../tests/metadata-policy.php), [multisite](../tests/multisite.php) | Check add, update and delete capabilities on ordinary and network installations. These checks do not replay every historical role through the custom fields UI. |
| `wp-rocket-purge` | [Cache compatibility](../tests/cache.php), [lazy images](../tests/backgrounds.browser.mjs) | Count calls to a local replacement for the commercial purge callback. The separate image test uses the Lazy Load plugin. |
| `rest-session-recovery` | [Session setup](../tests/browser/session.mjs), [Classic save](../tests/browser/editor-saving.mjs), [heartbeat](../tests/heartbeat.php), [request failures](../tests/browser/editor-live.mjs) | The old test covered a REST retry helper. The current harness signs in again with two Classic drafts open. WordPress renews the form tokens, the edited draft keeps its final widget and the untouched layout stays disabled. Anonymous requests and account changes cannot renew a builder token. Preview failures still require an explicit retry. |

For most editor checks the browser signs in as the administrator of a disposable site. Restricted author, unauthenticated and network cases use WordPress integration checks where indicated. Passing one browser command does not imply that optional providers, all site roles or all CSS settings ran.
