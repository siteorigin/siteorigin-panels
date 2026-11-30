=== Page Builder by SiteOrigin ===
Tags: page builder, website builder, responsive design, drag and drop, visual editor
Requires at least: 5.9
Tested up to: 7.1
Requires PHP: 7.0.0
Stable tag: trunk
Build time: unbuilt
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl.html
Donate link: https://siteorigin.com/downloads/premium/
Contributors: gpriday, braam-genis, alexgso

Build responsive page layouts using the widgets you know and love using this simple drag and drop page builder.

== Description ==

SiteOrigin Page Builder is a powerful content creation interface, instantly recognizable, astonishingly different. SiteOrigin Page Builder makes it easy to create responsive column-based content using the widgets you know and love. Your content will accurately adapt to all mobile devices, ensuring your site is mobile-ready. Read more on [SiteOrigin](https://siteorigin.com/page-builder/).

We've created an intuitive interface that looks just like WordPress itself. It's easy to learn, so you'll be building beautiful, responsive content in no time.

[vimeo https://vimeo.com/114529361]

Page Builder works with standard WordPress widgets, so you'll always find the widget you need. We've created the [SiteOrigin Widgets Bundle](https://wordpress.org/plugins/so-widgets-bundle/) to give you all the most common widgets, and with a world of plugins out there, you'll always find the widget you need.

= Ready to Be Used Anywhere =

Choose your editor; Page Builder is ready to be used anywhere. Build in the traditional Page Builder interface or insert a Page Builder Layout into the Block Editor. Insert the SiteOrigin Layout Widget into sidebar and footer widget areas or use the SiteOrigin Layout Block in block-based widget areas.

= It Works With Your Theme =

Page Builder gives you complete freedom to choose any WordPress theme you like. It's not a commitment to a single theme or theme developer. The advantage is that you're free to change themes as often as you like. Your content will always come along with you.

We've also made some fantastic [free themes](https://siteorigin.com/theme/) that work well with Page Builder.

= No Coding Required =

Page Builder's simple drag and drop interface means you'll never need to write a single line of code. Page Builder generates all the highly efficient code for you.

= Live Editing =

Page Builder supports live editing. This tool lets you see your content and edit widgets in real time. It's the fastest way to adjust your content quickly and easily.

= History Browser =

This tool lets you roll forward and back through your changes. It gives you the freedom to experiment with different layouts and content without the fear of breaking your content.

= Row, Cell, and Widget Styles =

Row, cell, and widget styles give you all the control you need to make your content uniquely your own. Change attributes like paddings, background colors, and column spacing. You can also enter custom CSS and CSS classes if you need even finer-grained control.

= Focussed on Performance =

We've built a lightweight framework, focusing on small page sizes and fast load time. Page Builder is compatible with [Autoptimize](https://wordpress.org/plugins/autoptimize/) and all other major performance plugins.

= SEO Optimized =

Page Builder uses modern SEO best practices and seamlessly integrates with all major SEO plugins, including Yoast SEO and Rank Math.

= It's Free, and Always Will Be =

Page Builder is our commitment to the democratization of content creation. Like WordPress, Page Builder is, and always will be, free. We'll continue supporting and developing it for many years to come. It'll only get better from here.

= Accessibility Ready =

Page Builder is accessibility-ready. Tab through all form fields and settings, and make changes without a mouse.

= Actively Developed =

SiteOrigin has been creating magical tools for your WordPress website since 2011. Page Builder is actively developed with new features and exciting enhancements every month. Keep track on the [Page Builder GitHub repository](https://github.com/siteorigin/siteorigin-panels).

Read the [Page Builder developer docs](https://siteorigin.com/docs/page-builder/) if you'd like to develop for Page Builder.

== Documentation ==

[Documentation](https://siteorigin.com/page-builder/documentation/) is available on SiteOrigin.

== Support ==

Free support is available on the [SiteOrigin support forums](https://siteorigin.com/thread/).

== SiteOrigin Premium ==

[SiteOrigin Premium](https://siteorigin.com/downloads/premium/) enhances Page Builder by SiteOrigin, the SiteOrigin Widgets Bundle, and all SiteOrigin themes with a vast array of additional features and settings. Take your layouts to the next level with SiteOrigin Premium Addons.

SiteOrigin Premium includes access to our professional email support service, perfect for those times when you need fast and effective technical support. We're standing by to assist you in any way we can.

== Screenshots ==

1. The Page Builder editing interface.
2. Editing a Page Builder Layout Block in the Block Editor.
3. Powerful widget insert interface with groups and search.
4. Live Editor that lets you change your content in real-time.
5. Row Builder that gives unlimited flexibility.
6. Undo changes with the History Browser.

== Frequently Asked Questions ==

= How Do I Install Page Builder? =

Go to Plugins > Add New within WordPress. Search for "SiteOrigin Page Builder" using the field at the top right of the page. Alternatively, manually install the [plugin ZIP file](https://downloads.wordpress.org/plugin/siteorigin-panels.zip) from Plugins > Add New > Upload Plugin. If you'd like to install Page Builder manually and use Safari, disable the Safari auto-unzip feature in Safari > Preferences before downloading.

= Is Page Builder Compatible With My Theme? =

Page Builder is compatible with all standardized WordPress themes. A curated list with enhanced Page Builder integration is available on [SiteOrigin.com](https://siteorigin.com/theme/).

= Can I Use Page Builder With the WordPress Block Editor =

Yes, you can insert SiteOrigin Layout Block into the Block Editor. If you have the SiteOrigin Widgets Bundle installed, a SiteOrigin Widget Block is also available for use in the Block Editor.

= Does Page Builder Work With Custom Post Types? =

Page Builder can be activated for all post types from Settings > Page Builder > General > Post Types.

= Does Page Builder Work With Third-Party Plugins and Widgets? =

Page Builder is compatible with the vast majority of third-party plugins and widgets. If you encounter a compatibility issue, please, let us know via our [free support forum](https://siteorigin.com/thread/) or if you have an active SiteOrigin Premium license, directly via email.

= Does Page Builder Have a Pro Version? =

SiteOrigin offers a single premium plugin that enhances and extends Page Builder, the Widgets Bundle, SiteOrigin CSS and all of our free themes. Find out more about [SiteOrigin Premium](https://siteorigin.com/downloads/premium/) and the powerful addons it offers.

== Changelog ==

= 2.39.0 – 30 November 2026 =
* Styles: Added a Heading Color setting to the column and widget Design settings. It colors the headings inside the column or widget, including links in those headings.
* Live Editor: Adding and removing rows and widgets, and editing row, column and widget styles, now update the preview without a full reload.
* Live Editor: Kept the start of a tall preview error message reachable in short windows.
* Build: Included the Live Editor preview error message styles and the widget area stretched row styles that were missing from the 2.38.0 package.
* Widgets: Fixed widgets registered as objects, such as the Polylang Language switcher, showing as not available on WordPress 7.1.
* Builder: Fixed new tabs and panes in widgets that hold a layout per pane, such as Tabs Widget for Page Builder, locking with "Layout data has no grid cells".
* Rows: Fixed full width rows when the theme container selector uses a child combinator or the container has a fixed width, and stopped the container override printing on search and archive pages.
* Rows: Stretched full width rows when a caching plugin delays the inline styling settings, such as LiteSpeed Cache in Delayed mode.
* WP Rocket: Opening and editing a page in Page Builder no longer purges the whole site cache. Saving still purges as before.
* WPML: Added translation for the Post Loop title, the Block and Video widgets, the legacy (PB) widgets and the Widgets Bundle Button Grid.
* Settings: Matched the Save Settings button, text fields and selects to the compact WordPress admin size.
* Developer: Added the `siteorigin_panels_layout_block_markup_removed` action, which reports when a Layout Block save removes markup from a widget.
* Developer: The `siteorigin_panels_live_editor_swap_widgets` filter now also lists the widgets the Live Editor may add and remove in place.

= 2.38.0 – 19 October 2026 =
* Live Editor: Fixed the preview on WordPress 7.1, where rows and widgets couldn't be highlighted or clicked to edit.
* Live Editor: Added a message with a Retry button when the preview is blocked or doesn't load within 30 seconds.
* Live Editor: Moving rows and widgets, resizing columns, and editing Text and Custom HTML widgets now update the preview without a full reload.
* Rows: Kept stretched rows at full width while the page loads, including on Layout Block pages and for layouts in widget areas.
* Layouts: Printed the CSS for layouts first rendered from `wp_footer`, such as off-canvas panels and popups.
* History: Fixed restoring the Original entry, which could empty the layout.
* Welcome: The Get More Features section now follows the Upgrade Teaser setting and the `siteorigin_premium_upgrade_teaser` filter.
* Layouts: Kept the stored content of unchanged widgets during `siteorigin-panels/layout-update`, preserving embeds and other advanced content when another widget changes.
* Layout Block: Refused `siteorigin-panels/layout-update` writes that would strip content from unchanged widgets for users who cannot save unfiltered HTML.
* Layouts: Accepted `block_index: null` from `siteorigin-panels/layout-get` when updating classic layouts.
* Post Loop: Hardened post visibility checks so the widget only shows posts the viewer can read. Reported by Karthik (WPScan).
* Builder: Hardened widget description rendering while keeping encoded characters readable. Reported by Mike Gozdiskowski (WPScan).
* Developer: Added the `siteorigin_panels_live_editor_swap_widgets` filter, which lists the widgets the Live Editor may update in place.

= 2.37.0 – 04 October 2026 =
* Layouts: Validated the layout structure before an ability update, and standardized the identifiers used in generated CSS selectors so unusual values can't affect page styling.
* Layouts: Limited direct changes to stored layout data to users who can post unfiltered HTML, to harden against stored cross-site scripting.
* Settings: Fixed a PHP warning on every page when a theme declares Page Builder support without settings.
* Admin: Refreshed the SiteOrigin Premium suggestions and added the Landing Page, Custom Layouts, Lightbox Builder, Custom Palette and Page Background Addons.
* Developer: Added the `siteorigin_panels_layout_update_pre_write` filter, which can stop a `siteorigin-panels/layout-update` write before it is stored, and made the layout abilities available to MCP clients.

= 2.36.1 – 18 September 2026 =
* Builder: Fixed a widget being dropped from the layout when it was dragged into a different row or column.
* Builder: Kept the stored layout when it fails to load in the editor. The builder locks with a notice, and updating the page no longer replaces the layout with an incomplete one.
* Builder: Refused to save malformed layout data, so a bad submission never clears the stored layout.
* Styles: Removed empty row, cell, and widget styles on save, so layouts affected by an earlier version of the SiteOrigin Premium Toggle Visibility addon load again.
* Block Editor: Fixed row and widget sorting, the media picker, dialog control styling, and list markers inside the block editor canvas.
* Layout Block: Kept ampersands in widget query strings when saved by users without the unfiltered HTML capability.
* Copy Content: Shortcode handling for the post content mirror now lives in the Widgets Bundle Editor widget. The global shortcode change tested in 2.36.1-beta.2 is not in this release.
* Sidebars Emulator: Stripped the WPML URL prefix rather than the language code, so emulated sidebars register on sites with custom language directories.
* Polylang: Hardened how translation term data is read.
* Developer: Registered the `siteorigin-panels/layout-get` ability as read-only, so it is called with GET and advertised as non-mutating.
* Updated the WordPress Tested up to tag to 7.1.

= 2.36.0 – 04 August 2026 =
* Import: Limited how many times an uploaded layout file is decoded, and rejected uploads that don't contain a valid layout.
* Import: Prevented errors when filtered layout data isn't in the expected format.
* Layout Block: Fixed embeds, iframes, and other advanced content not displaying for logged out visitors. Affected pages recover automatically with no need to re-save.
* Layout Block: Standardized the layout identifier used in generated markup and CSS selectors so unusual values can't affect page styling.
* Layout Block: Prevented errors when a Layout Block contains unexpected layout data.
* Layout Block: Reduced the empty state message size in the block editor.
* Styles: Preserved stored row, cell, and widget styles when no style fields are registered for the request, preventing style loss on save.
* Developer: Added a read-only layouts REST route, the `siteorigin-panels/layout-get` and `siteorigin-panels/layout-update` abilities, and the `siteorigin_panels_ai_layout_loaded` action, allowing addons to read and update Page Builder layouts.

= 2.35.0 – 15 July 2026 =
* Layout Block: Strengthened save-time security so widget content is verified when saved and rendered from a trusted copy, keeping embeds and other advanced content intact for all visitors.
* Layout Block: Extended the same save-time verification to reusable blocks and block-based widget areas.
* Recommended alongside Widgets Bundle 1.74.0 or later for full compatibility.

= 2.34.5 – 01 July 2026 =
* Embedded Video: Preserved the stored video value on save when unchanged, so untouched widgets are no longer rewritten.

= 2.34.4 – 25 June 2026 =
* Lazy Load: Skipped lazy-load tagging on the style wrapper when an overlay is present to prevent duplicate images.
* Visual Styles: Matched color picker controls to 28px for consistent sizing.
* Restored post globals after admin and preview renders to prevent loop variables leaking into the page.
* Always sanitize widget data on save to harden against stored cross-site scripting.

= 2.34.3 – 22 May 2026 =
* Style Fields: Restored input and select sizing in Page Builder style settings.

= 2.34.2 – 20 May 2026 =
* Code Tab: Fixed the widget dialog font family regression.
* Customizer: Fixed dialog font family scoping to prevent Dashicons conflicts.
* Layout Block: Fixed column resizing crashes and inflated row minimum heights in iframe-based editors.
* Yoast SEO: Improved sitemap image handling to respect Yoast image filters.
* Updated the WordPress Tested up to tag to 7.0.

= 2.34.1 – 15 April 2026 =
* Copy Content: Fixed slug corruption during save caused by slug uniqueness filters.
* Ditty: Added compatibility to prevent UI conflicts on Page Builder admin screens.
* Events Manager: Fixed publish status regression in the compatibility layer.
* Layout Block: Added iframe support for the WordPress 7 block editor.
* Layout Block: Fixed context menu rendering inside the block editor iframe.
* Layout Block: Fixed inline save persistence.
* Layout Block: Fixed toolbar focus rendering and selection ring overlap.
* Layout Block: Fixed dialog and block styling for WordPress 7.
* WooCommerce: Improved Shop page context guard to prevent content handling regressions.
* Fixed admin control sizing for WordPress 7.
* Fixed iOS scrolling issue with full-width rows by using `overflow-x: clip`.
* Fixed last row bottom spacing.
* Fixed row preview percentage alignment.
* Improved admin asset conflict handling for compatibility modules.

= 2.34.0 – 21 February 2026 =
* ACF: Improved widget compatibility for array return format.
* AIOSEO, Layout Block: Prevented the AIOSEO SiteOrigin integration from loading in the Layout Block editor.
* Events Manager: Fixed query context handling and duplication processing to prevent duplicate output and preserve Page Builder data.
* Security: Hardened post loop template resolution to prevent local file inclusion risks.
* WooCommerce: Prevented Shop page content from leaking into Terms and Conditions content rendering.
* Added a setting to display empty columns with backgrounds in responsive layouts.

= 2.33.5 – 07 January 2026 =
* Added contextual menu action hooks for row and widget menus.

= 2.33.4 – 03 December 2025 =
* Updated Tested up to tag.

= 2.33.3 – 07 October 2025 =
* Accessibility: Improved the screen-reader-only helper to prevent visible text flashes.
* Builder Widget: Refreshed panels data when opening nested dialogs to avoid unexpected change notices.
* Localization: Corrected escaping in admin settings and widget field templates so translated labels render as expected.
* Select2: Prevented duplicate script registration and raised the dropdown z-index to keep the picker usable in dialogs.

= 2.33.2 – 02 September 2025 =
* Livemesh Compat: Added SiteOrigin Widgets compatibility.
* Added Blueprint.json for WP.org Live Preview functionality.
* Build Config: Updated WordPress.org asset exclusion path.

= 2.33.1 – 31 July 2025 =
* Layout Directory: Fixed pagination and search functionality.
* Layouts: Fixed an issue with cloning layouts.
* Layouts: Improved security by checking nonce earlier when fetching prebuilt layouts.

= 2.33.0 – 29 July 2025 =
* Layout Directory: Added category and niche filtering, search functionality, and pagination support.
* Mode Switcher: Hidden when parent dialog exists for cleaner interface.
* WPML: Updated configuration for improved compatibility.

= 2.32.1 – 29 June 2025 =
* Mode Switcher: Restored mobile CSS hide functionality for improved responsive behavior.
* Mode Switcher: Removed legacy CSS and moved .so-mode to .so-toolbar for cleaner structure.
* Widget Dialog: Removed focus delay and improved default field handling for better user experience.
* Fixed button secondary color scheme inheritance for consistent styling.
* Fixed widget editable title class for proper functionality.
* Resolved LESS linting issues for improved code quality.

= 2.32.0 – 13 June 2025 =
* Background Image: Added Alt Text setting for improved accessibility.
* Layout Block: Added additional PanelsData check and prevented potential JavaScript null quirk.
* Layout Builder: Fixed potential object.keys issue when removing all blocks.
* Polylang: Prevented undefined sync warning.
* Improved security with enhanced parameter sanitization across admin features.
* Code Quality: Updated WordPress PHP Coding Standards compliance.

= 2.31.8 – 12 May 2025 =
* Border Styles: Improved handling of multiple border values.
* Multi-select: Fixed type error in field handling.
* Polylang: Improved compatibility with WPML by loading translation features only when needed.
* Code Quality: Updated PHPCS configuration.

= 2.31.7 – 01 May 2025 =
* Fixed an issue with encoded quotes when editing widget titles.
* Resolved Select2 CSS not outputting correctly.

= 2.31.6 – 19 April 2025 =
* Import: Closed all containers in imported layouts to ensure consistent layout rendering.

= 2.31.5 – 26 February 2025 =
* Improved Legacy Bundled Widget handling.
* Removed `wp_targeted_link_rel` from preview generation.
* Added `siteorigin_panels_compat_events_manager` filter to disable Events Manager compatibility.

= 2.31.4 – 02 February 2025 =
* Added Compatibility for Events Manager.
* AIOSEO: Loaded plugin widgets.
* Refactored SEO plugin compatibility and restored Yoast Block Editor content parsing.
* Layout Directory: Resolved incorrect empty search after search query.
* WPML: Adjusted editor labels for the WPML 4.7 release.

= 2.31.3 – 20 December 2024 =
* WPML: Improved compatibility by excluding `panels_data` field from automatic translation handling.
* Prebuilt Layouts: Added text/html to accepted mime types for layout exports.
* Added compatibility with Popup Maker to ensure correct layout rendering in popups.
* Row Labels: Improved handling and display consistency.

= 2.31.2 – 14 December 2024 =
* Improved post type handling.
* Select2: Improved input alignment.

= 2.31.1 – 11 December 2024 =
* Layouts Block: Prevented double toolbar when in development mode.
* Improved row, cell, and widget attribute handling.

= 2.31.0 – 22 November 2024 =
* Styles Fields: Added `multi-select`.
* Admin Interface: Styling improvements to the Edit Row modal.
* Layouts Block: General styling improvements and fixes.

= 2.30.0 – 26 October 2024 =
* Image Overlay: Prevent iOS fixed background display issues.
* Styles Settings: Converted Border Thickness to a multi-measurement field.
* Styles Settings: Ensured color picker field and clear button are on a dedicated line.

= 2.29.22 – 30 September 2024 =
* Layout Block: Removed content filter attributes from the front-end.

= 2.29.21 – 17 September 2024 =
* Prebuilt Local Layouts: Resolved a potential error.
* Prebuilt Local Layouts: Restricted layout files to JSON.

= 2.29.20 – 08 August 2024 =
* Rank Math: Resolved content analysis issue when multiple blocks in use.

= 2.29.19 – 21 July 2024 =
* Further improvements for attribute name handling.
* Layout Directory: Resolved an issue with fetching page two.

= 2.29.18 – 29 June 2024 =
* Improved attribute name handling.
* Layout Block: Improved preview updating.
* Widget Groups: Resolved a potential `TypeError`.
* Vantage Compatibility: Resolved a potential `TypeError`.

= 2.29.17 – 15 June 2024 =
* Layout Builder: Default the modal icon to "Cog".
* Layouts Block: Added an additional check for clearing potential block errors.
* Row Overlays: Resolved a potential Column/Widget video content overlap.
* Row Cell Preview: Adjusted the percentage symbol placement.
* Updated escaping functions to use translatable versions where needed.
* Updated SiteOrigin Installer.
* Number Style Field: Added min/max support.

= 2.29.16 – 13 May 2024 =
* Adjusted Add Widget modal sidebar link order and display.
* Restored WP Events Manager compatibility.
* Resolved fallback shortcode decoding issue.
* Added Layout Directory caching for better performance.
* Increased required PHP version to `7.0.0`.
* Developer: Improved `panelsOptions` translation handling.

= 2.29.15 – 27 April 2024 =
* Layout Block: Further improvements to preview functionality and performance.
* Admin Area: Update to ensure Classic Editor notice is translatable.

= 2.29.14 – 26 April 2024 =
* Layout Block: Restored preview functionality.

= 2.29.13 – 21 April 2024 =
* Rank Math SEO Compatibility: Resolved dependency error.

= 2.29.12 – 19 April 2024 =
* Layout Block: Improved preview.
* Layout Block: Fix repeated rendering when switching to editor.
* Layout Block: Restored data integration for SEO content analysis.
* Post Content Widget: Added "Content" option.

= 2.29.11 – 31 March 2024 =
* Post Content Widget: Fixed post featured image output.
* Post Content Widget: Remove unused content and improved title output.
* Block-Based Widgets Editor: Resolved JavaScript error.
* Legacy PB Widgets: Resolved lessphp notices.

= 2.29.10 - 29 March 2024 =
* SiteOrigin Layout Block: Update to prevent a potential issue during rendering and saving.
* Legacy Widgets: Update to resolve styles not outputting correctly.
* Excerpt Generation: Update to prevent potential warnings. Expanded the list of supported widgets.
* Recommended Widgets: Update to ensure the tab doesn't display if there are no widgets to recommend.
* Resolved column preset sizes display issue.
* Sortable: Update to prevent third-party plugins from misaligning text.

= 2.29.9 - 23 March 2024 =
* Layouts: Resolved import error.
* Inline CSS Generation: Resolved inline CSS potentially printing on the site front-end.
* Block Editor: Removed redundant shortcode fallback.

= 2.29.8 - 19 March 2024 =
* Post Loop: Update to allow HTML formatting in the widget title.

= 2.29.7 - 18 March 2024 =
* ACF: Added gallery field support.
* Resolved a potential layout import error.
* Inline Styles: Aligned widget margin value output with non-inline value output.
* Updated the SiteOrigin Installer submodule.
* Added additional data sanitization.

= 2.29.6 - 05 March 2024 =
* Added a dismiss button to the Classic Editor notice in the admin panel.
* Improved saving functionality of the Layouts Block with server-side validation for post types, enhanced rendering, block sanitization methods, and improved functionality for locating layout blocks.
* Ensured that errors are not processed and returned as part of the layout in the Layouts Block.

= 2.29.5 - 16 February 2024 =
* Media Style: Adjust border color to match other fields.
* Background Overlay: Added `border-radius` support.
* Border Radius: Added a context class for additional styling.
* CSS Output Location: Added Block Editor support.
* Inline CSS Styles: Update to apply widget margin directly to the widget.

= 2.29.4 - 19 January 2024 =
* Added compatibility with Pagelayer Templates. The panels filter is selectively enabled or disabled based on template usage.
* Prevented the row overlay from covering widget contents by adjusting CSS rules in `front-flex.less`.
* Developer: Added `siteorigin_panels_data` filter. Allows for the filtering of `$panels_data` when `generate_css` is run.

= 2.29.3 - 03 January 2024 =
* Vantage Theme: Account for unmigrated legacy row layouts.
* Toggle style field accessibility improvements.
* Save mode accessibility improvements.
* Live Editor Redirection: Resolve PHP 8 warning and deprecated notice.
* Color Field: Minor border color adjustment.
* Removed legacy content cache cleanup.

= 2.29.2 - 03 January 2024 =
* Vantage Theme: Prevented a type error if empty rows are present.

= 2.29.1 - 01 January 2024 =
* Vantage Theme: Prevented a potential Full Width Stretched display issue when no padding is set.

[View full changelog.](https://siteorigin.com/page-builder/changelog/)
