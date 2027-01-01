# Page Builder editor

## Edit and move content

Choose the pencil above a row to edit it. Its drag handle moves the whole row. Hover over a widget or tab into it to reveal its own move handle and actions. Column tools appear just below the widgets. The plus button adds a widget to that column. Touch screens show the tools without hovering.

In the block editor, insert **SiteOrigin Layout**. Start with a column preset, choose a layout, or import a JSON export. In a classic page, open Page Builder. When the page already has classic content, review the import before saving. The classic import reads the original source unless the visual editor has unsaved changes.

With quick add enabled, the **Add SiteOrigin Layout** button appears on an empty post or page. Press **Tab** from the empty Paragraph to reach it. Press **Shift+Tab** to return or **Enter** to insert the Layout.

You can also use **Add SiteOrigin Layout** from WordPress’s **Options** menu, under **Panels** in recent versions. The menu inserts a new Layout after the selected block. To insert inside a Group, select a block in that Group first. A locked Group can prevent insertion.

Where WordPress provides the command palette, press **Ctrl+K** or **⌘K** and type **SiteOrigin**. With a Layout block selected you can add a widget or row, switch between editing and preview, or open the Live Editor. The commands follow the selected block’s editing permissions. **Add SiteOrigin Layout** inserts a separate block and follows the quick add preference.

In **List View**, a Layout uses its first row label. If no rows are labeled, it uses the first widget label. Where WordPress offers **Rename**, you can set a name for the block itself. That name takes precedence over labels inside the layout. Changing it leaves the rows and widgets untouched.

When you open a block page in Classic, **Use existing content** can bring its blocks into a WordPress **Block** widget. Keep that widget for live content such as Latest Posts. A static copy cannot show new posts automatically. If the page already includes a SiteOrigin Layout, open it in the block editor or review the options in **Tools → Page Builder**. The import leaves the Layout and its surrounding blocks in place.

If the HTML contains a saved Page Builder layout, **Use existing content** checks whether the entire page can be recovered. **Keep the original HTML together** is selected by default. To inspect the structure, expand the row and widget outline. Choose **Recover rows and widgets** and **Import layout** to edit the recovered rows. Review any warnings about static copies or missing widget settings. You can undo the import. Mixed pages stay together so that surrounding content is preserved.

Select a widget to edit its content and styles. **Apply changes** updates the layout. A surrounding dialog can still be canceled, including a parent widget that contains a nested layout. Save the page, template, template part or widget area through its WordPress controls. The optional **Save all changes now** control uses the active editor's save path. Use WordPress’s Publish control when the page is ready for publication.

In the block editor, wait for **Changes saved** before closing the page after an inline save. If WordPress reports a problem, keep the tab open and review the page notices. If you edited the page while WordPress was saving, review the remaining changes and save again.

If a card says **Widget unavailable**, open it to see which widget is missing. The saved settings stay in the layout. Restore its plugin or theme in another tab and choose **Retry** to reopen the form. If the widget needs additional editor scripts, save your other changes before reloading the page.

Turning off **Offer the original Page Builder widgets** hides those choices from the picker. You can still edit instances already on the page.

An eye with a slash marks a saved visibility rule on a row, column or widget. Hover over its name or column width to see the kinds of rules in use. Screen readers announce the same details when the control receives focus. The marker stays visible even if the add-on that enforces the rule is inactive. Check the public page after changing add-ons.

Opening and applying a row, column or widget without changes leaves the layout history alone. If you press Escape while editing column settings, choose **Keep editing** to return to the field or **Discard changes** to close the dialog. **Apply and save** still saves earlier edits to the page.

Apply dialog edits before leaving the page. While a widget, row or column has pending changes, Page Builder asks the browser to warn you before reloading or closing the tab. If you choose to stay, the dialog keeps your edits. Only applied changes reach the post editor or a recovery copy.

Some older Layout Builder widgets contain entries that never appeared on the page. A notice identifies these layouts. You can edit the visible widgets, but the nested row and column structure stays locked so each hidden entry keeps its position. Copies and conversions keep the entries hidden. Where the notice links to **Tools → Page Builder**, open it to recover the hidden widgets on a separate draft. Review that draft before publishing it. The recovery action leaves the source page unchanged.

If the editor cannot place a widget or read a layout, choose **Download original data** to keep a copy. On a saved post, **Review recovery options** opens the tools for that post in another tab. If the tools offer **Review unplaced widgets in a new draft**, you can inspect the recovered content before deciding what to keep.

