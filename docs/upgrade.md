# Upgrading and reversing an upgrade

Work on a copy of the site with local mail delivery and scheduled integrations disabled. Keep a tested database backup, uploads, the active theme and the exact previous plugin packages together. On multisite, run checks separately for each site using `--url`. Use an administrator account in place of `operator` below.

## Checking widget areas after reactivation

On sites with a classic theme, check your footer, header, sidebars and **Appearance → Widgets → Inactive Widgets**. Opening Widgets while a plugin is disabled can remove its widget positions in WordPress, even if you leave without pressing Save. The settings may still be intact.

Page Builder 3 remembers which areas contained its widgets when you disable it on an individual site. Turning off **Offer the original Page Builder widgets** in Settings affects only that family. Widgets Bundle 2 and Premium 2 use the same record for their own widgets. Restore the plugins and any required add-ons before checking the public page. A widget originally in Inactive Widgets returns there. A dynamic widget still needs its provider to display.

Recovery runs once for each returning type. It compares the theme, the surviving widgets in order and the saved settings for each missing widget. A changed area, a moved widget or an edited instance stays as you left it. You can edit a neighboring paragraph or resave the same order. Page Builder stores IDs and a checksum in a site option excluded from autoloading. It does not keep a second copy of the widget text.

On multisite, a network deactivation checks the network's live sites in batches of 100. A plugin that is still active on an individual site keeps running there. Allow extra time for a large network. After reactivation, visit each affected site so WordPress loads its own theme and widget settings. The first visit can be a public page or the Widgets screen. A small list of pending widget types loads with that site's options until recovery finishes.

On a newly provisioned site, open **Appearance → Widgets** with all providers active before the first plugin change. WordPress can rearrange the default blocks on the very first visit. Recovery treats that change like an edit and leaves the new order in place.

For a placement lost before the upgrade or a provider disabled by removing its files, review each site manually. Look in **Inactive Widgets** before creating a replacement. Move the existing widget back to its intended area, then verify its public output and any display rules. Compare with the backup if the original is missing.

## Editing with another author

WordPress lets one editor take over an open page. When that happens, leave the new editor’s changes in place and agree on who should continue before taking control back. Reopen the latest page before applying a recovered copy.

If takeover happens during Gutenberg widget validation, the WordPress revision can predate the final widget changes. Download the edited layout from the takeover dialog before leaving. Review it in a separate draft. Check its visibility rules before importing it elsewhere.

Classic and Live Editor submissions check the active WordPress lock and the saved layout version. A late save can return a conflict even when the browser still shows an editable form. Recovery copies stay with the user who made them. Expired locks allow editing again.

