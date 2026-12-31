# Checking Page Builder extension hooks

Use this check when changing how a layout renders, a form opens or a document saves. It verifies that the packaged plugin still calls the actions and filters used by extensions. It fails on a missing call, a change between an action and a filter, or a call with fewer arguments than the recorded contract.

```sh
npm run ci -- --fixtures=/path/to/fixtures --profiles=standalone --hooks
```

Follow the [release setup](ci.md) and include the current `wordpress.zip`, `sqlite.zip` and `wp-cli.phar`. The hook check uses the default PHP binary. It runs on a disposable site after the ordinary checks, including any requested browser checks. The observer is active only during the additional run because an observer on the WordPress `all` hook can prevent CSS caching.

| Trusted archives in the fixture folder | Required callbacks |
| --- | ---: |
| Page Builder alone | 173 |
| Add `ditty-news-ticker.zip` | 7 more |
| Add `events-manager.zip` | 1 more |
| With both providers | 181 |

Add `popup-maker.zip` for a separate check of Popup Maker’s content filter. This exercises popup identity, visibility and gallery expansion inside a Classic Custom HTML widget. Popup Maker owns this filter, so it does not change the Page Builder callback count.

Use `wp-event-manager.zip` for the single event listing template in WP Event Manager. This is a separate plugin from Events Manager. The test checks a live Recent Posts column after saving a Classic event, an event with no body copy, nested listings, protected events, and unrelated organizer or venue descriptions.

The runner activates each supplied provider, exercises its integration, and deactivates it. A provider omitted from the folder is reported as untested. An archive that cannot activate fails the check. WordPress mail, external HTTP calls and cron are disabled in this test install.

The [inventory](../tests/fixtures/2.39-hooks.json) comes from [Page Builder 2.39.0](https://github.com/siteorigin/siteorigin-panels/tree/cd9cd1f74b7448672048f8db90a1c92a7abfbdef). It covers 15 actions and 166 filters. Counts exclude the hook name and include a filter’s input value. The names for row, cell and widget styles are recorded separately. The five families that use a preset, layout ID or field type count once each. The observer checks the caller’s file and records names, kinds and argument counts in the temporary test directory. Calls made directly by tests and other plugins cannot satisfy a missing Page Builder dispatch.

## Additional arguments in version 3

Existing callbacks can continue to request the arguments they use. When supporting both versions, make each new trailing parameter optional. For a callback that takes none, pass zero as the fourth parameter of `add_action()`.

| Hook | Page Builder 2.39 | Page Builder 3 |
| --- | --- | --- |
| `siteorigin_panels_excerpt_widgets` | Class list | Adds the post |
| `siteorigin_panels_filter_content_enabled` | Enabled flag | Adds the post |
| `siteorigin_panels_post_loop_custom_pagination` | Enabled flag | Adds the widget instance |
| `siteorigin_panels_postloop_exclude_current_post` | Enabled flag | Adds the widget instance |
| `siteorigin_panels_postloop_query_args` | Query arguments | Adds the widget instance |
| `siteorigin_panels_prebuilt_layouts` | Layout collection | Adds an array with `id` and `postId` |
| `siteorigin_panels_version_changed` | No explicit arguments | Supplies the previous stored value and the new version |
| `siteorigin_panels_widget_object` | Widget and class, plus settings on render | Supplies settings on both form and render paths |
| `siteorigin_panels_widget_post_content` | Content | Adds the widget instance |

The inventory checks which hooks fired and the number of arguments. It cannot detect every change to values, timing or order. The [historical test index](prior-tests.md) links to behavioral checks for those cases. Test a site’s own registered callbacks on a staging copy before upgrading.