In a Text widget, **Visual** handles plain text, simple inline formatting and a single plain paragraph. Editing the words keeps the original paragraph tags. **HTML** shows the source and remains available for richer markup, including multiple paragraphs, styles and custom attributes.

**Visual** pastes plain text. If your clipboard only contains a file, image or formatted item with no plain text, the selection stays in place. Use **HTML** to paste source markup you have copied as text.

To change a link, put the cursor inside it and press **Ctrl+K** or **Command+K**. Editing the URL keeps its title, target and relationship attributes. **Unlink** keeps the words and removes the link under the cursor, even when another link touches it.

Older plain Text widgets have an **Automatically add paragraphs** checkbox. WordPress manages paragraph formatting for widgets saved in its visual mode. Switching between **Visual** and **HTML** in Page Builder keeps the widget’s existing paragraph setting.

Use **Duplicate widget** or **Duplicate row** to make a copy directly after the original. These buttons appear beside the item when there is enough space. The actions menu also offers **Duplicate** at any width. **Undo** removes the copy.

WordPress can briefly disable **Save Draft** while it saves a new page title. If **Apply and save** reports that you need to use the page controls, your edits are still in Page Builder. Wait for **Save Draft** or **Update** to become available, then use it to finish saving.

Some WordPress widgets validate changes on the server. If you press Ctrl or Command with S during validation, the post or Widgets editor waits for the result. **Stop waiting** cancels the request and keeps the fields open. After a validation error, correct the input and apply the changes again.

Choose **Move row to…**, **Move column…** or **Move to…** on a widget to select a destination and position. When other editable Layout blocks share the same Gutenberg parent, **Layout block** lets you move the item between them. **Keep a copy in this layout** leaves the original in place. One WordPress Undo reverses the whole transfer. Locked sections and separately managed documents such as synced patterns have their own editing boundaries. To reuse content across pages, use Copy and Paste.

| Focus | Keyboard action |
| --- | --- |
| Add widget | Type to filter widgets. Down moves to the first result. Use the arrow keys to browse the grid, Home or End to jump to either end, or Up from the first row to return to Search. Enter opens the focused widget or a single result from Search. |
| Layout library | Press Enter to search a directory or review a focused layout. **Choose another** returns to that layout if it’s still listed. On the last page, focus returns to **Previous**. |
| Row and widget dialogs | A new row opens on the column count. Text opens on its title. Escape returns to the launcher unless there are edits to review. |
| Command palette | Open it from the block editor. A Page Builder dialog keeps its own shortcuts until you finish or cancel. In visual text, Ctrl or Command with K edits a link. |
| History | The current entry receives focus. Use Tab to explore other snapshots. At either end of the toolbar history, focus moves from the disabled command to its available counterpart. |
| A widget or row move handle | Up and Down move the item and report its position. Focus follows the handle and keeps it in view. Use the arrows without modifier keys. Open a widget’s move dialog to choose another row, column or position. |
| A column divider | Left and Right move the divider by one percentage point. Hold Shift for five points. Home and End select the available limits. Direction follows the interface language. |
| A text widget’s visual field | Ctrl or Command with B, I or K applies bold, italic or a link. Use HTML for complex source markup. |
| Row and widget labels | Enter moves to the next available control in the dialog. |
| Widget content | Ctrl or Command with Enter applies the active widget when its form is ready. You can use a nested builder or icon picker without applying the surrounding widget. |
| Layout outside a text field | Ctrl or Command with Z undoes and Shift with the same keys redoes. Gutenberg handles its own document shortcuts. The layout toolbar also offers dedicated buttons. |
| Row or widget actions | Press Shift+F10 on the item, or Down or Up on its menu button to open the first or last action. Press a letter to cycle through matching actions. Home and End jump to the first and last actions. Escape returns to the menu button. |

The layout history stores up to 80 snapshots, including the original. Restoring an earlier snapshot creates an undoable change. History belongs to the open editing session.

In Gutenberg, each widget change you apply in a Layout block gets its own WordPress Undo step. Moving to the next widget applies the current edit. If you cancel the second widget, the first change stays in place. A quick series of arrow keys on one column divider counts as one resize.

WordPress limits the Media Library to accounts that can upload files. If you lack that permission, use the URL field in an Image, Audio or Video widget. You can still edit captions, alternative text and background fallbacks. Editing another field leaves the selected attachment in place.

## Preview, conversion and recovery

Live Editor opens across the window. On a computer the controls stay beside the preview. On a phone they sit above it and the preview starts in Mobile view. Use **Toggle editing panel** to see more of the page at any time.

