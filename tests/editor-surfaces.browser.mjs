/**
 * Opt-in checks for isolated local WordPress sites. Sidebar fixtures require a
 * classic theme. Template fixtures require the Site Editor and a block theme.
 */
import { test } from 'node:test';
import { session, skip } from './browser/session.mjs';
import {
	checkDetachedOrder,
	checkDetachedAudience,
	checkInlineReview,
	checkPanelSave,
	checkNestedDetach,
	checkPendingDetach,
	checkPatternCopy,
	checkRetainedReference,
} from './browser/editor-detach.mjs';
import {
	checkConflictKeys,
	checkPostLock,
	checkClassicLock,
	checkScheduledSave,
	checkTwoTabs,
} from './browser/editor-takeover.mjs';
import {
	checkOffline,
	checkInterruptedReply,
	checkBrowserBackup,
} from './browser/editor-network.mjs';
import { checkScale } from './browser/editor-pace.mjs';
import {
	checkFirstDuplicate,
	checkFirstGuard,
	checkAddNew,
	checkFirstSite,
} from './browser/editor-first-layout.mjs';
import { checkLegacySidebar, checkSidebars } from './browser/editor-sidebar.mjs';
import { checkCustomizer } from './browser/editor-customizer.mjs';
import {
	checkLockedAnalysis,
	checkPatternInserter,
	checkSiteEditor,
	checkSiteOrder,
	checkSiteVisibility,
	checkTemplatePreview,
	checkThemeFiles,
} from './browser/editor-site.mjs';
import { checkHome } from './browser/editor-home.mjs';
import {
	checkAccessChange,
	checkClassicAccess,
	checkDocumentVisibility,
	checkPremium,
} from './browser/editor-premium.mjs';
import { checkRtl } from './browser/editor-rtl.mjs';
import { checkRole } from './browser/editor-roles.mjs';
import { checkClassicFlex } from './browser/editor-flex.mjs';
import { checkHeadings } from './browser/editor-headings.mjs';
import { checkSliders } from './browser/editor-slider.mjs';
import { checkPaneInputs } from './browser/editor-pane-inputs.mjs';
import { checkFooter } from './browser/editor-footer.mjs';
import { checkIsolation } from './browser/editor-isolation.mjs';
import { checkHidden } from './browser/editor-nested.mjs';
import { checkOlderPremium, checkStyles } from './browser/editor-styles.mjs';
import { checkMediaWidgets } from './browser/editor-media.mjs';
import { checkWidgetCatalog } from './browser/editor-catalog.mjs';
import {
	checkNativeExtensions,
	checkProviderFields,
	checkRestoredProvider,
} from './browser/editor-missing.mjs';
import {
	checkClonedOrder,
	checkCodeOrder,
	checkDelayedOrder,
	checkDuplicateOrder,
	checkInterruptedOrder,
	checkMenuOrder,
	checkNumberedRows,
	checkPendingOrder,
	checkRevisionOrder,
	checkStoredOrder,
} from './browser/editor-order.mjs';

if (process.env.WP_TEST_EDITOR_SCALE === '1')
	for (const block of [false, true])
		test(
			(block ? 'Gutenberg' : 'Classic') +
				' keeps long layouts stable while editing, moving and undoing',
			{ skip, timeout: 150000 },
			async (t) => {
				const page = await session(t, {
					viewport: { width: 1440, height: 960 },
					reducedMotion: 'reduce',
				});
				await checkScale(t, page, block);
			},
		);

if (process.env.WP_TEST_LEGACY_PREMIUM_STYLES === '1')
	test(
		'Older Premium calendars and background media controls remain editable',
		{ skip, timeout: 120000 },
		checkOlderPremium,
	);

if (process.env.WP_TEST_STYLE_FORMS === '1')
	test(
		'Server style controls initialize in the right panel and keep edits on save',
		{ skip, timeout: 120000 },
		checkStyles,
	);

if (process.env.WP_TEST_EDITOR_HEADINGS === '1')
	test(
		'Heading Color follows the nearest setting while preserving widget and link choices',
		{ skip, timeout: 120000 },
		checkHeadings,
	);

if (process.env.WP_TEST_EDITOR_SLIDER_STRETCH === '1')
	test(
		'Layout Slider keeps stretched rows and their links aligned across frame changes and resizes',
		{ skip, timeout: 150000 },
		checkSliders,
	);

