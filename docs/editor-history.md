# Editor compatibility notes

These are the earlier changes on `develop` that informed the React rewrite. The links below point to the new implementations and tests. PHP rendering, persistence and extension behavior have a [separate history](history.md).

For each commit, `git show -s --format=fuller <id>` gives the original rationale. The checks exercise the new code. They do not require a checkout of the old editor.

## Loading and saving data

| Earlier changes | Behavior retained | Checks |
| --- | --- | --- |
| `34951519`, `daf3a2fe`, `caed1b43`, `66fa2ebe` | Some empty, never-configured pane inputs store a JSON string containing the empty string. Only the pane adapter recognizes this sentinel. A copied widget form gets its own editor and initializing it twice leaves its saved fields intact. | [Layout tests](../tests/layout.test.mjs) and the “Legacy pane fields” case in [browser tests](../tests/editor.browser.mjs). |
| `ff216d48`, `a25f6968`, `f163e571`, `0fc3ecd4`, `a7058030` | Reject malformed row, cell or widget collections before creating editable state. An invalid classic document keeps its source field disabled, offers the original payload as a download and leaves WordPress content visible. Named historical row keys keep their original references. | Layout tests for invalid documents and keyed references. Browser cases for malformed classic values and importing Layout blocks with JSON strings. |
| `08469963`, `bea0fba2` | Null styles in saved data must not crash a dialog. Reading a style uses an empty dictionary when necessary. An untouched field stays intact. Editing only widget content preserves existing cell coordinates and storage order even when IDs are missing. | [Layout model](../editor/layout.ts), [style controls](../editor/styles.tsx), [PHP style tests](../tests/styles.php), layout and template browser cases. |
| `fb1b9d31`, `0b003a8b` | The first history entry captures the loaded layout. During a drag, the insertion marker changes without altering the saved widget list. Dropping commits a complete movement in one edit. | “History restores the exact first snapshot” and “Row styles, pointer and keyboard moves” browser cases. The model suite also runs 5,000 deterministic move and resize operations. |
| `8bb49e83`, `46e517a1` | Old blocks without saved markup and blocks with a content preview remain valid. Each Apply updates the block data immediately. The server refreshes portable content on save. Earlier copies of generated markup cannot replace a newer edit. | “New and legacy Gutenberg blocks”, “Classic, live editor, Layout block” and “The Gutenberg parser preserves layouts” browser cases, plus [server save tests](../tests/editor-saves.php). |
| `597a6de2`, `9a05a8b4`, `e39c4117` | Widget areas and the Customizer need the new attributes before any preview request finishes. Templates and template parts use entity IDs such as `theme//slug`. A preview for them must not use the numeric ID of a different post. | [Post context](../editor/context.ts), [block integration](../editor/block.tsx), [server block writes](../tests/block-writes.php). The manual entity checks below also exercised these hosts on WordPress 7.2. |
| `05fac116`, `a705bd3b`, `7063a88b`, `e4671f2f`, `f145b2bb`, `0ba555e9` | “Save all changes now” is a keyboard-operable checkbox shared by row, column and widget dialogs during one editor session. The host saves only after applying the current changes. A disabled draft control must never trigger Publish. The live block editor saves through its existing WordPress registry. | “Gutenberg inline save” and “Classic inline save” browser cases, including a second edit and a draft reload. |

## Interaction and styles

