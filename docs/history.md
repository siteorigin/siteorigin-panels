# Reasons behind compatibility rules

This record links older commits on the develop branch to observable behavior in Page Builder 3. The original trees are kept separately. None of the tests below require an older plugin to be loaded.

| Earlier change | What the original site needs | Where to check |
| --- | --- | --- |
| 238113bd | The Widgets API has used object hashes, integer IDs and prefixed IDs. Only an exact identity match can be replaced by a class. Two named instances of the same class must remain distinct. | tests/legacy.php exercises all three registration forms and named aliases. |
| 103a925b | Theme changes and settings saves can change which widgets are available. A stale catalogue can list widgets that can no longer load. | Editor::widgets builds the catalogue from the current WordPress registry. It has no persistent catalogue cache. |
| d90ea2a7, 06eb7a57, 0209cc58 | An incomplete form must not empty a page or leave a widget pointing to a nonexistent cell. Both generations of placement metadata are valid. | tests/layout.php, tests/wordpress.php, tests/home.php and tests/revisions.php. |
| 6692962d, 1d2c2de8 | Forms must submit complete, ordered collections. Preserve keyed collections already present in older documents. Updating a widget twice can change a field twice. | tests/editor-saves.php submits the original form, a partial list, a JSON-valued imported block and an explicit revert. It uses a widget that modifies its text on every save. |
| e158aa93 | A bare ampersand separates query parameters. Escaping it during storage used to silently discard taxonomy filters. | tests/block-writes.php checks the final parsed query on an actual WordPress save. |
| 40a84efd, b3f7566d | WordPress can sanitize a block widget during Customizer reads. A saved changeset is JSON. Previewing that JSON must not commit widget edits, lose parameters or forget which user submitted the value. | tests/block-writes.php exercises block widgets, ordinary widgets, changeset authorship, callbacks and nested blocks. |
| e8e94e5d, 829bd483 | A programmatic edit must keep unchanged widget instances intact, including extension data unavailable to the caller. If core cannot retain the content for this user, refuse the write. | tests/abilities.php checks kept widgets and pre-write cancellation. |
| 3fbefc5d, cd2a7ec0 | Full-width rows must respect theme containers and work inside sidebars. Themes may have old stretching styles, so the browser must measure the local container before applying offsets. | editor/front.ts and editor/front.css. Compare the same layout with Vantage at the mobile breakpoint and on a desktop. |

## Reviewing changes

Start with the commit message and the associated tests before changing an old contract. Use the historical source only as a behavioral reference. Preserve extension-owned fields, verify both a first write and a no-op save, then exercise an actual browser reload. A passing test on a new post cannot establish that an existing site will upgrade safely.
