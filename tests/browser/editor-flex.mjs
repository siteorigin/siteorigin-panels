import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, localSite } from './editor-cli.mjs';
import { session, url } from './session.mjs';
import {
	apply,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	layout,
	menu,
	saveBlock,
	saveClassic,
} from './editor-page.mjs';

const state = `
	'languages' => get_available_languages(),
	'exists' => metadata_exists( 'user', get_current_user_id(), 'locale' ),
	'value' => get_user_meta( get_current_user_id(), 'locale', true ),
	'site' => get_option( 'WPLANG', null ),
	'mode' => SiteOrigin\\Panels\\CssMode::current(),
	'automatic' => SiteOrigin\\Panels\\CssMode::automatic(),
	'margin' => (float) siteorigin_panels_setting( 'margin-sides' ),
	'defaultMode' => siteorigin_panels_setting( 'layout-block-default-mode' ),
`;

const desktop = { width: 1420, height: 940 };
const phone = { width: 478, height: 826 };
const rows = [
	{ weight: 0.25, gap: 30, style: {} },
	{ weight: 1 / 3, gap: 24, style: { collapse_order: 'left-top', background: '#f0f4f8' } },
	{ weight: 0.7, gap: 12, style: { collapse_order: 'right-top', background: '#f9f8f0' } },
	{ weight: 0.4, gap: 16, style: { row_stretch: 'full', background: '#eef8f4' } },
	{ weight: 0.6, gap: 10, style: { collapse_behaviour: 'no_collapse' } },
];

function fixture() {
	const cells = rows.flatMap(({ weight }, grid) =>
		[weight, 1 - weight].map((part, index) => ({ grid, index, weight: part, style: {} })),
	);
	return {
		grids: rows.map(({ gap, style }, index) => ({
			cells: 2,
			style: index ? { ...style, gutter: gap + 'px' } : style,
		})),
		grid_cells: cells,
		widgets: cells.map(({ grid, index }, id) => {
			const text = 'R' + grid + (index ? 'B' : 'A');
			return {
				title: '',
				text,
				filter: true,
				panels_info: {
					class: 'WP_Widget_Text',
					grid,
					cell: index,
					id,
					widget_id: text,
					style: {},
				},
			};
		}),
	};
}

async function swap(page, board, block) {
	await menu(board, 'Row 1, Column 1 actions', 'Move column…');
	await dialog(page).getByRole('combobox', { name: 'Position', exact: true }).selectOption('1');
	await apply(page);
	const data = block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
	assert.deepEqual(
		data.grid_cells.slice(0, 2).map((cell) => cell.weight),
		[0.75, 0.25],
	);
	assert.deepEqual(
		data.widgets.slice(0, 2).map((widget) => widget.text),
		['R0B', 'R0A'],
	);
}

/** Measure both the actual box and its text. A mirrored container can have
 * the correct row direction while still swapping the two unequal columns. */
function measure(area) {
	const host = area.ownerDocument.defaultView;
	const style = (element) => host.getComputedStyle(element);
	const measured = Array.from(area.querySelectorAll(':scope > .panel-grid'), (row) => {
		const cells = Array.from(row.querySelectorAll('.panel-grid-cell'));
		const holder = cells[0].parentElement;
		const css = style(holder);
		return {
			display: css.display,
			flow: css.flexDirection,
			width: holder.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight),
			cells: cells.map((cell) => {
				const { top, bottom, left, right, width } = cell.getBoundingClientRect();
				return { text: cell.textContent.trim(), top, bottom, left, right, width };
			}),
		};
	});
	return {
		mode: area.dataset.soLayout,
		dir: style(area).direction,
		viewport: host.innerWidth,
		width: area.clientWidth,
		rows: measured,
	};
}

function closeTo(actual, expected, label) {
	assert.ok(
		Math.abs(actual - expected) < 1.5,
		label + ' measured ' + actual + 'px, expected ' + expected + 'px',
	);
}

function verify(result, dir, mobile, where, reference) {
	assert.equal(result.mode, 'classic', where);
	assert.equal(result.dir, dir, where);
	assert.equal(result.rows.length, rows.length, where);
	assert.equal(result.viewport <= 780, mobile, where);
	assert.ok(result.width > 300, where);
	if (reference) closeTo(result.width, reference.width, where + ' theme content');
	const rtl = dir === 'rtl';
	rows.forEach(({ weight, gap, style }, index) => {
		const { display, flow, width, cells } = result.rows[index];
		const [first, second] = cells;
		const label = where + ' ' + dir + ' row ' + (index + 1);
		assert.equal(display, 'flex', label);
		assert.equal(cells.length, 2, label);
		assert.equal(first.text, 'R' + index + (index ? 'A' : 'B'), label);
		assert.equal(second.text, 'R' + index + (index ? 'B' : 'A'), label);
		closeTo(width, result.width, label + ' inner width');
		if (mobile && style.collapse_behaviour !== 'no_collapse') {
			const reverse = style.collapse_order ? style.collapse_order === 'right-top' : rtl;
			assert.equal(flow, reverse ? 'column-reverse' : 'column', label);
			assert.ok(
				reverse ? second.bottom <= first.top + 0.5 : first.bottom <= second.top + 0.5,
				label,
			);
			closeTo(first.width, width, label + ' first stacked cell');
			closeTo(second.width, width, label + ' second stacked cell');
		} else {
			assert.equal(flow, rtl ? 'row-reverse' : 'row', label);
			closeTo(second.left - first.right, gap, label + ' gutter');
			const fraction = index ? weight : 1 - weight;
			closeTo(first.width, (width + gap) * fraction - gap, label + ' first cell');
			closeTo(second.width, (width + gap) * (1 - fraction) - gap, label + ' second cell');
		}
	});
}

