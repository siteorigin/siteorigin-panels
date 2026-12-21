=== Page Builder by SiteOrigin ===
Contributors: gpriday, braam-genis, alexgso
Tags: page builder, blocks, widgets, responsive design, visual editor
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.0
Stable tag: 3.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Arrange WordPress widgets in responsive rows and columns. Edit a layout as a block or build a classic page and keep a readable copy of its content.

== Description ==

This is a development build for testing on a staging site. Back up your database, uploads, themes and plugins before upgrading. Keep the previous plugin archive for rollback.

Add a SiteOrigin Layout block, choose a starter pattern or insert a row. Select each widget to edit its content and styles. Use the move controls to reorder items with a keyboard. WordPress saves the surrounding page. A classic Page Builder layout can remain in the classic editor.

The plugin uses WordPress widgets and works with the optional SiteOrigin Widgets Bundle. A widget provided by a theme or plugin needs that provider for full functionality.

== Installation ==

1. Use a staging copy of the site with its own database.
2. In Plugins, choose Add Plugin, Upload Plugin and select the Page Builder zip.
3. Activate Page Builder. When replacing an existing copy, verify the plugin version shown by WordPress.
4. Preview existing posts and pages, including layouts in widget areas and templates. Test a change on a draft, save twice and reopen it.
5. Review the Page Builder settings before converting any existing content.

== Frequently Asked Questions ==

= Must I convert existing layouts? =

No. A layout can stay in its current format. Tools > Page Builder lets you review the source and create a conversion draft. By default the original page stays in place. An in-place conversion keeps one previous conversion snapshot. Each further in-place conversion can replace it.

= Can I preview the new CSS before I switch? =

Yes. Upgrades keep Classic styles by default. Open a page as an administrator and choose Preview Modern styles under the site name in the toolbar. Select Compare Classic or Exit preview to return. Visitors keep seeing the current styles.

To switch the whole site, go to Settings > Page Builder > Layout > SiteOrigin styles. Save Modern to use CSS Grid or Classic to return to flexbox. Clear full-page caches after switching. Neither choice changes saved pages.

= What if only an old HTML copy is left? =

The conversion tool can recognize some complete HTML copies. When available, choose Rebuild rows and widgets in a separate draft. The optional PHP DOM extension is needed to inspect the HTML. Review every warning and verify text, links and media before publishing. A copy cannot recreate data that was never stored in it.

= What if Page Builder finds hidden widgets in an older layout? =

Earlier versions skipped some nested widgets. They remain hidden on upgrade. Under Tools → Page Builder, choose Restore hidden widgets in a new draft to review them. The original stays unchanged.

= What happens after deactivation? =

With content copying enabled, saving a classic page updates its readable HTML copy. A new Layout block stores fallback HTML. Previously published pages may still have an older copy. Preview the static output on staging with the plugins deactivated. Forms, post queries, scripts and other dynamic features depend on their providers.

= Does the layout library need an external service? =

The included patterns, local pages and JSON imports work locally. The optional SiteOrigin layout directory uses https://layouts.siteorigin.com/ to list and retrieve layouts after you enable it. The directory receives request details such as the search text, page number or selected layout. Themes and extensions can supply their own directories. Review the provider before enabling one.

== Changelog ==

= 3.0.0 – Development build =
* Rebuilt the editing experience for Gutenberg and classic WordPress pages.
* Added responsive grid output and portable saved content.
* Kept Classic styles on upgrades and added a private preview and reversible site-wide style choice.
* Added draft conversions, HTML recovery and WP-CLI inspection tools.
* Added checks for layout structure, conflicting sources, revisions and nested widget changes.

Earlier changes are recorded in changelog.txt.

== Upgrade Notice ==

= 3.0.0 =
Test on a staging copy. Verify your theme, extra widgets, translations and custom integrations before using this version on a live site.
