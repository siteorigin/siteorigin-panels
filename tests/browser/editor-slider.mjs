import assert from 'node:assert/strict';
import { cli, mountFixture } from './editor-cli.mjs';
import {
	blockName,
	draft,
	gutenberg,
	insert,
	layout,
	post,
	saveBlock,
	saveClassic,
} from './editor-page.mjs';
import { session, url } from './session.mjs';

const slider = 'SiteOrigin_Widget_LayoutSlider_Widget';
const olderBundle = process.env.WP_TEST_LEGACY_BUNDLE === '1';
const expand = 'full-width-stretch';
const cases = [
	{ outer: '', inside: 'full' },
	{ outer: expand, inside: expand },
	{ outer: '', inside: expand },
];

function documentFor(variants) {
	const doc = { grids: [], grid_cells: [], widgets: [] };
	for (const [grid, { row_stretch, widget, fields }] of variants.entries()) {
		doc.grids.push({ cells: 1, style: { row_stretch } });
		doc.grid_cells.push({ grid, weight: 1 });
		doc.widgets.push({
			...fields,
			panels_info: { class: widget, id: grid, grid, cell: 0, raw: true },
		});
	}
	return doc;
}

function frame(place, inside) {
	const link = (part) => ({
		content:
			'<p style="text-align:center"><a href="/walks/">' + place + ' ' + part + '</a></p>',
	});
	const widget = 'WP_Widget_Custom_HTML';
	const child = documentFor([{ row_stretch: inside, widget, fields: link('Map') }]);
	const data = documentFor([{ row_stretch: 'full', widget, fields: link('Walk') }]);
	data.widgets.push({
		panels_data: child,
		panels_info: {
			class: 'SiteOrigin_Panels_Widgets_Layout',
			id: 1,
			grid: 0,
			cell: 0,
			raw: true,
		},
	});
	return { background: { color: '#2a6f97' }, content: data };
}

function sliderLayouts() {
	return documentFor(
		cases.map(({ outer, inside }) => ({
			widget: slider,
			row_stretch: outer,
			fields: {
				layout: {
					desktop: { padding_sides: '32px', height: '220px' },
					mobile: { padding_sides: '18px' },
				},
				controls: {
					autoplay: false,
					arrows: true,
					pagination: true,
					speed: 125,
					nav_always_show_desktop: true,
					nav_always_show_mobile: true,
				},
				frames: ['Dunes', 'Estuary'].map((place) => frame(place, inside)),
			},
		})),
	);
}

async function measure(host, name, wide, direction, label) {
	const active = host.locator(
		olderBundle
			? '.sow-slider-image.cycle-slide-active:not(.cycle-sentinel)'
			: '.sow-slider-image.sow-current',
	);
	await active.getByText(name + ' Walk', { exact: true }).waitFor();
	const state = await active.evaluate(async (slide) => {
		const track = slide.parentElement;
		for (let i = 0; i < 120; i++) {
			await new Promise(requestAnimationFrame);
			const offset = slide.getBoundingClientRect().left - track.getBoundingClientRect().left;
			if (Math.abs(offset) < 1 && Number(getComputedStyle(slide).opacity) > 0.99) break;
		}
		await new Promise(requestAnimationFrame);
		const viewport = document.documentElement.clientWidth;
		const frame = slide.getBoundingClientRect();
		const slider = track.getBoundingClientRect();
		const rows = Array.from(slide.querySelectorAll('[data-stretch-type]'), (row) => {
			const box = row.getBoundingClientRect();
			const link = row.querySelector('a');
			const hit = link.getBoundingClientRect();
			const top = document.elementFromPoint(hit.x + hit.width / 2, hit.y + hit.height / 2);
			let opacity = 1;
			for (let el = link; el; el = el.parentElement)
				opacity *= Number(getComputedStyle(el).opacity);
			return {
				left: box.left,
				right: box.right,
				text: link.innerText,
				inside:
					hit.left >= Math.max(0, frame.left) - 1 &&
					hit.right <= Math.min(viewport, frame.right) + 1 &&
					hit.top >= Math.max(0, frame.top) - 1 &&
					hit.bottom <= Math.min(document.documentElement.clientHeight, frame.bottom) + 1,
				usable: link.contains(top) && opacity > 0.99,
			};
		});
		return {
			viewport,
			rows,
			frame: frame.width,
			position: frame.left - slider.left,
			direction: getComputedStyle(track).direction,
			color: getComputedStyle(slide).backgroundColor,
			padding: getComputedStyle(slide.querySelector('.sow-slider-image-wrapper')).paddingLeft,
		};
	});
	const trace = label + ' ' + JSON.stringify(state);
	assert.equal(state.direction, direction, trace);
	assert.ok(Math.abs(state.position) < 1, trace);
	assert.equal(state.color, 'rgb(42, 111, 151)', trace);
	if (state.viewport > 800) assert.equal(state.padding, '32px', trace);
	if (wide) assert.ok(Math.abs(state.viewport - state.frame) < 1, trace);
	assert.deepEqual(
		state.rows.map((row) => row.text),
		[name + ' Walk', name + ' Map'],
		trace,
	);
	for (const row of state.rows) {
		assert.ok(Math.abs(row.left) < 1 && Math.abs(row.right - state.viewport) < 1, trace);
		assert.ok(row.inside && row.usable, trace);
	}
}

