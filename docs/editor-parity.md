# Editor workflow comparison

The existing release stores a layout in `grids`, `grid_cells` and `widgets`. Version 3 reads that document into an editable model and reconstructs it on changes. This checklist compares user actions from the earlier editor and its browser tests with the current implementation. It identifies areas where a different implementation needs an additional site-specific check.

## Authoring and interoperability

| Workflow from the released editor | What to verify | Automated coverage |
| --- | --- | --- |
| Build a classic page, reorder rows and widgets, save twice | Edit a field, drag a widget to another cell, move a row, then compare the saved content and reopened builder. The original history entry survives the first drag. | [Authoring](../tests/browser/editor-authoring.mjs), [round trips](../tests/browser/editor-roundtrip.mjs), [model](../tests/layout.test.mjs) |
| Move a whole styled column | Widths rebalance, styles and widgets travel with the column. Moving the last column leaves a usable source. The move dialog and keyboard controls work without dragging. | [Authoring](../tests/browser/editor-authoring.mjs), [transfers](../tests/exchange.test.mjs) |
| Move or copy to another Layout block | Choose an editable sibling. WordPress Undo restores both blocks together. A destination edited after opening the dialog must be selected again. | [Authoring](../tests/browser/editor-authoring.mjs), [block transfers](../editor/block-transfer.ts) |
| Copy between pages and installations | Review exported JSON or a clipboard copy before insertion. The editor accepts earlier row and widget model envelopes and the new layout, row, column and widget envelopes. An in-tab copy belongs to the current site and account. | [Authoring](../tests/browser/editor-authoring.mjs), [import formats](../tests/transfer.test.mjs) |
| Open saved or starter layouts, clone a page, browse a directory | Check insertion before and after existing rows, explicit replacement, paging, search and turning online access off. Directory tests use simulated responses. | [Authoring](../tests/browser/editor-authoring.mjs), [starters](../tests/patterns.test.mjs), [WordPress patterns](../tests/wordpress-patterns.browser.mjs) |
| Restore a layout | History includes the original snapshot. A private classic recovery copy is offered for review. A changed document or a second editor can invalidate an older copy. | [Saving](../tests/browser/editor-saving.mjs), [recovery](../tests/recovery.test.mjs) |
| Edit existing text, media and third-party forms | Preserve complex HTML and shortcodes, explicit empty values, zero IDs, image settings and unknown extension fields. Test the actual form after an update and reload. | [Widgets](../tests/browser/editor-widgets.mjs), [controls](../tests/controls.test.mjs), [optional integrations](../tests/editor-integrations.browser.mjs) |
| Edit a nested Layout Builder, a repeater or Layout Slider | An unused nested field can open empty. A damaged saved layout remains protected. A parent dialog can discard local edits. Controls belong to the active child. | [Panes](../tests/browser/editor-panes.mjs), [sidebar and repeater fixture](../tests/browser/editor-sidebar.mjs) |
| Edit row ratios, styles and post queries | Check custom presets, filtered column counts, historical unit formats, mobile order, RTL resizing, reset behavior, selected posts and missing theme templates. | [Controls](../tests/browser/editor-controls.mjs), [presets](../tests/presets.test.mjs), [Post Loop](../tests/browser/editor-queries.mjs) |
| Convert a page or recover a portable copy | Reopen old attributes, convert a copy into native blocks, undo and compare. Where a native equivalent would lose widget settings, the conversion retains an editable SiteOrigin block. Mixed documents have separate recovery options. | [Round trips](../tests/browser/editor-roundtrip.mjs), [portability](../tests/portability.browser.mjs), [mixed pages](../tests/editor-integrations.browser.mjs) |
| Edit a sidebar, template, template part, synced pattern or draft in the Site Editor | Save immediately after applying a widget. Inspect the actual entity, including updates made through a parent template or the page sidebar. Check the leave warning and switching Customizer sections. | [Entity checks](editor-history.md#entity-checks-on-disposable-wordpress-sites) |

## Preview behavior

The released Live Editor tests cover changes to individual DOM nodes, wrappers, executable widgets and page-wide CSS. The new renderer returns the entire layout and generated CSS together. A plain layout can reuse its document while replacing the managed subtree and stylesheet. A changed stylesheet list, embedded content, a shortcode or an unfamiliar widget gets a fresh passive document. The [browser cases](../tests/browser/editor-live.mjs) compare the managed HTML and CSS with a fresh render after moving, resizing, styling, adding and deleting content. They also exercise delayed and failed requests, retries, keyboard activation, scroll preservation and mobile layout.

The inline Gutenberg preview takes its media-query viewport from the editor canvas. The available block width still constrains the row. The [viewport test](../tests/browser/editor-live.mjs) measures both widths and both cells, changes between desktop and mobile, then edits a widget from the preview and immediately saves. Local theme fonts and global styles can be supplied through the isolated preview's managed stylesheet.

The sandbox intentionally leaves scripts and submissions inactive. Use WordPress Preview for real maps, forms, sliders, script-dependent measurements, theme headers and footers, and frontend navigation. When validating a particular theme, compare the Gutenberg canvas, the Live Editor at the relevant breakpoint and a saved page with that theme active. Theme-specific wrappers or scripts can affect the final layout.

## Release checks that depend on the site

- Exercise each third-party widget's actual control and frontend output. The editor preserves unknown settings and provides WordPress form events. Integrations that rely on inline scripts in returned markup or direct mutation of the earlier Backbone view tree may need changes.
- Test enabled caching, translation and SEO plugins with representative content. The [integration notes](editor-history.md) describe the provider fixtures and the earlier issues that informed these checks.
- Validate recovery and conversion on copies of older pages. Verify the saved page with both plugins active, one disabled and both disabled. The portable copy preserves readable content. Dynamic queries, forms and interactive controls require the corresponding runtime.
- Compare layouts containing plugin-specific settings before a production rollout. The automated fixtures cover the documented formats and workflows. They cannot establish compatibility with every installed extension or theme.