if (process.env.WP_TEST_EDITOR_PANE_INPUTS === '1')
	test(
		'Generated pane fields keep their input, model and lock state in the widget dialog and sidebar',
		{ skip, timeout: 180000 },
		checkPaneInputs,
	);

if (process.env.WP_TEST_EDITOR_FOOTER === '1')
	for (const location of ['header', 'footer', 'auto'])
		test(
			'Late footer layouts load their assets with CSS location ' + location,
			{ skip, timeout: 120000 },
			(t) => checkFooter(t, location),
		);

if (process.env.WP_TEST_EDITOR_ISOLATION === '1')
	test(
		'WordPress media isolation preserves Live, History and inline Gutenberg previews',
		{ skip, timeout: 90000 },
		checkIsolation,
	);

if (process.env.WP_TEST_EDITOR_NETWORK === '1') {
	test(
		'Gutenberg restores a native browser backup after a failed offline save without changing other blocks',
		{ skip, timeout: 120000 },
		checkBrowserBackup,
	);
	test(
		'Classic connection loss protects mobile edits and reloads a newer local draft after reconnecting',
		{ skip, timeout: 120000 },
		checkOffline,
	);
	test(
		'Classic connection loss after the server saves keeps both the private and local layouts recoverable',
		{ skip, timeout: 120000 },
		checkInterruptedReply,
	);
}
if (process.env.WP_TEST_EDITOR_LOCK === '1') {
	test(
		'Classic and Live Editor retain local work after a password-only change in another tab',
		{ skip, timeout: 120000 },
		(t) => checkClassicAccess(t, true),
	);
	test(
		'Two Layout tabs respect password-only edits even when the body stays the same',
		{ skip, timeout: 120000 },
		(t) => checkAccessChange(t, true),
	);
	for (const status of ['pending', 'future'])
		test(
			'Gutenberg preserves ' +
				status +
				' posts during autosave and leaves publication decisions to WordPress',
			{ skip, timeout: 90000 },
			(t) => checkScheduledSave(t, status),
		);
	test(
		'Gutenberg keeps the scheduled date while recovering a Layout after post lock takeover',
		{ skip, timeout: 120000 },
		(t) => checkPostLock(t, false, 'future'),
	);
	for (const [start, label] of [
		['direct', 'the first save includes a Layout'],
		['native', 'native blocks are saved before inserting a Layout'],
		['template', 'an owner autosaves a default Layout template'],
	])
		test('Add New protects the original tab when ' + label, { skip, timeout: 120000 }, (t) =>
			checkAddNew(t, start),
		);
	for (const insecure of [false, true])
		test(
			'A first Layout guards subsequent edits after a native ' +
				(insecure ? 'save without Web Crypto' : 'autosave'),
			{ skip, timeout: 120000 },
			(t) => checkFirstGuard(t, insecure),
		);
	test(
		'Keyboard recovery finds the correct Layout without losing it to a clipboard or editing shortcut',
		{ skip, timeout: 90000 },
		checkConflictKeys,
	);
	test(
		'Two tabs editing one Gutenberg draft preserve the latest write and recover the other Layout',
		{ skip, timeout: 120000 },
		checkTwoTabs,
	);
	test(
		'Classic keeps recovery private when another editor takes over during Apply and save',
		{ skip, timeout: 120000 },
		checkClassicLock,
	);
	test(
		'Gutenberg keeps the native revision and recovers a late layout after another editor takes over',
		{ skip, timeout: 120000 },
		checkPostLock,
	);
	test(
		'Gutenberg lets the original author take over a shared draft without losing a late layout',
		{ skip, timeout: 120000 },
		(t) => checkPostLock(t, true),
	);
}

if (process.env.WP_TEST_EDITOR_ROLES === '1')
	for (const role of ['author', 'contributor', 'custom'])
		test(
			'Classic and Gutenberg respect ' + role + ' capabilities when editing posts and media',
			{ skip, timeout: 120000 },
			(t) => checkRole(t, role),
		);

if (process.env.WP_TEST_EDITOR_CATALOG === '1') {
	test(
		'Classic and Gutenberg keep stored widgets editable across settings and recommendation changes',
		{ skip, timeout: 150000 },
		checkWidgetCatalog,
	);
	test(
		'Unavailable widget settings survive disabling, restoring and retrying an aliased provider',
		{ skip, timeout: 180000 },
		checkRestoredProvider,
	);
	test(
		'Filtered widget controls keep all selected choices through both form transports',
		{ skip, timeout: 120000 },
		checkProviderFields,
	);
	test(
		'Native Text includes admin-only fields on matching instances and remembers empty results',
		{ skip, timeout: 120000 },
		checkNativeExtensions,
	);
}

