# Reading and updating a layout

Use these [WordPress abilities](https://developer.wordpress.org/apis/abilities-api/) when the site provides them. Read and write both require permission to edit the target post. On an older WordPress version the authenticated read route is still available at `/wp-json/siteorigin-panels/v1/layouts/{id}`.

1. Call `siteorigin-panels/layout-get` with `post_id`. Check `source` and examine the entries in `layouts`.
2. Choose one entry. Keep all unrelated rows, cells, widgets and extension values, including the original keys in a historical keyed collection. Every cell needs a row. Each widget needs both a row and a cell in that row.
3. Send `post_id`, the complete edited `panels_data` and the entry’s `block_index` to `siteorigin-panels/layout-update`. A partial document can remove existing widgets.
4. Check for a WordPress error and then check `updated`. A declined request can also return `updated: false` and an explanatory `message`. Read the post again to see the saved values.

| Page contents | Selection |
| --- | --- |
| Classic layout or a page with both forms | Omit the index or send null to edit the classic layout. |
| One visible top-level Layout block and no classic data | Omit the index or send zero. |
| Multiple Layout blocks or a specific block on a mixed page | Send the numeric index returned by the read. Indexes start at zero and skip unrelated blocks and layouts hidden by extensions. |
| Only nested Layout blocks | Open their container in the editor. The ability cannot target a nested block. |
| No Layout block or classic layout | An unindexed write creates a classic layout. |

Use integers for post IDs and block indexes. Direct PHP integrations may also pass decimal form values such as `"042"` for post 42 and `"0"` for the first block. A missing or null index follows the table. An empty string, a fraction or a value with extra characters cannot select a block. Post IDs must be positive.

## Reviewing a proposed change

An add-on can register a filter for `siteorigin_panels_layout_update_pre_write` with five arguments. The arguments are the current decision, a detached layout, the post ID, the storage type (`meta` or `block`) and the block index or null. Return the incoming decision to continue, false to stop or a `WP_Error` to explain a refusal. Edits to the detached layout are discarded. The filter also runs before an intentional classic layout deletion.

Page Builder reviews a single prepared layout before generating fallback HTML or saving it. The block path runs WordPress post-content filters on a block without its preview. Content filters should return the same result when given their own output. WordPress still runs the filters on the actual post. A plugin that inspects siblings or changes the post at a later stage can change the stored result. Normal editor saves do not fire this review hook.

| Error suffix after `siteorigin_panels_layout_update_` | What to do |
| --- | --- |
| `aborted` | Check the add-on that stopped the save. A custom error from the add-on is returned directly. |
| `conflict` | The page, site, user or visibility settings changed during preparation. Read the current page and reconcile the edit. |
| `needs_unfiltered_html` | An unchanged widget would lose markup in this account’s save pipeline. Ask an editor with the required permissions to review it. |
| `unresolved_reference` | Check each row and cell in the block and any changes a save filter makes to those references. |
| `unstable` | Check for a removed or duplicated block, or save filters that change the layout on every pass. The eighth pass must confirm a stable layout. |
| `unsupported_value` | Use a finite tree of plain objects, arrays, scalars and null. Remove circular references. |

Conflict detection covers changes visible to WordPress during this request. There is no lock across separate read and update requests. Recheck a layout after a long editing session and reconcile any intervening changes. A late third-party save filter can also change a post after review, so read the actual saved page before retrying a failed write.