When a block theme uses its standard content width, Live Editor applies that width to the page layout. Full-width templates, explicitly aligned Layout blocks and nested editors keep their own sizing. Use WordPress preview to check the complete theme, including the header, navigation and footer.

Live Editor has Desktop, Tablet and Mobile views. **Fit preview to window** scales the selected viewport to the available space. Switch it off to inspect the page at actual size. In a Gutenberg block, the canvas controls responsive breakpoints and the theme controls the content width. A narrow column on a desktop page can still show two widgets side by side.

Hover over a widget or focus it with the keyboard to find its counterpart in the other pane. Select a widget in the preview to edit it. The preview runs in a sandbox. Check video playback, map interaction, third-party scripts, links and submitted forms on a normal WordPress preview. Older previews cannot replace newer edits.

In Live Editor, press Enter or Space on a widget in the preview to edit it. Applying a change or canceling returns keyboard focus to that widget. If you move to another widget or a toolbar button while the preview updates, the editor keeps your newer selection.

**Export layout** saves the layout as JSON. The import dialog accepts local JSON files up to 16 MiB and has a clipboard field. Choosing a layout file sends it to your WordPress site for validation by the installed widget providers. Check the preview and insertion position before applying. Cancelling the review leaves the page unchanged.

A copy can contain widget settings and private content. Treat it as site data. Browsing an online layout directory requires a separate choice by the current user. **Disable online layouts** stops browsing immediately. If WordPress can’t save that preference, retry the command. The editor waits for you to request more results.

Some online directories provide categories and niches. Choose a category and check any niches you need. The list shows layouts on the current page that match all your choices. These filters work locally. **Choose another** retains them while you review a layout. A new search or page starts with all its results visible.

The **Recent** widget group remembers up to eight widget types on this browser for the current account and site. It stores only the class names. Classic and Gutenberg share this list.

Use **Copy** on a widget, column or row and **Paste** in the destination editor. An in-tab copy can be used on another page of the same WordPress site for up to an hour, subject to browser storage availability. **Clear saved copy** clears that copy. It leaves the device clipboard and the previous version’s clipboard alone. You can review a Page Builder 2 copy when the browser still holds it. Reading the device clipboard requires an explicit click. If the browser denies access, paste the JSON into the text field and review it there.

For WordPress shortcuts that copy, cut, move, duplicate or remove a whole block, focus the Layout block itself or select it in List View. While a Page Builder button has focus, these commands and Paste leave the surrounding blocks untouched. Enter still activates the button. Text fields keep their usual shortcuts.

WordPress’s **Copy** and **Cut** commands preserve the order of older widgets stored under mixed names and numbers. The keyboard shortcuts also work when List View has focus on a hidden Layout or Group. If two old Layouts share the same settings and ID but display their widgets in different orders, use **Copy layout** or the block’s keyboard shortcut. The WordPress options menu can’t tell those two copies apart.

Page Builder accepts clipboard items up to 16 MiB, including the settings and information needed to paste them. If a copy is too large, the previous copy stays available. Try copying individual rows or widgets.

Check who can see a copy before pasting it. A copied widget keeps its own visibility settings. Its parent row might have additional rules, such as limiting a walk to signed-in members. Page Builder’s **Copy** actions ask first if the item would lose a rule. **Cancel** leaves both the device clipboard and the copy in this tab unchanged. When using WordPress’s native block commands or exporting a file, check inherited rules separately.

When you import a layout, **Insert before** and **Insert after** add its rows and keep the current layout’s own settings. Choose **Replace** to bring over the entire document, including settings an extension stores separately from the rows. Review the preview and confirm the replacement first.

**Convert to Layout block** takes effect when the classic post form is saved. Inside a Layout block, **Convert to WordPress blocks** produces a Group with Columns and their content. Download a backup first and review the result before saving. When core blocks cannot represent a widget’s settings, visibility, language or custom fields, the editor keeps that content in an editable SiteOrigin block. Some visual choices have no exact core equivalent. Undo remains available in Gutenberg. Updates to portable page content are generated by the server when saving.

If current WordPress blocks coexist with an older classic layout, use **View recovery options** to recover the older layout in a separate draft. Opening that link leaves the current document alone.

For WordPress Image widgets, the conversion dialog checks the Media Library for each attachment. It uses the selected image size and keeps the alternative text, tooltip, caption and link. A thumbnail linked to its media file still opens the full image. A missing size or custom crop keeps the image widget editable in a Layout. The synchronous Gutenberg transform and `asGroup` also keep attachment widgets when the image details are unavailable.