if (process.env.WP_TEST_CORE_MEDIA === '1')
	for (const block of [false, true])
		test(
			(block ? 'Gutenberg' : 'Classic') +
				' edits WordPress Image, Gallery, Video and Audio widgets through the media library',
			{ skip, timeout: 120000 },
			(t) => checkMediaWidgets(t, block),
		);

if (process.env.WP_TEST_CLASSIC_FLEX === '1')
	test(
		'Classic flex previews keep swapped columns and responsive order on English and Arabic sites',
		{ skip, timeout: 160000 },
		checkClassicFlex,
	);

if (process.env.WP_TEST_EDITOR_ORDER === '1') {
	test(
		'A first Layout on a native page isolates duplicated nested widgets through conversion and reopen',
		{ skip, timeout: 90000 },
		checkFirstDuplicate,
	);
	test(
		'Gutenberg adopts late key order from the entity store without editing a block',
		{ skip, timeout: 90000 },
		checkDelayedOrder,
	);
	test(
		'A nested editor adopts late key order without losing the open widget draft',
		{ skip, timeout: 90000 },
		checkPendingOrder,
	);
	for (const block of [false, true])
		test(
			(block ? 'Gutenberg' : 'Classic') +
				' keeps old hidden nested widgets hidden when editing, copying and converting',
			{ skip, timeout: 120000 },
			(t) => checkHidden(t, block),
		);
	test(
		'A mixed-case Layout Builder retains its class and hidden children through copying and conversion',
		{ skip, timeout: 120000 },
		(t) => checkHidden(t, true, 'siteOrigin_Panels_widgets_layout'),
	);
	for (const block of [false, true])
		test(
			(block ? 'Gutenberg' : 'Classic') +
				' follows numeric positions in a full set of reversed rows after an edit and reload',
			{ skip, timeout: 90000 },
			(t) => checkNumberedRows(t, block),
		);
	for (const block of [false, true])
		test(
			(block ? 'Gutenberg' : 'Classic') +
				' keeps historical row, cell and widget keys and remaps nested records after a move',
			{ skip, timeout: 120000 },
			(t) => checkStoredOrder(t, block),
		);
	test(
		'Classic restores an interrupted session after another save changed the original map',
		{ skip, timeout: 120000 },
		checkInterruptedOrder,
	);
	test(
		'Gutenberg compares historic layouts in order and restores a removed layout with Undo',
		{ skip, timeout: 120000 },
		checkRevisionOrder,
	);
	test(
		'Gutenberg duplicates a historic block and keeps deep changes separate across saves',
		{ skip, timeout: 120000 },
		checkDuplicateOrder,
	);
	test(
		'Native block menu Copy preserves legacy and hidden layouts across posts and a neighbour edit',
		{ skip, timeout: 120000 },
		checkMenuOrder,
	);
	test(
		'Gutenberg Code and visual edits preserve historic maps after an unsaved widget change',
		{ skip, timeout: 90000 },
		checkCodeOrder,
	);
	test(
		'The library clones a complete stored map with nested content while refusing a partial upload',
		{ skip, timeout: 90000 },
		checkClonedOrder,
	);
}

if (process.env.WP_TEST_EDITOR_VISIBILITY === '1') {
	test(
		'Classic and Live Editor retain local work after an audience-only change in another tab',
		{ skip, timeout: 120000 },
		checkClassicAccess,
	);
	test(
		'Two Layout tabs respect audience-only edits even with the same empty portable copy',
		{ skip, timeout: 120000 },
		checkAccessChange,
	);
	test(
		'Gutenberg keeps editing a Layout after a document-only visibility save and refuses stale edits',
		{ skip, timeout: 120000 },
		checkDocumentVisibility,
	);
}

if (process.env.WP_TEST_EDITOR_PREMIUM === '1')
	test(
		'Premium block settings survive a draft edit and portable refresh while Premium is disabled',
		{ skip, timeout: 120000 },
		checkPremium,
	);