| Earlier changes | Behavior retained | Checks |
| --- | --- | --- |
| `16585b37`, `6330c231`, `4098e4eb`, `9750e0c4`, `9f41fb9f` | Column presets and direction controls are native buttons. Steppers and a direct column count selector work with a keyboard. A divider uses the available content width, ignores zero-width measurements, reverses arrow direction in RTL and follows Home, End and Shift shortcuts. Narrow boards wrap the controls while preserving actual percentages. | “Dense rows” and “Row styles” browser cases. The first covers 320, 390, 820 and 1366 pixel viewports and editing a legacy 36-column row. |
| `1360a91c`, `0a33f612`, `688368a7` | Image sizes use WordPress labels. A multiple selection is stored as a map keyed by option ID. The starter library places heading colors on cells because heading color applies to cells and widgets. | “Style fields” browser case, [starter tests](../tests/patterns.test.mjs) and PHP style tests. |
| `4283acaf`, `9b69ae61`, `c5b512a2`, `86c69fd8`, `d0496d6c`, `9abfcc29` | A contextual menu opened inside an iframe must be positioned in the admin viewport. Each listener belongs to the active scope. Extensions can set priority and require confirmation. Escape returns focus to its launcher. | [Menu implementation](../editor/menu.tsx) and “Context menus” browser case, including the block canvas and nested live editor. |
| `9a9ded52`, `268bd582`, `4c1c698a` | Decode presentation entities and render names and descriptions as text. Dialogs use WordPress admin styling. Media selection uses the WordPress admin registry even when the layout lives in the canvas iframe. | [Registry adapter](../editor/config.ts), [dialog controls](../editor/ui.tsx) and [media field](../editor/media.tsx). “The WordPress media picker” browser case covers opening and dismissing the picker and selecting an image on a populated media library. An empty media library exercises the URL fallback. |
| `b9df7b48`, `df2a2ba1` | Search all registered layouts and list every item returned for each page of a directory. Switching to files or clipboard keeps those controls visible. The catalog starts locally. Online directories require a user choice and search terms are submitted explicitly. | [Layout catalog](../editor/catalog.tsx) and “Starter layouts”, “Clone a local Page Builder page” and “Online layout browsing” browser cases. Directory tests use simulated responses and never contact external providers. |

## Live preview lifecycle

| Earlier changes | Failure avoided | New checks |
| --- | --- | --- |
| `1b753d19`, `fc4e39d9`, `4475c00c`, `4aa69733` | A stale preview must never take over a newer layout or accept edits at old coordinates. Failed and slow requests need an accessible retry, including on short phone screens. | “Preview errors” uses a 403, invalid response, controlled 20-second delay and a late reply. The board stays editable and the newest response wins. |
| `730b7542`, `4c3e4c71`, `96d52552`, `31c77ab7`, `5327b161`, `26930df4` | Reloading a simple document on every edit loses scroll and focus. Applying individual CSS edits can leave stale rules, stylesheets or wrappers. The same inert document can receive a complete rendered subtree and its entire generated stylesheet in one update. A changed registered stylesheet list creates a fresh shell. | “Live previews reuse only plain documents” verifies document identity, immediate removal of old CSS, scroll restoration and keyboard actions. |
| `7d9e509f`, `c8c7e771`, `950df298`, `c7173634` | Complex widgets, shortcodes and embeds may depend on document initialization. The editor must not retain a previous widget's controls, backgrounds, wrapper markup or event listeners as layouts change. | [Document tests](../tests/preview.test.mjs) and the live preview browser cases. [Preview rendering](../editor/preview.tsx) reuses a document only for ordinary text or static HTML. Transitioning into or out of a dynamic layout changes the document. |

The editor preview is intentionally passive. Post content cannot execute JavaScript or submit a form in the sandbox. The parent handles widget selection and keyboard navigation. Check video, maps, third-party scripts and other interactive behavior on a normal WordPress preview page. Live previews use a complete renderer response, so changes to wrappers and generated CSS arrive together.

## Entity checks on a disposable WordPress site

1. With a classic theme, add a SiteOrigin Layout to a widget area. Edit a widget, apply it and immediately save with the keyboard. Reload, verify the title and check the front end.
2. Open the same sidebar in the Customizer, edit the title and apply. WordPress must mark the changeset unsaved immediately. Publish the test changeset, reopen it and verify the stored block.
3. With a block theme, add a Layout block to a temporary template and a temporary template part. Save each edited entity through WordPress. Reopen both and verify that their blocks validate and retain separate content.
4. Restore the test theme after these checks. The default browser suite writes new draft pages only, so it leaves site-wide theme selection, templates and sidebar assignments alone.