A SiteOrigin Image widget can store an attachment and a separate fallback URL. Conversion keeps both in a Widgets Bundle block when available or in a Layout. The widget can then continue to use the fallback if the attachment becomes unavailable.

Text widgets with automatic paragraphs keep their line breaks when converted, including lines with emphasis and links. Manually formatted text can use a Custom HTML block to keep literal newlines. If converting richer markup would lose automatic formatting, the original Text widget stays in a Layout.

You can transform a WordPress Shortcode block into a SiteOrigin Layout and back. Some older pages stored widget settings in a hidden field inside a shortcode or in a Visual Composer shortcode attribute. Those widgets stay in editable Layout blocks so converting the page won’t publish their settings as text. Ordinary shortcodes return to native Shortcode blocks.

Simple widget titles keep the heading level and CSS classes from Page Builder’s **Title markup** setting. Text widget titles also retain their heading color. A custom title with additional markup, such as a nested span, stays with the widget. Core blocks can also preserve a simple button’s link settings. Headings inside the body with their own styling, linked headlines, buttons with icons, responsive styles and custom widget fields may need a Widgets Bundle or Layout block.

Conversion uses the block types available in the current editor. It needs Group, Columns and Column. If a widget would create a disabled block, the widget stays in a Layout. If the site also disallows the replacement Layout, the original block stays intact.

Conversion keeps the layout’s anchor, alignment, CSS class and supported block metadata. A document with extra settings from an extension stays in its Layout block. This also applies when the destination cannot represent an attribute named by a block binding. An affected nested layout stays editable inside its Layout Builder widget.

Gutenberg shows the row label as the Columns block name in versions with a Rename command in List View. The block’s metadata also carries the row color label and ratio preset so Page Builder can restore them on a return trip. Older editors preserve these settings even where they lack controls to change them. If the Columns block cannot store the settings, the row stays editable as a Layout block.

If a Premium rule limits readers by account, role or date, Page Builder keeps the layout dynamic. The conversion command is unavailable for a restricted Layout, a child of a restricted Group or a layout containing restricted widgets. WordPress may still let you wrap the existing Layout in a Group. Device visibility and animation settings alone allow conversion.

Hiding an entire Layout or one of its parent Groups in WordPress also pauses conversion. Save the post to remove the hidden layout’s readable copy. Show it and save again to restore that copy from your widgets. Hiding the block only on selected devices leaves it available for conversion and search analysis.

Moving content out of a restricted row, column or Layout can change who sees it. Page Builder asks before a move or a copy to another Layout removes an inherited rule. This also applies to dragging a widget and to merging columns. Cancel to review the destination or keep the original placement. Equivalent rules in the destination do not require confirmation. When using the clipboard or JSON files, check the destination yourself because those copies can come from another site.

The generated public HTML and SEO analysis omit a Layout when the Layout or one of its parent Groups restricts the audience. Its settings and editable content remain in the block data. When a rule applies to an individual row, column or widget, the server projects the public portions for analysis. Use WordPress access controls for confidential content.

When a post includes a Layout inside a synced pattern, Page Builder’s editor analysis follows each visible use of that pattern. A supported core paragraph or heading override changes the text analyzed for that instance. Editing the surrounding post leaves the original pattern intact.

The classic post editor saves a private recovery copy after applied changes. It waits for five quiet seconds and schedules a save at least every 30 seconds during continuous editing. A copy can expire after 24 hours or earlier if the host clears temporary data. The editor offers restore, download and discard controls, and warns about a newer saved page. It never silently restores or publishes a copy. Gutenberg, the Customizer, sidebars and nested fields use their host’s save mechanisms. If the layout cannot be read safely, download the original data before trying to repair it.

If you lose your connection, keep the tab open. Cancel the offline save warning and choose **Download edited layout** to keep a file with the applied changes on this device. The warning also appears in Live Editor. If your WordPress site remains reachable over a local network, you can try saving anyway.

When the browser reconnects, Page Builder checks the private recovery copy before resuming interrupted saves. Choose **Check again** if the warning remains. If another version is present, **Download copy** saves the server version and **Download edited layout** saves the current layout. Keep both files before deciding which to use. Open **Layouts** in a separate draft to import a file and review any inherited visibility settings before publishing.

The block editor uses WordPress’s browser backup. If WordPress offers a backup after a reload, choose **View the backup** and **Restore** to bring those edits back. Older versions offer **Restore the backup** directly. Review the restored page and save it to update the copy on the site.