async function geometry(page, root, dir, mobile, where, reference) {
	const area = root.locator('.panel-layout').filter({ hasText: 'R0A' }).first();
	await area.waitFor();
	// The editor has its own canvas and the theme may stretch the public row
	// after load. Wait for actual layout, including a responsive iframe resize.
	const end = Date.now() + 6500;
	for (;;) {
		const info = await area.evaluate(measure);
		try {
			verify(info, dir, mobile, where, reference);
			return info;
		} catch (error) {
			if (!(error instanceof assert.AssertionError) || Date.now() >= end) throw error;
			await page.waitForTimeout(80);
		}
	}
}

async function publicDraft(page, id, dir, preview = {}) {
	await page.setViewportSize(desktop);
	await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
	await geometry(page, page, dir, false, 'Public desktop', preview.desktop);
	await page.setViewportSize(phone);
	await geometry(page, page, dir, true, 'Public mobile', preview.phone);
	await page.setViewportSize(desktop);
}

/** Only run on an isolated upgraded site. Keep the administrator in English
 * while changing the site's locale, so an RTL preview must follow the post. */
export async function checkClassicFlex(t) {
	const original = localSite(state);
	assert.equal(original.theme, true, 'Use an upgraded block theme site');
	assert.ok(original.languages.includes('ar'), 'Install the Arabic core language pack first');
	assert.equal(original.mode, 'legacy');
	assert.equal(original.automatic, 'legacy');
	assert.equal(original.margin, 30);
	assert.equal(original.defaultMode, 'preview');
	const encoded = Buffer.from(JSON.stringify(original)).toString('base64');
	const marker = randomUUID();
	t.after(() => {
		cli(
			'eval',
			`
			$start = json_decode( base64_decode( '${encoded}' ), true );
			$id = get_current_user_id();
			if ( $start['exists'] ) update_user_meta( $id, 'locale', $start['value'] );
			else delete_user_meta( $id, 'locale' );
			if ( null === $start['site'] ) delete_option( 'WPLANG' );
			else update_option( 'WPLANG', $start['site'] );
			$drafts = get_posts( array( 'post_type'=>'page', 'post_status'=>'draft', 'author'=>$id, 'title'=>'${marker}' ) );
			foreach ( $drafts as $p ) if ( '${marker}' === $p->post_title ) wp_delete_post( $p->ID, true );
		`,
		);
		assert.deepEqual(localSite(state), original);
	});
	cli('eval', "update_user_meta( get_current_user_id(), 'locale', 'en_US' );");
	const page = await session(t, { viewport: desktop, reducedMotion: 'reduce' });
	for (const dir of ['ltr', 'rtl']) {
		cli(
			'eval',
			dir === 'rtl' ? "update_option( 'WPLANG', 'ar' );" : "update_option( 'WPLANG', '' );",
		);
		assert.equal(cli('eval', 'echo is_rtl() ? "rtl" : "ltr";'), dir);
		const board = await draft(page);
		await page.locator('#title').fill(marker);
		await page.evaluate((data) => {
			window.soPanelsBuilderView.setData(data);
		}, fixture());
		await swap(page, board, false);
		await control(board, 'Live editor').click();
		const modal = dialog(page);
		const live = modal.frameLocator('iframe.sop-frame');
		await geometry(page, live, dir, false, 'Live desktop');
		await control(modal, 'Mobile').click();
		await geometry(page, live, dir, true, 'Live mobile');
		await control(modal, 'Close').last().click();
		await publicDraft(page, await saveClassic(page), dir);

		const block = await gutenberg(page);
		await insert(page, { panelsData: fixture() });
		await page.evaluate((title) => {
			wp.data.dispatch('core/editor').editPost({ title });
		}, marker);
		await block.waitFor();
		if (await block.locator('.sop-preview-edit').count())
			await block.locator('.sop-preview-edit').click();
		await swap(page, block, true);
		const id = await saveBlock(page);
		const reload = await gutenberg(page, id);
		const frame = reload.frameLocator('iframe.sop-frame');
		const large = await geometry(page, frame, dir, false, 'Gutenberg desktop');
		await page.setViewportSize(phone);
		const small = await geometry(page, frame, dir, true, 'Gutenberg mobile');
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
		await publicDraft(page, id, dir, { desktop: large, phone: small });
	}
}
