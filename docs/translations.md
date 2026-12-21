# Page Builder translations

Use `npm ci` and install WP-CLI with its i18n commands. If the command is not on the path, set `WP_CLI_PHAR` to the full path of a local WP-CLI Phar. The release checks use WP-CLI 3.0.1.

Run `npm run translations` after changing interface text or the WPML fields in `tools/translations.mjs`. Commit the regenerated `lang/siteorigin-panels.pot`, `wpml-config.xml` and built assets. `npm run check:translations` checks the generated files and compares messages in TSX, production JavaScript and the script references in the template. It ignores the template generation date and WP-CLI version.

Use literal text and the `siteorigin-panels` domain in `wp.i18n.__` and `wp.i18n._n` calls. Keep the function names visible to WP-CLI. Use ordered placeholders when there are multiple values. Add context for placeholders in `tools/editor-notes.mjs`. The build attaches these comments to the compiled calls, so the template records them.

## Test a language pack

On a disposable WordPress installation, install the Page Builder ZIP from `npm run package` and enable French (France) for the site and the test user. Run `node tools/test-pack.mjs` to build a partial French pack from the actual template. The small fixture covers PHP, the editor, singular and plural values, and changes to placeholder order.

Put the generated MO and JSON files from `test-results/fr_FR/` in the installed plugin’s `lang/` directory. Set the [browser environment variables](editor.md) and run `WP_TEST_FRENCH_PACK=1 node --test tests/language-pack.browser.mjs`. Move the files to `wp-content/languages/plugins/` and repeat. Use a fresh site without an existing French Page Builder pack for these checks. Neither the test pack nor the test account belongs in a release.

The WPML configuration describes translatable page content. Run `wp eval-file tests/languages.php --user=operator` as a local administrator for the field and callback checks. Testing real WPML translation jobs requires a separately installed WPML environment.

## Previewing a translated page

The editor uses the visitor language and direction for its preview while the controls stay in the account language. The preview endpoint accepts a selected Polylang slug only if it matches a configured language. Without a valid selection it consults the post, then the site. See the [Polylang function reference](https://polylang.pro/documentation/support/developers/function-reference/) and [WPML post language filter](https://wpml.org/wpml-hook/wpml_post_language_details/).

Set up a local Polylang site with at least three languages including a right-to-left language. Run `wp eval-file tests/polylang.php --user=operator` and try a live language change in the editor. Check column order at the mobile breakpoint and verify that the admin UI retains the signed-in user's language.
## Check conversion drafts

A conversion draft should have its own translation group. Test each configured language with a Layout block, a refreshed classic copy and a static copy. Change the draft title, then check that the original translations are still linked to one another. Convert the original in place on the test site, restore it and compare both the layout and translation links.

The Polylang integration test uses the installed plugin's [language and translation functions](https://polylang.pro/documentation/support/developers/function-reference/). It verifies that a language change invalidates a conversion review. Layouts only sync when the source and destination unambiguously belong to the same sync group. If two languages in a translation group point at one page during an import, Page Builder skips layout synchronization for that page. Check the language assignments before retrying the copy.

On an installation without a translation plugin, `tests/draft-language.php` supplies test doubles for WPML's [language lookup](https://wpml.org/wpml-hook/wpml_element_language_details/), [element type](https://wpml.org/wpml-hook/wpml_element_type/) and [language assignment](https://wpml.org/wpml-hook/wpml_set_element_language_details/) hooks. The test checks independent groups, provider refusals and changes during a save. Repeat the workflow with a licensed copy of WPML on staging to verify plugin behavior.