WordPress 7.2 can mark an untouched Layout as removed and added when it compares a browser backup with the page on the site. The browser adds line breaks around the portable HTML. To inspect the backup without those markers, turn off **Show changes** before deciding whether to restore it. Check any actual text, layout and visibility changes before saving.

If WordPress asks you to sign in again, use the same account that opened the page. If someone else signs in to the same browser, keep this tab open and sign back in to the original account in a separate tab. The Classic editor pauses layout saves and recovery writes when WordPress reports the account change. Wait for the warning to clear, then save the page.

When the same account opens a saved Layout in two block editor tabs, WordPress can let both tabs edit it. If the page changes in one tab, saving the older copy may show a conflict. Keep that tab open and choose **Download edited layout** for each Layout you changed. Copy any edits to other blocks separately. Open the latest page in another tab, then use **Layouts and import** → **Import file** and **Insert after** to compare the two layouts. Remove duplicate rows, check visibility settings and review the result before saving.

If another editor has moved rows since your session closed, choose **Download copy** before restoring. The file keeps the order of the rows and nested widgets from your session and can be imported into a separate draft. Restoring replaces the open layout. Use **Undo** to return to the newer layout before saving.

## Embed a layout

Use the registered WordPress `so-panels-admin` script and associated styles. The browser API is `window.SiteOriginPanels`. Wait for the `siteorigin.panels.ready` action or load the integration after the editor script.

A controlled React field uses the parent form’s state. Pass the stored value back after every change.

```jsx
function Section({ value, onChange }) {
	const { LayoutField } = window.SiteOriginPanels
	return <LayoutField value={value} onChange={onChange} />
}
```

`LayoutField` returns JSON text when given a string, and an object when given an object. For a new nested field, pass an empty string or omit the value. `Builder` always returns a layout object. Its `value` can be a stored layout object or a JSON string.

Use the optional `builderType` prop on either component to scope style controls to a particular field. A Layout Builder widget uses `layout_widget`. A Layout Slider frame uses `layout_slider_builder`. Opening the parent widget’s styles restores the surrounding editor’s context.

Older records can have named rows or gaps in the keys of saved cells and widgets. WordPress supplies the original order to the Page Builder editors. Custom hosts can pass the result of `SiteOrigin\Panels\Layout::order($data)` in the optional `layoutOrder` prop or as escaped JSON in `data-so-order`. Use `SiteOriginPanels.readStored(value, layoutOrder)` for an existing record. A new file or clipboard import goes through the stricter `read(value)` check so that missing positions cannot silently remove content.

Field and style edits retain existing keys. A set of consecutive integer keys in a different order becomes a list in the displayed order on its first edit. A structural change, such as moving a row, reindexes the records and updates their references. Exports contain consecutive lists so they can be imported on another site.

For the Site Editor, `siteoriginLayoutOrders` on an editable WordPress record belongs to that record alone. Template parts and synced patterns can reuse the same builder IDs as the page. The preview and analysis read the order from the closest matching record that WordPress already loaded. WordPress can load a synced pattern in view context. Page Builder supplies its order there only when raw content is present and the user can edit that pattern.

A non-React form can include a direct child textarea. Give each instance a unique name in the form. Populate its initial value with escaped JSON from the server.

```html
<div data-so-builder data-so-nested>
	<textarea name="section_layout" hidden disabled>{"grids":[],"grid_cells":[],"widgets":[]}</textarea>
</div>
```

The editor discovers these fields on load and after insertion. A changed layout enables the textarea and dispatches bubbling input and change events. An unchanged disabled textarea is absent from a form submission. The server should retain the existing value if the name is missing.

Set a field’s optional `supports` prop or put an escaped JSON object in `data-builder-supports` on the host to restrict editing controls. For instance, `{"addRow":false,"deleteRow":false}` hides the row insertion and removal controls. The PHP filter `siteorigin_panels_layout_builder_supports` receives an options array and the child layout as JSON. With this filter active, a standalone React field loads its own controls when it opens or a different repeater item replaces it. Local changes keep the same history. The component’s controls govern the editing experience. Apply the corresponding permissions again on the server when accepting writes.

Use `SiteOriginPanels.get(element)` for an existing host or `SiteOriginPanels.mount(element, { value, onChange })` to mount explicitly. The returned controller exposes `getData()`, `setData(layout)`, `undo()`, `redo()`, `displayAddRowDialog()`, `displayAddWidgetDialog()`, `displayAddPrebuiltDialog()`, `displayHistoryDialog()`, `displayLiveEditor()` and `remove()`. Getters return snapshots. Use `setData` to make a change. Older consumers can read `window.soPanelsBuilderView` on a classic post page or retrieve `builderView` from the host’s jQuery data. The adapter implements the data and event methods used by these integrations. It does not expose the old Backbone view tree.