On WordPress 5.9 and 6.0, the original author’s REST autosave could replace a draft after a takeover. For a locked Page Builder document, Page Builder asks the WordPress autosave controller to create the author’s revision instead. Later core releases handle this in [the autosave controller](https://core.trac.wordpress.org/changeset/54130).

## Restoring an older Layout in Gutenberg

Open Revisions on a staging page that used to have a Layout and now has ordinary blocks. Select an older version, check both sides of the comparison and verify the order of rows and nested widgets. Restore it, reload the page and check the front end. Use Undo if you need to return to the newer content.

Older layouts sometimes use names or gaps in their row and widget numbers. Page Builder accepts the previous order when WordPress submits the exact content of a saved revision of this page. Each widget still goes through the installed plugin’s update rules. A partial copy, an autosave or a revision of another page cannot establish that order.

## Rehearse an upgrade

1. Before switching plugins, save screenshots and a list of representative page IDs. Include classic layouts, Gutenberg pages, mixed pages, nested builders, translated pages and saved patterns. Check mobile, desktop and any theme breakpoints.
2. Finish any edits and close open editor tabs. If you use all three plugins, update Page Builder first, then Widgets Bundle and Premium. Wait until the updates finish before resuming edits. After each update, reload the unchanged originals, review browser and PHP errors, and compare images, links, headings, structured data and overflow. Opening a page does not require a content conversion.
3. In **Tools → Page Builder**, review a page by ID, then create a draft. The **Convert layout** action on the post list opens the same screen. Exercise two edits in both editors and reopen the draft after each save. Check unaffected widgets and inspect changes to reusable layouts separately.
4. Deactivate the plugins on the copy and check actual visitor output. Reactivate them before editing. Legacy self-closing Layout blocks have no portable HTML until they are saved with a readable copy. Check warnings for forms, live queries, unavailable widgets and widgets that have no static equivalent.

Updating Page Builder first reduces the risk of losing extension settings if someone saves during the update. In the staged upgrade tests, Page Builder 2.39 dropped an unfamiliar layout property on a Classic save and a saved Layout block ID on a Gutenberg save. The same edits in Page Builder 3 kept both values. If someone saved in an older editor, compare the saved settings against your backup even if the page looks unchanged.

On a block theme, include a template and a template part that have never been customized. Edit a neighboring paragraph, save, reopen and compare the widget settings. Include a named pattern with a Layout if the theme provides one. The Site Editor may expand patterns, attach metadata and translate text on the first read. Page Builder consults the active theme and WordPress pattern registry only to recover JSON object shapes for matching layouts. Check customizations separately after saving.

If the conversion screen reports that the page changed, reopen the latest page and review it again. A widget extension can save a newer edit while preparing the conversion. On a network, make sure any integration that visits another site returns to the original site before its callback finishes. A review belongs to the site, page and account that opened it.

### Compare saved data before and after an update

On staging, keep [upgrade-snapshot.php](../tools/upgrade-snapshot.php) from the source checkout outside the web root. The release ZIP omits this developer tool. Use the same script, site, administrator and IDs both times. Include the IDs of linked patterns, Mirror Widgets and selected attachments as well as the pages that use them. Finish edits first.

```sh
umask 077
wp eval-file /path/to/upgrade-snapshot.php 12 13 15 --user=operator > before.json
# Update the plugins on this staging copy, then run the same comparison.
wp eval-file /path/to/upgrade-snapshot.php 12 13 15 --user=operator > after.json
diff -u before.json after.json
```

Keep the reports private and outside the web root. Check that both commands succeeded before comparing files. The script requires permission to edit each ID. Leave the plugins that register the selected post types active. For standard posts and pages you can add `--skip-plugins --skip-themes` to both commands. The script reads stored values without rendering a widget or evaluating a shortcode. WordPress and any active extensions still start up normally.

Investigate any changed digest before allowing edits. The report covers post content, selected post fields, term assignments, layouts, Premium settings on the post, SiteOrigin recovery copies, template and media metadata, site addresses, selected plugin options and widget areas. It checks duplicate layout rows too. WordPress may add a setting for a newly registered widget with no instances. Those registrations have a separate count and digest under `empty_widgets`. A populated widget that loses its settings also changes `widget_areas`.

Use `review_on_import` to plan a site move. Check these items against the source after an XML import.

| Hint | What to check |
| --- | --- |
| `gallery` | Open the gallery and compare the order and identity of its photos. |
| `post_link` | Follow links created with **Select Content** and check the destination, even if the number stayed the same. |
| `post_selection` | Compare manually selected and excluded posts, including the order shown by Post Loop and companion widgets. |
| `resized_file` | Open the linked image. An existing file with the same name can change the final address. |
| `synced_pattern` | Open each referenced pattern and check its content. An existing pattern on the destination can have the same ID. |

The script scans stored text, including examples and recovery copies. A hint can appear even when the live page is correct. It does not follow links, compare media files, check the rendered page or back up the database. Identifiers and addresses can change on import, so only compare reports taken on the same installation.

### Keep the old layout or preview the new styles

Open **Settings → Page Builder → Layout → SiteOrigin styles**. **Automatic (Classic)** keeps the flexbox layout on an upgrade. A fresh installation starts on **Automatic (Modern)** and uses CSS Grid. Page Builder 3, Widgets Bundle 2 and Premium 2 share this choice for the current site. It applies to both editors.

1. Open an existing page while signed in as an administrator. In the toolbar, open the site name and select **Preview Modern styles**. On a WooCommerce shop, use the first page of the catalog. The links in the settings screen preview the home page.
2. Use **Compare Classic** and **Compare Modern** to switch back and forth. Check column widths, custom gutters, wrapping at the tablet breakpoint, reversed rows on phones and any CSS supplied by the theme. **Exit preview** returns to the current styles. The preview lasts for that page view and leaves visitor pages alone.
3. To change the whole site, choose **Modern** in settings and save. Clear any full-page caches and check the site while signed out.
4. To restore the previous appearance, choose **Classic**, save and clear those caches again. No page conversion, edit or plugin downgrade is needed. **Automatic** returns to the default based on the site's upgrade history. An explicit choice survives subsequent upgrades.

Check background photos during the preview. **Classic** keeps the original crop for parallax images and lets the theme position a contained background. **Modern** centers contained images without tiling and crops parallax photos to fill the layer.

The old background opacity slider treated values 1 through 9 as tenths. A value of 5 displayed as 50%. Zero left ordinary background images fully visible but hid images in the newer parallax engine. **Classic** reproduces that behavior. **Modern** treats all values as percentages, so 5 displays as 5% and zero hides the image. The switch leaves every saved value intact.

The existing **Legacy layout** option selects the much older float renderer. Leave it at the site's previous value. Forcing floats overrides the choice of flexbox or CSS Grid. **Classic** keeps the old float spacing and mobile breakpoint. **Modern** applies the newer spacing, right-to-left order and row-specific collapse settings while keeping the floats.

Check narrow columns, long URLs and full-width backgrounds. Page Builder 3 lets a long word break inside the column in both modes. On themes that previously allowed text to extend outside a column, the row can become taller. To compare the old word wrapping, add the following rule to the theme’s Additional CSS on the test site. Remove the rule if long words overlap nearby text or cause sideways scrolling on a phone.

```css
.panel-layout {
	overflow-wrap: inherit;
}
```

WordPress sets a fixed width on some Image widget captions. **Classic** keeps the original sizing, including photos that extend past their column on wide screens. If a page scrolls sideways on a phone, compare **Modern**. Modern limits captions and Gallery widget images to the width of their column. Themes can still set their own maximum widths using `.wp-caption` and `.gallery-item img` rules.

When the window changes width, a full-width background can extend past the viewport on some right-to-left pages in Page Builder 2. The new renderer keeps that background inside the viewport in both modes. With JavaScript disabled, the background may also cover a different width.

Developers can query `siteorigin_panels_css_mode()` for `legacy` or `modern` and `siteorigin_panels_is_css_preview()` for a private preview. If you cache generated output, include the site ID and effective mode in the key and skip the cache in previews. The shared `siteorigin_css_mode` filter can set the normal display mode. A signed administrator preview takes precedence. These APIs change rendering only. Saved layout and block formats are independent of the styling choice.

### Check Image posts in Corp, North, Unwind and Vantage

These themes can move the first picture on each page of an Image post above the body. While Page Builder is active, the theme can still use an ordinary WordPress picture there. The pictures in live Layouts stay in their widgets.

When you save a changed Layout or refresh its readable copy, Page Builder adds “Open link” inside a picture-only link if the theme could move that picture away. This leaves a usable link when Page Builder is off. The heading, alt text and widget settings stay as authored. A theme change, a format change by itself or a plugin update leaves earlier copies alone.

On staging, check posts that mix Layouts with standalone Widgets Bundle blocks. Refresh the relevant copies in both plugins. Try each plugin alone and both together, then check the page with both off. Follow each picture link and check the first picture after every page break.

### Prepare Gallery posts before deactivating a plugin

Some Gallery templates look for a gallery shortcode in the raw post, before WordPress renders the blocks. With older saved content the template can mistake a widget setting for a featured gallery, even if its Group is hidden.

On staging, refresh existing Layout copies in Page Builder and review standalone widget copies in Widgets Bundle before deactivating either plugin. On a page using both, note the order in which you ran the two tools. To undo, restore the most recent change first. Check the public page while signed out in each plugin combination, including posts with a hidden Group and a separate native gallery.

New saves and explicit refreshes protect gallery settings inside the block comment. The editor still reads the original shortcode. Text widgets with an ordinary gallery on its own line can keep public images selected by ID. Galleries that depend on a custom handler, a query or a slider need their provider. Check captions and file links in the refreshed copy. No existing posts are scanned and rewritten on upgrade.

### Prepare Video posts in Corp, North, Unwind and Vantage

These themes look for a featured video before rendering the blocks. In Unwind, an address in an older Layout or widget can take the place of a native video, even when its Group is hidden. In all four themes, promoting a video can remove a matching address from a button or picture.

On staging, refresh the Layout copies in Page Builder and review any standalone widget copies in Widgets Bundle. If you need to undo both, reverse the most recent change first. Check the page signed out with both plugins off. Check the linked pictures and buttons, the player, and any native video alongside a hidden section. A first-row player can move into the article while the plugins are off.

New copies and explicit refreshes use equivalent URL encodings that the browser and editor understand. Widget settings keep the original address. An upgrade, a change of theme or format alone, or editing a neighboring paragraph leaves earlier copies alone. If the theme or format changes after your review, repeat the review before applying it.

On Vantage, check posts with a player inside a Layout and no standalone video URL. If the template finds no embeddable URL it can omit the whole article, including ordinary paragraphs. When Page Builder is active, it restores the main article for posts containing a Layout block. Before switching the plugins off, test the **Standard** post format on staging for any affected posts.

### Check a conversion draft

Page Builder keeps the original page in place when you request a separate draft. The copy starts as a draft owned by the current editor. It retains the original password. If you intend to publish a copy of a private page, choose **Private** in WordPress before publishing.

If a plugin changes the draft’s protection during conversion, Page Builder stops and asks WordPress to remove the incomplete draft. A retention policy can refuse that request. In that case, check the drafts for this post type on the same site. Leave the unfinished copy unpublished and follow your site’s retention policy. Retrying creates another draft.

### Review widgets that older versions skipped

Some early layouts use `info` for widget placement. Page Builder 2.39 displayed these widgets at page level but skipped them inside Layout Builder. Version 3 keeps the same visibility in Classic and Modern styles. Editing the page, making a copy or refreshing its portable HTML will not activate those hidden widgets.

For a page with a warning about hidden widgets, open **Tools → Page Builder**, select the page and choose **Restore hidden widgets in a new draft**. The draft keeps the source format. Preview it, check all the restored text, media and visibility settings, and decide which parts you want. You can discard the draft without changing the original. The option is available only when Page Builder can verify the layout and its saved blocks.

### Moving an existing block page into Classic

Choose **Use existing content** to keep an ordinary Gutenberg document in a WordPress Block widget. Dynamic blocks such as Latest Posts still load their results when a visitor opens the page. If the page already contains a SiteOrigin Layout block, edit it in Gutenberg. For a single Layout block, the conversion tools can create a separate Classic draft.

The readable HTML copy keeps saved text and media. For an unfiltered Latest Posts block it links to the public posts archive when available. Blog, Recent Posts and Post Carousel widgets keep their authored headings and can link to the same archive. A filtered list or an unavailable archive has no substitute link. New copies omit individual article titles and links because an article may be unpublished later.

Keep the layout to preserve live results. You can still refresh the readable copy or create an editable Layout block. Page Builder stops HTML-only conversion when it detects these live lists, even if a neighboring paragraph has static content. Activation leaves older copies alone. Review them before disabling plugins, especially if you have made any articles private.

A plugin block may save a placeholder or child blocks alongside its settings. You can still create an editable draft when the plugin is unavailable. Page Builder prevents HTML-only conversion if it cannot verify the block or if the block needs a live provider. The readable copy keeps the saved markup. Reactivate the provider to restore its live output.

Two SiteOrigin Premium blocks need a fresh public source inside a WordPress Block widget. A Mirror can change when its author edits another page. A WooCommerce product can go off sale or become private. When preparing the readable copy, Page Builder asks Premium for the current public Mirror content or a product link. The copy leaves out stored previews, prices, stock and cart controls. If the provider or public source is unavailable, that block contributes no HTML. The editable layout keeps the reference. Check the page with Premium active before refreshing copies, and review the saved copy again if the source changes.

Older Widgets Bundle blocks inside a WordPress Block widget sometimes have only settings. For supported widgets, Page Builder can rebuild readable content such as a button link from those fields. It keeps existing HTML and skips restricted content and previews. Refresh the Page Builder copy on a draft before disabling both plugins. Standalone widget blocks elsewhere on the page have a separate review in Widgets Bundle.

If a Block widget contains an unreadable JSON comment, such as settings with a trailing comma, the original widget still holds the source. The preview and public page skip the affected block and continue rendering its siblings. Repair the settings in the widget to restore that block. WordPress 5.9 could otherwise fail while rendering the entire page.

### Check older widget shortcodes before disabling plugins

Some pages use `[siteorigin_widget_vc]` from WPBakery or `[siteorigin_widget]` from an early Page Builder copy. These shortcodes can contain the entire widget form, including old service settings. Page Builder omits those settings from new readable copies and automatic excerpts. It keeps the editable source. An HTML-only conversion cannot reproduce the live widget.

Check the public page and a draft with the relevant plugins disabled on staging. A shortcode outside a refreshed copy can become ordinary text when every handler is off. Replace it with the intended public content before disabling the plugins on the live site. Treat layout exports, revisions and backups as private data.

For an older Contact Form, check the reCAPTCHA and Turnstile settings before editing the form. Widgets Bundle 2 can use a server-managed reCAPTCHA key through `siteorigin_widgets_contact_recaptcha_secret`. Premium 2 accepts a matching key pair in the Cloudflare Turnstile add-on settings. Rotate any secret that was public and verify the form after the change. Refreshing a readable copy leaves the original keys and backups intact.

### Importing layouts with extension settings

Classic keeps the same PHP arrays in `panels_data`. When an imported extension uses an empty object or a numbered object such as `{"0":"Coast"}`, the editor also records the positions of these objects in protected post meta `_so_panels_maps`. The record contains no widget values. WordPress revisions and the conversion backup keep it with the matching layout.

When moving these posts with a custom migration tool, include both fields. An older plugin or a direct database edit may change the array without updating its type information. Page Builder ignores any record that no longer matches the layout. If a previous editor already turned an object into a list before the upgrade, the original JSON export is the best source of that distinction.

### Moving a site with a WordPress XML export

Install Widgets Bundle 2 before importing pages with manual Post Loop selections. Include **every selected and excluded post** in the same file. Page Builder can then update matching public post and page numbers together, even when some keep their original number. The order stays the same. Test the result in both the editor and the published view.

If a selection is incomplete or ambiguous, the whole list can retain its old numbers. Check included and excluded posts together on staging. Re-select them if the destination already had a page with that number, or if a query also uses a parent or a specific page ID. Check taxonomy and author filters separately.

For an Author Box with a Recent Posts section, update all three plugins on the destination before importing. Enable the same add-ons as on the source for the fullest transfer. If the Author Box add-on is off, the matching versions of Premium and Widgets Bundle can still validate the built-in Recent Posts fields and follow confirmed post numbers in a Layout. Importing leaves the add-on off. Extra controls supplied by other extensions may require the original XML and an active provider.

After turning the add-on back on, check the article titles and destinations against the source site. An older installation can keep a number that points to an unrelated local article. Activating the add-on after an earlier import cannot reconstruct the mapping. Keep the export until these checks are complete.

Install Widgets Bundle 2 before importing if a Button or another built-in widget uses **Select Content**. Include the linked pages and posts in the same XML file. When WordPress assigns a new number to a newly imported public post or page, the widget can follow it. This works in Classic layouts, nested Layout Builders, Layout blocks and standalone widget blocks. The title, button label and any numbers typed into paragraphs stay as written.

Check the actual destination of each link on staging. An existing page, a custom post type, a restricted destination or an ambiguous match can keep its original number. Another page on this site may already use that number. Use **Select Content** again to choose the right destination.

Include **synced patterns** in the same XML as the pages that use them. When WordPress assigns a different number to a newly imported public pattern containing a Layout or widget block, new pages and parent patterns can follow it. The text and image overrides on each page stay in place.

At the end of **Tools → Import → WordPress**, look for a synced pattern warning. When an imported SiteOrigin pattern moved but its reference could not be updated, the report offers edit links for up to ten newly imported items. Keep the results open while you check them. This notice appears only in the WordPress importer screen.

Open the imported page in the block editor and check the pattern name and contents against the source. If the importer matched an existing page or pattern, the old number may still point to an unrelated design. Check native-only patterns, restricted or unsynced targets, incomplete imports and any patterns edited during the import by hand. Replace an incorrect reference with the intended pattern before publishing.

Include the attachments in the same XML import and select **Download and import file attachments**. WordPress may give each photo a different number on the destination site. Page Builder uses the numbers WordPress actually assigns when it imports or recognizes the files. This covers row, cell and widget backgrounds, core media and gallery widgets, nested Layout Builders and Image widgets. Install Widgets Bundle 2 before importing to include its other supported media fields and standalone widget blocks.

Check the imported pages on staging before publishing. A missing file, a skipped download or an import split across several XML files can leave a reference without a matching attachment. Page Builder leaves that number alone. If the destination already uses the number, select the correct file in the media library. Do the same for custom widget fields. The importer pass skips previously existing pages, layouts that need repair and content changed in the meantime. Importing the XML again will not repair an existing page.

Wait for the import to finish before opening a new page for editing. Photos can arrive after their pages even when their numbers stay the same. The final pass refreshes the affected block copies. If another editor takes the WordPress lock or saves during that pass, check the latest page manually and reselect any missing photos. Test a copy of the page with the plugins disabled as well.

When WordPress rewrites site addresses, a neighboring Image block can change twice, first to the new site and then to the final upload location. Page Builder checks both steps before updating its own fields. Check manually entered links to resized files, especially when a file with the same name was already present. The importer can leave a thumbnail link at its earlier filename. Page Builder does not rewrite those links in unrelated paragraphs.

Include the Premium visibility metadata in your export. Page Builder reads the incoming rule before creating a Layout block’s first saved copy. A restricted page keeps the editable layout and has an empty public copy for that block. On staging, check the full page as a guest and as an eligible member. Keep Premium active to enforce the page’s own display settings.

Keep the XML file until the destination site has been checked. During a [WordPress Importer](https://wordpress.org/plugins/wordpress-importer/) import, Page Builder accepts complete historical Layout blocks with named rows or gaps in their keys. Widget values go through the usual validation. This treatment is limited to a new imported document.

If an imported Layout block is incomplete, Page Builder keeps the page as a draft. A readable copy with missing settings also needs review. When the block boundaries are clear, Page Builder keeps the surrounding blocks and leaves an empty Layout in place of the damaged one. If the boundaries are missing, the draft can be completely empty. A deliberately blank Layout with no saved content needs no repair.

Open the draft as an administrator with import access and choose **Download the original block content** in the warning. The text file contains the block source received from the importer, including unaffected blocks. Use the original site or a repaired copy of the export to rebuild the missing content. Compare the entire draft before publishing. Keep the XML file for the metadata and in case the backup could not be saved.

### Find pages that might be blank with Page Builder off

Open **Tools → Page Builder → Check saved copies** as a site administrator. Each batch reads up to 20 candidate posts. The list includes individually editable patterns and templates. It skips revisions, trash, attachments, automatic drafts and posts you cannot edit. It does not inspect widget areas or follow references to a pattern, a query result or another page. Check those separately.

The report checks stored HTML without calling widgets or shortcodes. It treats blank spacing, line breaks and commented-out images as missing. Pages containing only an image or playable media can still have a readable copy. A copy can be stale even when HTML is present. A page with only a preview in the block attributes can be empty once Page Builder is off.

Check the captions and links in the WordPress Image and Gallery widgets. A refreshed copy keeps selected, public images in their saved order, including galleries set to shuffle. Attachments on private, password-protected or restricted posts can be left out. Direct audio and video files use browser controls. A hosted video such as Vimeo becomes a link. Check playback in a browser that supports the file format.

When Widgets Bundle is disabled, the Image widget keeps the selected title position and link. Its title is hidden by default. Direct video files use the first available source, including the earlier single-file setting. A change to the visibility of an attachment or its parent does not rewrite previously saved pages. Review affected pages and refresh their copies before disabling Page Builder.

On a mixed page, Page Builder refreshes only its own Layout blocks. The report also counts separate Widgets Bundle blocks, including blocks inside Groups, in `bundle_blocks`. With the companion tool active, administrators can choose **Review widget blocks** to check that page in Widgets Bundle. Check synced patterns on their own editing screens. When you use both tools on the same page, review the result after each change and undo the changes in reverse order.

| Report status | What to check |
| --- | --- |
| `media` | Saved HTML still references media with a restricted attachment or parent. Review the page and check its live display before changing plugins. |
| `missing` | At least one populated layout has no readable HTML. Try **Review page → Refresh the portable copy** on a draft. Dynamic widgets may have no static output. |
| `other` | The page already contains other HTML or text. Compare it before replacing anything. |
| `conditional` | Display rules may intentionally omit some or all of the content. Check anonymous and signed-in views. |
| `present` | A saved copy was found. Test the result on a copy of the site. |
| `empty` | An empty layout has no widgets to display. |
| `archived` | WordPress content is active. Recover the older layout separately if needed. |
| `invalid` | Inspect the source and revisions before attempting a change. |

Use the following read-only command to get the same report. It returns one record per editable document, including counts of layouts without HTML and layouts with conditions. The status highlights the first issue in a document. Repeat with the returned `next_after` value until it is zero. A batch may have no visible items when the current account cannot edit the matching posts.

```sh
wp siteorigin-panels copies --user=operator --format=json
wp siteorigin-panels copies --user=operator --after=127 --limit=30 --format=json
```

### Command line

```sh
wp siteorigin-panels inspect 12 13 15 --format=json --user=operator
wp siteorigin-panels convert 13 --to=block --user=operator
wp siteorigin-panels convert 13 --to=block --write --user=operator
wp siteorigin-panels convert 15 --to=builder --write --user=operator
```

Without `--write` the converter reports what it would do. With `--write` it creates a draft by default. Use `--in-place` only after reviewing the draft. Each in-place conversion that changes the page replaces its previous conversion backup. Restore is available while the page body, layout, password and Premium visibility rules match the converted version. If a later change prevents a restore, undo the other tool’s change first or review WordPress revisions. A batch can stop after saving earlier pages. Check the list of saved IDs before retrying.

If a plugin changes the reviewed content during a conversion, Page Builder stops the replacement or discards the changed draft. Check the page, the previous undo and any translation or formatting filters that run on save. Test again on a staging copy before retrying a batch.

| Target | Effect |
| --- | --- |
| `block` | Create a SiteOrigin Layout block with the widget data and a readable copy. |
| `builder` | Create a classic layout with Page Builder metadata. |
| `media` | Regenerate the readable copy in a separate draft for review after media restrictions change. Keep the original page and its editable widget data. |
| `refresh` | Update saved HTML in the existing format. On mixed pages, refresh the Layout blocks together while retaining their settings and surrounding blocks. |
| `portable` | Keep only static HTML. Warnings about missing equivalents can block this operation. |
| `recover` | Open an older secondary layout in a separate draft. |
| `nested` | Restore previously hidden Layout Builder widgets for review. Always creates a new draft when written. |
| `unplaced` | Collect widgets with broken row or column references in a review row inside each affected layout. Always creates a new draft when written. |
| `references` | Reconnect columns in a separate draft when every row size and column index agrees. Check row order and styles in the preview. |
| `reconstruct` | Rebuild rows from a recognizable historical or portable HTML copy in a separate draft. Check for missing widget settings and media. |
| `restore` | Restore the previous conversion on the original. Requires `--in-place`. |

If the rows and columns are intact but a widget has lost its position, open **Tools → Page Builder** and choose **Review unplaced widgets in a new draft**. Each affected layout gets one extra row called **Review widget positions**. Move those widgets into the right columns in the draft and compare its preview with a known good copy. The original stays unchanged. If Page Builder cannot keep every widget or preserve the visibility rules, recover an earlier revision or a backup.

Some exports lose the keys that connect columns to rows. **Reconnect columns in a new draft** uses the saved row sizes and column numbers. Check that the widgets still appear in the right order, with the right backgrounds and spacing. This option requires a complete set of columns. A repeated or missing column number prevents recovery.

On a mixed page, choose **Refresh the portable copies** to try a separate draft. Check the draft with the plugins off. Page Builder skips the entire refresh if it finds an incomplete layout, handwritten HTML inside a Layout block or a save filter that would rewrite the document. An empty copy can be intentional inside a Group with visibility rules.

A refresh also checks for missing widget output in copies previously saved by Page Builder 3. It stops when a widget section disappears or its visible content is replaced by blank spacing. If that happens, check that the original widget plugins are active and try again. This check cannot tell whether the text inside each section is complete. Visibility rules take priority and can intentionally remove content. Check the result while signed out before disabling a plugin.

Use the block editor to convert individual Layout blocks. A Gutenberg Group transform may simplify styles and interactive widgets, so review the result before publishing.

### When media visibility changes

If a photo or video becomes restricted after you save a page, **Check saved copies** can flag the previous HTML. The report checks WordPress image classes and compares selected Media Library files and registered sizes with the addresses in the HTML. It reads known widget fields without running widgets, shortcodes or a live query. The command line reports the number of affected layouts in `restricted_media`. Inspect external files, custom widget fields and rewritten CDN addresses separately.

Open **Review page → Review the updated media copy in a new draft**. Check the draft with the plugins switched off on staging. Page Builder keeps the attachment selection in the widget so you can replace it or change its visibility. The public page stays untouched. If even the regenerated HTML contains the restricted media, edit the affected widget directly. Review the live page too, as a static copy cannot control access to the media file.

Inside a WordPress Block widget, the new copy checks the selected Media Library item for Image, Audio, Video, File, Cover and Media & Text blocks. If a background photo becomes restricted, the copy keeps the headings, paragraphs and buttons inside the Cover. The same applies to text beside a restricted photo in Media & Text.

Galleries keep available photos in order. For older WordPress galleries saved as lists, the copy also preserves the original links and captions on each remaining item. Check broken lists, imported content with missing attachment IDs and links you added by hand.

### Visibility and deactivation

Follow the [draft review steps](#check-a-conversion-draft) for private pages and password-protected copies. Replace any password consisting only of the digit `0` before upgrading. WordPress can treat that value as empty. Page Builder withholds its layout in this case, but other routes may expose the saved text.

Check Post Loop templates, Post Content widgets, popup layouts and shop descriptions as a signed-out visitor. A Post Loop theme template receives whole post objects, so Page Builder omits an inaccessible entry before the theme runs. A block visibility rule cannot grant access to the document. Check the same page as a reader with permission and verify that it still appears.

If WooCommerce generates link previews, check a product search and a category with no description or image. They can inherit the shop’s manual excerpt and featured image. Page Builder leaves out restricted shop details on these cards. A category’s own description and thumbnail take precedence. An audience rule on an attachment still applies when the category selects it directly.

For translated pages the draft keeps the source language and starts separately from the original translations. Check the language and translation links before publishing. If the language changed after review, reopen the review. Converting in place keeps the original translation relationship. See [multilingual test coverage](translations.md#check-conversion-drafts).

Page Builder omits reader-specific and scheduled sections from shared HTML copies, generated excerpts and its search indexing output. A visibility rule on a Group covers the Layout and all other blocks inside it. Move a public introduction outside the Group if it should stay visible when Premium is inactive. Device-specific styling leaves the text available. A conditional section still exists in the editable data. Use WordPress permissions and appropriate content protection for private material. Display settings alone cannot provide access control.

When a `[toggle_visibility]` section crosses a Read More link or a page break, compare the archive, both pages and the manual excerpt while signed out. A link label written inside the section can reveal private text, so the archive uses the ordinary link label in that case. Place the break outside the section to keep custom public wording. Check again with a reader who has access.

Check Gutenberg’s **Hide** setting on the Layout and any Group around it. When a block is hidden everywhere, Page Builder omits its readable copy and header styles. The original settings remain editable. Hiding a block only at a particular screen width keeps its text in the copy.

On a page with a conditional section, inspect the public description and social cards in Yoast SEO, Rank Math, SEOPress or All in One SEO. A crawler can read text or image URLs from a saved block even if a visitor cannot see it. Supply plain text in each description field or write a public excerpt. Choose a public social or featured image. Page Builder checks the attachment and its parent, so moving that image to a private page can also remove it from the preview.

For these pages, Page Builder skips automatic summaries, content images and the generated structured data graphs supplied by Yoast, Rank Math and All in One SEO. If a rule restricts the whole document, Page Builder also withholds the chosen summaries and photos. These checks leave the saved settings untouched. Review search results after removing a restriction, and clear cached previews both on the site and with the sharing service.

If your front end reads posts through the WordPress REST API, allow for missing Yoast or All in One SEO fields on a page with hidden sections. Those fields may contain an older copy of the whole page. The dedicated Yoast endpoint retains the response status and returns empty HTML and JSON for that page. A permitted editor can still read the provider’s fields in edit context. Confirm the public front end handles missing metadata without reading the underlying layout settings.

Check the visibility of synced patterns on a public page, including a pattern that contains another pattern. The referenced pattern can have its own audience. With Page Builder active, a stored rule without an active visibility provider suppresses the reference. The enclosing page and its public siblings can still render. If every plugin enforcing the rule is deactivated, core cannot interpret the SiteOrigin settings. Remove the reference from public pages or restrict those pages first, then clear any shared page caches and verify the signed-out result.

On staging, check a signed-out visit, an allowed reader and a reader outside the intended role or schedule. Check each language separately. Inspect pages that predate the upgrade, including any saved copies in external caches, and refresh their portable copies before deactivating plugins. Pages with block-level visibility settings must retain the Layout block. A converted draft inherits document-level visibility rules. Handwritten content outside the layout and copies managed by other plugins need their own checks.

## Reinstalling Page Builder 2

The Page Builder 2 editor expects an empty dynamic block. It can flag the readable HTML written by 3 as invalid even though the front end renders. Prepare saved blocks **before** replacing 3 with 2. Skip this step for ordinary plugin deactivation. Deactivating Page Builder never starts a bulk rewrite.

Close all editors and pause writes on the staging copy. Keep the database backup. Review the proposed changes in **Tools → Page Builder → Page Builder 2 compatibility** for a post, or use the equivalent controls on the same screen with no post selected for block widget areas.

```sh
wp siteorigin-panels rollback --all --widgets --user=operator
wp siteorigin-panels rollback 23 47 --user=operator
wp siteorigin-panels rollback 23 47 --apply --user=operator
```

The first example checks the current site. The other two review and change only the listed IDs. Use `--widgets` for block widgets, including inactive areas. Use `--all --widgets --apply` only after reviewing the inventory. Every selected document is checked before writing. A concurrent change can stop the operation after earlier pages have been prepared. Read the log and review the affected pages before continuing.

Preparation removes only the matching preview inside a Layout block. The opening comment retains the document, extension attributes and preview. Private backups use `_so_before_rollback` on posts and `_so_before_rollback_widget_block` for widget areas. They are independent of the conversion backup. The command preserves surrounding blocks and skips revisions, auto-drafts and trash. It uses exact database comparisons and WordPress cache invalidation to avoid other plugins regenerating the HTML during the downgrade. Purge external full-page caches after a switch.

### Reversing preparation

Install Page Builder 3 again before restoring its readable copies. Restore changes in reverse order when both plugins share a page. For example, if you prepared Widgets Bundle first and Page Builder second, restore Page Builder first. An intervening edit stops restoration to protect newer work. Review the current page against its saved copy and revisions before making any manual changes.

```sh
wp siteorigin-panels rollback --all --widgets --restore --user=operator
wp siteorigin-panels rollback --all --widgets --restore --apply --user=operator
```

Reopen both editors, compare the original database content and metadata, then repeat the front-end checks. Reinstalling previous plugin packages alone cannot reverse a database migration or a content edit.

## Automated regression checks

Run `wp eval-file tests/rollback.php --user=operator` on a disposable local site. It creates and deletes a draft and temporarily replaces block widget settings. The browser tests require `WP_BASE_URL`, `WP_USER`, `WP_PASSWORD` and `WP_ALLOW_WRITES=1`. Restrict these to the staging copy.

For a network, run `WP_SECOND_SITE=3 wp eval-file tests/multisite.php --user=operator` from another blog as a super administrator. Choose two disposable sites with Page Builder active and no pending widget area restores. The test creates matching post IDs on both sites, a temporary editor on the first site and different site settings. It replaces and restores `widget_block` on both sites. It checks which site receives the post, revisions and widget area snapshots when a callback visits another site or changes accounts during conversion, downgrade or restore.

- `node --test tests/rollback.browser.mjs` checks the administration screen with a newly created mixed draft.
- On a local WooCommerce site with a published two-column Classic shop layout, run `WP_TEST_SHOP_PREVIEW=1 node --test --test-name-pattern="WooCommerce shop" tests/css-preview.browser.mjs`. Test plain and pretty permalinks. The comparison must keep the catalog URL and leave guest styles and saved content intact.
- `tests/upgrade.browser.mjs` uses `WP_UPGRADE_BLOCK_DRAFT` and `WP_UPGRADE_CLASSIC_DRAFT`. Use two conversion drafts created from equivalent release pages containing a Widgets Bundle button and other widgets.
- To check pre-Bundle widgets, add a photo to the local media library and run `wp eval-file tests/browser/legacy-drafts.php create --user=operator` with the original bundled widgets enabled. This creates two drafts with 29 instances. Export the two variable assignments it prints, upgrade the plugins and run `node --test tests/legacy.browser.mjs`. The test edits both drafts twice. Use `WP_LEGACY_CORE_SIZES=1` on a site without the Blog and Recent Posts widget image sizes. The same fixture also runs on a new installation with legacy widgets hidden.
- After preparing the Layout block and installing the previous releases, set `WP_RELEASE_BLOCK_DRAFT` and `WP_RELEASE_CLASSIC_DRAFT` to those same IDs. Run `node --test --test-name-pattern="Page Builder 2 can reopen" tests/rollback.browser.mjs` to check the old editors.