async function save(t, page, block) {
	await page.setExtraHTTPHeaders({});
	await page.setViewportSize({ width: 1280, height: 950 });
	if (block) await gutenberg(page);
	else await draft(page);
	const id = Number(
		block
			? await page.evaluate(() => wp.data.select('core/editor').getCurrentPostId())
			: await page.locator('#post_ID').inputValue(),
	);
	assert.ok(Number.isInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	assert.ok(
		await page.evaluate(
			({ id, older }) => {
				const widget = window.SiteOriginPanelsConfig.widgets[id];
				return (
					!!widget &&
					widget.installed !== false &&
					(older || !!window.SiteOriginWidgets?.hasWidget(id))
				);
			},
			{ id: slider, older: olderBundle },
		),
		'Enable Widgets Bundle Layout Slider.',
	);
	const data = sliderLayouts();
	let stored;
	if (block) {
		await insert(page, { panelsData: data });
		assert.equal(await saveBlock(page), id);
		stored = await page.evaluate(
			({ raw, name }) =>
				wp.blocks.parse(raw).find((item) => item.name === name).attributes.panelsData,
			{ raw: (await post(page, id)).content.raw, name: blockName },
		);
	} else {
		await page.evaluate((value) => window.soPanelsBuilderView.setData(value), data);
		assert.equal(await saveClassic(page), id);
		stored = await layout(page);
	}
	assert.equal(stored.widgets.length, cases.length);
	for (const widget of stored.widgets) {
		assert.equal(widget.layout.desktop.padding_sides, '32px');
		assert.equal(widget.layout.mobile.padding_sides, '18px');
		assert.deepEqual(
			widget.frames.map((frame) => frame.background.color),
			['#2a6f97', '#2a6f97'],
		);
	}
	return id;
}

export async function checkSliders(t) {
	mountFixture(
		t,
		'so-panels-render-modes.php',
		new URL('./editor-render-modes.php', import.meta.url),
	);
	const page = await session(t, { viewport: { width: 1280, height: 950 } });
	for (const block of [false, true]) {
		const id = await save(t, page, block);
		for (const mode of ['legacy', 'modern'])
			for (const direction of olderBundle ? ['ltr'] : ['ltr', 'rtl']) {
				await page.setExtraHTTPHeaders({
					'X-SO-Render-Test': mode,
					'X-SO-Stretch-Test': direction,
				});
				await page.setViewportSize({ width: 1280, height: 950 });
				await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
				const sliders = page.locator(
					olderBundle
						? '.sow-slider-base:has(.cycle-slide-active)'
						: '.sow-slider-base[data-kind="layout-slider"][data-ready]',
				);
				await sliders.nth(cases.length - 1).waitFor();
				assert.equal(await sliders.count(), cases.length);
				for (const [width, start, next, action] of [
					[1280, 'Dunes', 'Estuary', 'next'],
					[390, 'Estuary', 'Dunes', 'prev'],
				]) {
					await page.setViewportSize({ width, height: 950 });
					for (const [i, { outer }] of cases.entries()) {
						const host = sliders.nth(i);
						const sample = [
							block ? 'Layout block' : 'Classic',
							mode,
							direction,
							width,
							i,
						].join(' ');
						await host.evaluate((el) => el.scrollIntoView({ block: 'center' }));
						await measure(host, start, !!outer, direction, sample);
						await host.locator('[data-action="' + action + '"]').click();
						await measure(host, next, !!outer, direction, sample);
					}
				}
			}
	}
}
