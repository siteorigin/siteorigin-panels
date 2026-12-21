import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, localSite } from './editor-cli.mjs';
import { session, url } from './session.mjs';
import {
	apply,
	blockName,
	classic,
	control,
	dialog,
	getBlocks,
	gutenberg,
	layout,
	menu,
	open,
	saveBlock,
	saveClassic,
	saveConversion,
	textbox,
} from './editor-page.mjs';

const parts = ['Headland', 'Harbour', 'Harbour after editing'];
const dormant = 'Dormant lighthouse';
const placement = (id, grid = 0, name = 'WP_Widget_Text') => ({
	class: name,
	grid,
	cell: 0,
	id,
	widget_id: 'coast-' + id,
});
const row = { cells: 1 };
const cell = { grid: 0, weight: 1 };

function source(encoded, widgetClass) {
	const inner = {
		grids: [row],
		grid_cells: [cell],
		widgets: [
			{ title: dormant, text: 'Under the quay', filter: true, info: placement(20) },
			{ title: parts[1], text: 'Beyond the rocks', filter: true, panels_info: placement(21) },
		],
	};
	return {
		grids: [row, row],
		grid_cells: [cell, { ...cell, grid: 1 }],
		widgets: [
			{ title: parts[0], text: 'Above the shore', filter: true, info: placement(1) },
			{
				builder_id: 'harbour',
				panels_data: encoded ? JSON.stringify(inner) : inner,
				panels_info: placement(2, 1, widgetClass),
			},
		],
	};
}

// Seed the saved bytes independently of Page Builder's current save filters.
function seed(t, block, widgetClass) {
	const marker = randomUUID();
	const data = Buffer.from(JSON.stringify(source(block, widgetClass))).toString('base64');
	const id = Number(
		cli(
			'eval',
			`
		$doc=json_decode(base64_decode('${data}'),true);
		$block=${block ? 'true' : 'false'};
		$content=$block?serialize_block(array(
			'blockName'=>'siteorigin-panels/layout-block','attrs'=>array('panelsData'=>$doc),
			'innerBlocks'=>array(),'innerHTML'=>'','innerContent'=>array(),
		)):'';
		$id=wp_insert_post(wp_slash(array(
			'post_type'=>'page','post_status'=>'draft','post_title'=>'Hidden placements ${marker}','post_content'=>$content,
		)));
		if($id){
			update_post_meta($id,'_so_nested_fixture','${marker}');
			if(!$block)update_post_meta($id,'panels_data',wp_slash($doc));
		}
		echo $id;
	`,
			'--skip-plugins',
		),
	);
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => {
		const result = cli(
			'eval',
			`
			$id=${id};
			if(get_post_meta($id,'_so_nested_fixture',true)==='${marker}' && get_post_status($id)==='draft' && wp_delete_post($id,true)) echo 'removed';
		`,
		);
		assert.equal(result, 'removed');
	});
	return id;
}

const flatten = (blocks) => blocks.flatMap((item) => [item, ...flatten(item.innerBlocks)]);
const child = (widget) =>
	typeof widget.panels_data === 'string' ? JSON.parse(widget.panels_data) : widget.panels_data;
function preserved(data, count, widgetClass) {
	const layouts = data.widgets.filter((item) => item.panels_data);
	assert.equal(layouts.length, count);
	assert.equal(new Set(layouts.map((item) => item.builder_id)).size, count);
	for (const item of layouts) {
		assert.equal(item.panels_info.class, widgetClass);
		const inner = child(item);
		assert.equal(inner.widgets.length, 2);
		const [old, sibling] = inner.widgets;
		assert.equal(old.title, dormant);
		assert.equal(old.text, 'Under the quay');
		assert.equal(old.info.widget_id, 'coast-20');
		assert.ok(old.panels_info == null);
		assert.equal(sibling.title, parts[2]);
		assert.equal(sibling.panels_info.widget_id, 'coast-21');
	}
}

async function visible(root, title, count = 1) {
	await root.getByText(title, { exact: true }).first().waitFor();
	assert.equal(await root.getByText(title, { exact: true }).count(), count);
	const text = await root.locator('body').textContent();
	assert.ok(!text.includes(dormant));
	assert.ok(!text.includes('Under the quay'));
}