Pass `'before'` or `'after'` as the second argument to `setData(layout, position)` to insert rows around the current document. Omitting the position or passing `'replace'` replaces the document. Each successful change creates one undo step. The older `controller.model.loadPanelsData(layout, position)` uses the same path. In Classic, `controller.currentData` returns a layout snapshot, an empty string for a new layout or `undefined` if loading failed.

`read(layout)` validates imported data and creates an editor model. For an existing document with named or sparse keys, use `readStored(layout, order)` with the order supplied by WordPress in `data-so-order` or the corresponding `SiteOriginPanelsConfig.layoutOrders` entry’s `order` property. `write(model)` reconstructs the saved structure.

`asGroup(model, blockAttributes)` creates a Gutenberg Group for an eligible layout. Pass the original block attributes to retain its settings and check the returned block name. The result stays a SiteOrigin Layout block when it needs to preserve audience rules, document extensions or unsupported bindings. `fromBlocks(blocks)` also returns a SiteOrigin Layout block. These conversions require WordPress’s registered block types. `analysis(markup)` replaces known Layout blocks with public analysis content and omits restricted groups containing those blocks.

## Extend the editor

Use `wp.hooks` with your own namespace. Every action and filter in the following tables has the prefix `siteorigin.panels.`.

A failed control in an extension leaves the surrounding editor and its history available. Subscribe to `extensionError` to receive the exception and the hook name. If `beforeApplyWidget` throws, the widget stays open for correction and the change is withheld. If `convertWidget` throws, the original widget stays editable in a Layout block.

| Filter | Initial value and arguments |
| --- | --- |
| `styleFields` | Field definitions and `{ type, style, widgetClass, cellIndex, builderType }`. The scope is `row`, `cell` or `widget`. A column has a zero-based `cellIndex`. Return a new field map. |
| `styleControl` | `null` and `{ spec, name, label, style, value, onChange, onChangeStyle, context }`. Return a React control or keep the provided value. Use `onChange(value)` for a single field. To change related fields together, pass the complete next style to `onChangeStyle({ ...style, image, image_size })`. |
| `documentVisibilityRules` | An array of active visibility settings and `{ postId }`. Append the document’s rules when an editor checks a copy or move. Nested fields inherit the result. Hosts without a post ID skip this filter. |
| `libraryActions` | `null` and `{ layout, onImport, losesInheritedVisibility }`. The layout is a detached, portable copy. Return React controls. Pass the chosen layout to `onImport` for insertion through normal history. |
| `menuActions` | An action list and `{ context, subject, element, getTransfer, losesInheritedVisibility }`. An entry has `label` and `run` with optional `priority` and `confirm`. If a layout changes, open its menu again to get current commands. Page Builder ignores delayed built-in actions and model writes from an earlier version of the layout. |
| `beforeApplyWidget` | The proposed widget, original widget and a Boolean for new widgets. Return a widget containing `info` and `instance`. |
| `widgetVisible` | A Boolean initially set to `true`, the widget class and a copy of its registry entry. Return `false` to hide a widget in the picker and contextual shortcuts for this screen. Existing cards, imports and saved widget settings are unaffected. |
| `convertWidget` | `null`, normalized class name, instance and widget metadata. Return a nonempty array of Gutenberg blocks only if the conversion retains the required data. |

| Action | Arguments |
| --- | --- |
| `ready` | Browser API |
| `mounted` and `unmounted` | Host element and, on mount, controller |
| `fieldChanged` | Host element and layout after an embedded form update |
| `changed` | Applied layout and `{ kind, label }` |
| `builderRendered`, `builderResize` and `loadPanelsData` | Controller |
| `loadPanelsDataFailed` | Loading error and controller |
| `rowAdded` and `widgetAdded` | Mounted view and controller |
| `beforeUserAddsWidget` | Controller before an insertion |
| `afterUserAddsWidget` | Widget model and controller after the new card mounts |
| `widgetSortableMove` | Controller after the move |
| `addDialog`, `openDialog` and `closeDialog` | Dialog view and controller |
| `setupStyleFields` and `styleFieldsUnmounted` | Style pane view and builder controller |
| `contentChange` | Snapshot of the applied layout and controller |
| `refreshPanelsData` | Layout, change description and controller |
| `extensionError` | Error and name of a failed extension event |
| `widgetMounted` | Form element, widget class and initial instance |
| `widgetWillUnmount` | Form element and widget class |
| `contextualMenuAction` | Action context, model, builder and `getTransfer` in a single event object |
| `analysisUpdated` | A notification to read updated analysis content |
| `analysisError` and `editorError` | The error reported by that integration |