if (process.env.WP_TEST_HOME_EDITOR === '1')
	test(
		'Vantage Home Page saves as draft, publishes, preserves templates and restores the previous front page',
		{ skip, timeout: 120000 },
		checkHome,
	);

if (process.env.WP_TEST_SITE_EDITOR === '1')
	test(
		'Site Editor templates, parts, synced patterns and post mode save to their own records',
		{ skip, timeout: 180000 },
		checkSiteEditor,
	);

if (process.env.WP_TEST_SITE_FLOWS === '1') {
	test(
		'A first Layout inserted in a template part or synced pattern leaves its template and host intact',
		{ skip, timeout: 120000 },
		checkFirstSite,
	);
	test(
		'Gutenberg pattern inserter previews a layout without editing and accepts the keyboard selection',
		{ skip, timeout: 90000 },
		checkPatternInserter,
	);
	test(
		'Site Editor visibility changes survive Undo, Redo and reopen without editing shared records',
		{ skip, timeout: 125000 },
		checkSiteVisibility,
	);
}

if (process.env.WP_TEST_SITE_DETACH === '1') {
	test(
		'Inline and Live Editor saves leave multiple document changes for WordPress review',
		{ skip, timeout: 100000 },
		checkInlineReview,
	);
	for (const origin of ['keyboard', 'toolbar'])
		test(
			'The ' +
				origin +
				' save panel keeps the active Layout and synced pattern separate across saves and conflicts',
			{ skip, timeout: 90000 },
			(t) => checkPanelSave(t, origin === 'keyboard'),
		);
	for (const part of [false, true])
		test(
			'Detach ' +
				(part ? 'a template part' : 'a synced pattern') +
				' in one Undo step without changing its source or neighboring Layout',
			{ skip, timeout: 120000 },
			(t) => checkDetachedOrder(t, part),
		);
	test(
		'Detach keeps a hidden or audience-specific Layout out of visitor and plugin-disabled copies',
		{ skip, timeout: 120000 },
		checkDetachedAudience,
	);
	test(
		'Detach follows the visibility of both levels of a nested synced pattern',
		{ skip, timeout: 120000 },
		checkNestedDetach,
	);
	test(
		'Detach respects pending pattern status and password changes before the edit record arrives',
		{ skip, timeout: 120000 },
		checkPendingDetach,
	);
	test(
		'Copy from a synced pattern warns before losing visibility and keeps both clipboards on cancel',
		{ skip, timeout: 120000 },
		checkPatternCopy,
	);
	test(
		'Detach leaves the synced pattern reference in place when removing it would widen visibility',
		{ skip, timeout: 120000 },
		checkRetainedReference,
	);
}

if (process.env.WP_TEST_SITE_FILES === '1')
	test(
		'Site Editor keeps Layout object fields on the first save of a theme template or part',
		{ skip, timeout: 120000 },
		checkThemeFiles,
	);

if (process.env.WP_TEST_SITE_ORDER === '1') {
	test(
		'Locked template analysis keeps page patterns and skips framed template text',
		{ skip, timeout: 120000 },
		checkLockedAnalysis,
	);
	test(
		'Site Editor preserves mixed keys for page, template, part and synced pattern records',
		{ skip, timeout: 180000 },
		checkSiteOrder,
	);
	test(
		'Locked template previews resolve the current page after view changes and independent edits have no page',
		{ skip, timeout: 120000 },
		checkTemplatePreview,
	);
}

if (process.env.WP_TEST_EDITOR_SIDEBARS === '1')
	test(
		'Classic and block widgets, the Customizer and the frontend agree on a registered widget instance',
		{ skip, timeout: 180000 },
		checkSidebars,
	);
if (process.env.WP_TEST_EDITOR_CUSTOMIZER === '1')
	test(
		'The Customizer retains the changeset author’s permissions through shared previews and scheduled publication',
		{ skip, timeout: 150000 },
		checkCustomizer,
	);
if (process.env.WP_TEST_EDITOR_SIDEBARS === '1' && process.env.WP_TEST_LEGACY_BUNDLE === '1')
	test(
		'The Customizer opens a legacy Accordion, its own Preview and the live sidebar without saving',
		{ skip, timeout: 120000 },
		checkLegacySidebar,
	);

if (process.env.WP_TEST_EDITOR_RTL === '1')
	test(
		'An Arabic WordPress account can resize from the keyboard, use narrow menus and save bidirectional content across editors',
		{ skip, timeout: 120000 },
		checkRtl,
	);