async function editMode(board) {
	await board.waitFor();
	await board
		.getByText(/nested widgets that were hidden/)
		.first()
		.waitFor();
	const toggle = board.locator('.sop-preview-edit');
	if (await toggle.count()) await toggle.click();
}

export async function checkHidden(t, block, widgetClass = 'SiteOrigin_Panels_Widgets_Layout') {
	localSite('');
	const id = seed(t, block, widgetClass);
	const page = await session(t, {
		viewport: { width: 1480, height: 950 },
		reducedMotion: 'reduce',
	});
	const original = async () => {
		if (block) return gutenberg(page, id);
		await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		return classic(page);
	};
	const board = await original();
	await editMode(board);
	if (block) {
		// A visible page itself becomes the child of a new Layout Builder
		// when grouped with other content. Keep that page's first widget
		// visible while retaining the hidden record one level below it.
		const regrouped = await page.evaluate((name) => {
			const original = wp.data.select('core/block-editor').getBlocks()[0];
			const converted = window.SiteOriginPanels.fromBlocks([
				{
					name,
					attributes: { panelsData: original.attributes.panelsData },
					innerBlocks: [],
				},
			]);
			return converted.attributes.panelsData.widgets[0].panels_data;
		}, blockName);
		assert.equal(regrouped.widgets[0].panels_info.widget_id, 'coast-1');
		const retained = child(regrouped.widgets[1]).widgets[0];
		assert.equal(retained.info.widget_id, 'coast-20');
		assert.equal(retained.panels_info, undefined);
	}
	const link = board.getByRole('link', { name: /Recover hidden widgets/ });
	assert.equal(
		await link.getAttribute('href'),
		await page.evaluate(() => window.SiteOriginPanelsConfig.toolsUrl),
	);
	assert.ok((await board.locator('.sop-card-main').first().textContent()).includes(parts[0]));
	await control(board, 'Live editor').click();
	const modal = dialog(page);
	await visible(modal.frameLocator('iframe.sop-frame'), parts[1]);
	await control(modal, 'Close').last().click();
	await board.locator('.sop-card-main').nth(1).click();
	const nested = modal.locator('[data-so-editor="field"]').first();
	await nested.getByText(/structure of this nested layout is locked/).waitFor();
	assert.equal(await nested.locator('.sop-card-main').count(), 1);
	assert.ok(!(await nested.textContent()).includes(dormant));
	assert.equal(await control(nested, 'Add row').count(), 0);
	await control(nested, 'Live editor').click();
	await visible(modal.frameLocator('iframe.sop-frame'), parts[1]);
	await control(modal, 'Close').last().click();
	await nested.locator('.sop-card-main').click();
	assert.equal(await textbox(page, 'Title').inputValue(), parts[1]);
	await textbox(page, 'Title').fill(parts[2]);
	await apply(page);
	await nested.getByText(parts[2], { exact: true }).first().waitFor();
	await apply(page);
	const current = async () =>
		block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
	preserved(await current(), 1, widgetClass);
	await menu(board, 'Row 2 actions', 'Duplicate row');
	preserved(await current(), 2, widgetClass);
	if (block) await saveBlock(page);
	else await saveClassic(page);
	await page.goto(url('?page_id=' + id + '&preview=true'));
	await visible(page, parts[0]);
	await visible(page, parts[2], 2);
	const loaded = await original();
	await editMode(loaded);
	preserved(await current(), 2, widgetClass);
	let ready = loaded;
	if (!block) {
		await menu(loaded, 'More layout actions', 'Convert to Layout block');
		await apply(page);
		ready = await saveConversion(page, id);
		await editMode(ready);
	}
	await menu(ready, 'More layout actions', 'Convert to WordPress blocks');
	await apply(page);
	const checkConversion = async () => {
		const all = flatten(await getBlocks(page));
		const saved = all.filter((item) => item.name === blockName);
		assert.equal(saved.length, 2);
		for (const item of saved) preserved(item.attributes.panelsData, 1, widgetClass);
		assert.ok(
			!all.some(
				(item) =>
					item.name !== blockName && JSON.stringify(item.attributes).includes(dormant),
			),
		);
	};
	await checkConversion();
	await saveBlock(page);
	await gutenberg(page, id);
	await checkConversion();
	await page.goto(url('?page_id=' + id + '&preview=true'));
	await visible(page, parts[0]);
	await visible(page, parts[2], 2);
}