For existing PHP fields, register the field type through the style field filters and return the control from `siteorigin_panels_style_field_{type}`. Use the supplied input name, such as `style[marker]`. A toggle's children use flat names, such as `style[guide_marker]`. A companion input can append a suffix to that key, for example `style[guide_marker_detail]`. A React control supplied through `styleControl` takes precedence. The media picker handles older Premium video controls.

Enqueue provider scripts with WordPress. The editor removes inline scripts from returned form markup. Once the controls are mounted the editor sends `setup_style_fields` through jQuery on the document. The view exposes `el`, `$el`, `section`, `widgetClass`, `cellIndex`, `builderType`, `getValues()` and the current builder. Check `view.isReact` to avoid attaching a legacy control twice when a React filter already supplies it. Scope selectors to this view and trigger `change` when updating an input programmatically. Release external UI in `styleFieldsUnmounted`. Filtering settings keeps the same form mounted. Resetting styles creates a fresh form.

The compatibility event interface accepts `on`, `once`, `off` and `trigger` on a controller or on `SiteOriginPanels.events`. Use lower-case names with underscores, such as `widget_added`. Local listeners receive the same arguments as the actions above without the trailing controller. For a widget, `view.el` and `view.cell` track the current placement. `view.model.get('values')` returns a snapshot. Call `view.model.set('values', instance)` to update through layout history. A retained view cannot write to a replacement widget.

Menu extensions can call `getTransfer()` to read a fresh snapshot of the selected layout, row, column or widget without touching the clipboard. The object has the same `{ siteorigin, version: 1, content }` shape as `SiteOriginPanels.decodeTransfer()`. The `siteorigin` values for builder and cell actions are `layout` and `column`.

Call `losesInheritedVisibility()` when a user chooses to save a selection outside its current location. This function is available on contextual menu events and both action filters above. A true result means a detached copy would lose an audience restriction. Prompt before saving that copy. The function reads current document and block rules without including them in the exported data.

On an explicit paste action, an integration can call `SiteOriginPanels.stageTransfer(text)` while the destination editor is closed. Validation happens before replacing the existing copy. The function throws for malformed, empty or oversized transfers. It returns `'tab'` when the copy is available for this account and site in the browser tab, or `'editor'` when it can only be kept in memory. It leaves the device clipboard and all layouts untouched. Open **Paste** in the destination editor to review and insert the copy.

The document-level jQuery events `before_panels_setup` and `panels_setup` supply the classic controller. `add_dialog` and `open_dialog` supply a mounted dialog with `el`, `$el`, `builder`, `closeDialog()` and local event methods. For instance, `dialog instanceof SiteOriginPanels.dialog.widgets` identifies the widget picker.

When the post editor and nested forms initialize together, the post receives the first `panels_setup` after jQuery’s ready handlers have registered. For a contextual action, use `details.getTransfer()` to read its selection. Older scripts can still serialize a menu model through `panels.helpers.serialize`, put a copy into a temporary `new panels.model.builder()` and read `getPanelsData()`. The temporary model supports that copy workflow independently of the live document and its undo history.

### Earlier standalone forms

Page Builder recognizes a `form.siteorigin-panels-builder-form` with a `.siteorigin-panels-builder-container` and its own hidden `input[name="panels_data"]` directly inside the form. It reads the form’s `data-type`, `data-post-id` and `data-builder-supports`. The extension retains its save controls, permissions and nonce checks. An invalid layout stays available to download and its input is excluded from submission. Retain the stored value when the input is absent.

For additional panes, call `jQuery(element).soPanelsSetupBuilderWidget({ builderType, builderSupports })` on each container with an `input.panels-data`. The field can sit inside a wrapper. The pane ignores fields owned by nested builders and hidden repeater templates. Initialize live widget instances after WordPress has replaced the `__i__` placeholder. A second argument of `true` rebuilds the pane from its current input. To open a dialog, set `data-mode="dialog"` and include a button with class `siteorigin-panels-display-builder`. Each pane has its own layout and history.

WordPress announces a numbered widget with `widget-added` and a refreshed form with `widget-updated`. Page Builder checks the panes in that widget. Repeating an event for the same input keeps the current editor and undo history. Replacing the input in an existing pane starts a new history with the replacement layout and keeps the pane’s explicit controls.

Read `jQuery(input).data('builder')` immediately after setup to get the controller. Check `controller.model.loadFailed` before editing or submitting. On a failed initial load, `controller.getData()` returns `null` and the input stays disabled. For serializers, `controller.model.getPanelsData()` returns a fresh copy of the original object or array if it could be decoded, or `null` otherwise. The old `trustedData` flag only indicates that the input could be read. It does not establish that the layout is valid or safe to render. Keep the original stored value when a disabled field is absent from a submission.

### PHP widget forms

Page Builder still calls `sidebar_admin_setup` for widgets that use it to load their controls. It runs once in the page editor, after the Page Builder enqueue action, unless another provider already ran it. WordPress handles setup on the Widgets screen and in the Customizer. A widget using both actions should enqueue the same script handle and avoid attaching its inline settings twice.

Enqueue form scripts separately on `siteorigin_panel_enqueue_admin_scripts`. Scripts and inline event handlers in widget responses do not run. Initialize fields on `widgetMounted` or the local jQuery `panelsopen` event. Remove listeners and release editors on `widgetWillUnmount`, `panelsdone` or `panelsclose` while the element is still mounted. A teardown event can mean cancellation, so it should never save an instance.

For a full WordPress widget form, Page Builder triggers `widget-added` on the document with the jQuery widget wrapper. Its `.widget-inside` contains `.widget-content` and the numbered identity fields. A successful application of new or changed settings also triggers `widget-updated` before the dialog closes. Saving a draft or publishing remains a separate step. A native editor that loads only extra fields from PHP does not announce an additional WordPress widget.

When an author applies a widget, `jQuery(document)` receives `close_dialog_validation` before the WordPress widget update. A listener receives the event, a detached copy of the instance, the widget class, the input number or editor ID, the dialog view and an abort signal. Use `view.el` to find the mounted form. Mark an invalid field with `aria-invalid="true"` and return `false` or call `event.preventDefault()` to keep the dialog open. The editor also accepts a promise as the final result of `triggerHandler`. Cancel any pending external work when the signal aborts. Use `beforeApplyWidget` to change the proposed data after validation.

With Widgets Bundle 2.0, Page Builder waits for field updates registered through `window.sowbForms.registerFieldFlusher` before validation. The callback receives the field and an options object. A delayed callback can check `options.signal.aborted` before sending an edit. **Stop waiting** cancels the request and leaves the form open. A failed update keeps the text in the dialog for correction.

Use the names generated by `WP_Widget::get_field_name`. If a script changes a value, trigger `change` on its input. A sortable list can trigger `sortupdate` on its container. Removing the final visible `key[]` input clears the list. Disabled and undisplayed fields are retained when possible. Test changes and cancellation on a saved and reopened draft, including the last item of each repeater.

In Jetpack Social Icons, use the drag handle or focus an account URL and press Alt with the up or down arrow key to move it. Use Enter or Space on Remove to delete the link. Focus moves to the next available account or the Add an icon button.

If the provider registers its form only in wp-admin, add the registered widget class to `siteorigin_panels_admin_widget_forms`. Those forms load through the checked admin AJAX endpoint. Other complete widget forms continue through REST unless an integration such as Widget Options requires admin requests for all widgets.

To add a setting to a native widget such as Text, register `in_widget_form` and handle `widget_update_callback` for that widget. Use the current instance and the names returned by `get_field_name()`. Keep your existing validation and permission checks. Page Builder requests only the extra fields when that widget opens. Every populated form loads fresh.

For the same unchanged instance, the editor remembers a blank response for up to 30 seconds. It forgets the result on a document switch, a field change or a tab visibility change. If your plugin changes form conditions without a browser event, call `wp.hooks.doAction( 'siteorigin.panels.invalidateWidgetForms' )` before reopening the widget.

## Check changes

Run `npm run check`, `npm test` and `npm run build`. The browser suite requires a disposable English WordPress installation with an administrator and Playwright Chromium. Supply `WP_BASE_URL`, `WP_USER` and `WP_PASSWORD` through the local environment. Set `WP_ALLOW_WRITES=1` only for a test site. Run `npm run test:editor` for page workflows and `npm run test:browser` for the complete browser suite. Tests create drafts and may change the test account’s editor preferences.

[Compatibility checks](editor-history.md) cover dedicated integrations, required fixtures and the earlier changes behind these behaviors. The [workflow comparison](editor-parity.md) links each area to its regression tests and describes the differences in previews, state and extension support.
