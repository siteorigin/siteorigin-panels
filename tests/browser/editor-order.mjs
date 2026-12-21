import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	apply,
	blockName,
	classic,
	control,
	dialog,
	form,
	getBlocks,
	gutenberg,
	layout,
	open,
	post,
	saveBlock,
	saveClassic,
	textbox,
} from './editor-page.mjs';

const names = ['Rising tide', 'Bright morning', 'Headland', 'High ground'];
const nested = ['Lighthouse', 'Crossing', 'Railway', 'Disused road'];

// Use PHP to construct the original document. JSON stringification in JS
// would already move the numeric keys ahead of the named ones. Skip plugins
// only during fixture creation so that no 3.x save filters normalize it.
function seed(t, block, empty = false) {
	const marker = randomUUID();
	const id = Number(
		cli(
			'eval',
			`
		$make = static function($name, $grid, $cell = 0) {
			return array(
				'title' => $name, 'text' => 'A walk past ' . $name, 'filter' => true,
				'panels_info' => array('class' => 'WP_Widget_Text', 'grid' => $grid, 'cell' => $cell, 'widget_id' => sanitize_title($name))
			);
		};
		$inner = array(
			'grids' => array('inlet' => array('cells' => 1)),
			'grid_cells' => array('main' => array('grid' => 'inlet', 'weight' => 1)),
			'widgets' => array(
				'tower' => $make('Lighthouse','inlet'), 0 => $make('Crossing','inlet'),
				'line' => $make('Railway','inlet'), 42 => $make('Disused road','inlet'),
			),
		);
		$details = array(
			'builder_id' => 'nested-waypoints',
			'panels_data' => $inner,
			'panels_info' => array('class'=>'SiteOrigin_Panels_Widgets_Layout','grid'=>'岬','cell'=>1,'label'=>'Headland'),
		);
		$doc = array(
			'grids' => array('岬' => array('cells'=>2,'label'=>'Bay'),4=>array('cells'=>1,'label'=>'Hill')),
			'grid_cells' => array(
				'west'=>array('grid'=>'岬','weight'=>0.45), 7=>array('grid'=>'岬','weight'=>0.55),
				'high'=>array('grid'=>4,'weight'=>1),
			),
			'widgets' => array(
				'dawn'=>$make('Rising tide','岬'),0=>$make('Bright morning','岬'),
				'details'=>$details,38=>$make('High ground',4),
			),
			'custom' => array('language'=>'fr','code'=>'007','empty'=>''),
		);
		$named = array(
			'grids'=>array('hill'=>array('cells'=>1)),
			'grid_cells'=>array(9=>array('grid'=>'hill','weight'=>1)),
			'widgets'=>array('east'=>$make('East ridge','hill'),'west'=>$make('West ridge','hill')),
		);
		$block = static function($attrs){
			return serialize_block(array(
				'blockName'=>'siteorigin-panels/layout-block','attrs'=>$attrs,
				'innerBlocks'=>array(),'innerHTML'=>'','innerContent'=>array(),
			));
		};
		$use_blocks = ${block ? 'true' : 'false'};
		$content = $use_blocks ? $block(array('panelsData'=>$doc)) . "\\n\\n" . $block(array('builder_id'=>'ridge-map','panelsData'=>$named)) : '';
		$id = wp_insert_post(wp_slash(array(
			'post_type'=>'page','post_status'=>'draft','post_title'=>'Historic waypoints ${marker}','post_content'=>$content,
		)));
		if ($id) {
			update_post_meta($id,'_so_order_fixture','${marker}');
			if (!$use_blocks && ${empty ? 'false' : 'true'}) update_post_meta($id,'panels_data',wp_slash($doc));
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
			if (get_post_meta($id,'_so_order_fixture',true)==='${marker}' && get_post_status($id)==='draft' && wp_delete_post($id,true)) echo 'removed';
		`,
		);
		assert.equal(result, 'removed');
	});
	return id;
}

function inspect(id, block) {
	return JSON.parse(
		cli(
			'eval',
			`
		$docs=array();
		if (${block ? 'true' : 'false'}) {
			foreach (parse_blocks(get_post_field('post_content',${id},'raw')) as $block)
				if (($block['blockName']??'')==='siteorigin-panels/layout-block') $docs[]=$block['attrs']['panelsData'];
		} else {
			$docs[]=get_post_meta(${id},'panels_data',true);
		}
		$result=array();
		foreach ($docs as $doc) $result[]=array('order'=>SiteOrigin\\Panels\\Layout::order($doc),'doc'=>$doc);
		echo wp_json_encode($result);
	`,
		),
	);
}

async function checkCards(board, titles) {
	const cards = board.locator('.sop-card-main');
	await cards.nth(titles.length - 1).waitFor();
	assert.equal(await cards.count(), titles.length);
	for (const [i, title] of titles.entries())
		assert.ok(
			(await cards.nth(i).textContent()).includes(title),
			'Card ' + i + ' must show ' + title,
		);
}

async function editFromPreview(page, board, index, before, after) {
	await control(board, 'Live editor').click();
	const modal = dialog(page);
	const item = modal
		.frameLocator('iframe.sop-frame')
		.locator('.so-panel[data-index="' + index + '"][data-so-edit]');
	await item.getByText(before, { exact: true }).waitFor();
	await item.click();
	assert.equal(await textbox(page, 'Title').inputValue(), before);
	await textbox(page, 'Title').fill(after);
	await apply(page);
	await item.getByText(after, { exact: true }).waitFor();
	await control(modal, 'Close').last().click();
}

export async function checkStoredOrder(t, block) {
	localSite('');
	const page = await session(t);
	const id = seed(t, block);
	const original = inspect(id, block);
	assert.deepEqual(original[0].order.widgets, ['dawn', '0', 'details', '38']);
	assert.deepEqual(original[0].order.nested.details.widgets, ['tower', '0', 'line', '42']);
	async function activate() {
		if (!block) {
			await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
			const board = classic(page);
			await board.waitFor();
			assert.ok(await form(page).isDisabled());
			return [board];
		}
		const first = await gutenberg(page, id);
		await first.waitFor();
		const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
			? page.frameLocator('iframe[name="editor-canvas"]')
			: page;
		const second = canvas.locator('[data-so-editor="block"]').nth(1);
		for (const current of [first, second]) {
			await current.waitFor();
			const edit = current.locator('.sop-preview-edit');
			if (await edit.count()) await edit.click();
		}
		return [first, second];
	}
	let [board, other] = await activate();
	await checkCards(board, names);
	if (block) {
		await checkCards(other, ['East ridge', 'West ridge']);
		await editFromPreview(page, other, 'west', 'West ridge', 'Sheltered ridge');
	}
	await editFromPreview(page, board, '1', names[1], 'Morning walk');
	await board.locator('.sop-card-main').nth(2).click();
	const pane = dialog(page).locator('[data-so-editor="field"]').first();
	await checkCards(pane, nested);
	await pane.locator('.sop-card-main').nth(2).click();
	await textbox(page, 'Title').fill('Restored line');
	await apply(page);
	await apply(page);
	const updated = block
		? (await getBlocks(page)).find((item) => item.name === blockName).attributes.panelsData
		: await layout(page);
	assert.equal(updated.widgets[0].title, 'Morning walk');
	assert.equal(updated.widgets.dawn.title, names[0]);
	assert.equal(updated.widgets.details.builder_id, 'nested-waypoints');
	assert.equal(updated.widgets.details.panels_data.widgets.line.title, 'Restored line');
	if (block) {
		await page.evaluate(() =>
			wp.data
				.dispatch('core/block-editor')
				.insertBlocks(
					wp.blocks.createBlock('core/paragraph', { content: 'Above the map' }),
					0,
				),
		);
		await saveBlock(page);
	} else await saveClassic(page);
	const after = inspect(id, block);
	assert.deepEqual(
		after.map((item) => item.order),
		original.map((item) => item.order),
	);
	assert.deepEqual(after[0].doc.custom, original[0].doc.custom);
	assert.equal(after[0].doc.widgets[0].title, 'Morning walk');
	assert.equal(after[0].doc.widgets.details.panels_data.widgets.line.title, 'Restored line');
	assert.equal(after[0].doc.widgets.details.builder_id, 'nested-waypoints');
	if (block) assert.equal(after[1].doc.widgets.west.title, 'Sheltered ridge');

	[board, other] = await activate();
	await checkCards(board, [names[0], 'Morning walk', names[2], names[3]]);
	if (block) await checkCards(other, ['East ridge', 'Sheltered ridge']);
	await board.locator('.so-row-move').last().press('ArrowUp');
	await checkCards(board, [names[3], names[0], 'Morning walk', names[2]]);
	if (block) await saveBlock(page);
	else await saveClassic(page);
	const moved = inspect(id, block);
	const result = moved[0].doc;
	for (const key of ['grids', 'grid_cells', 'widgets'])
		assert.ok(Array.isArray(result[key]), key);
	assert.deepEqual(
		result.grids.map((row) => row.label),
		['Hill', 'Bay'],
	);
	assert.deepEqual(
		result.widgets.map((item) => item.panels_info.grid),
		[0, 1, 1, 1],
	);
	assert.equal(result.widgets[3].builder_id, 'nested-waypoints');
	assert.deepEqual(
		result.widgets[3].panels_data.widgets.map((item) => item.title),
		[nested[0], nested[1], 'Restored line', nested[3]],
	);
	if (block) assert.deepEqual(moved[1], after[1]);
}

export async function checkDuplicateOrder(t) {
	localSite('');
	const page = await session(t);
	const id = seed(t, true);
	const initial = inspect(id, true);
	async function show() {
		const first = await gutenberg(page, id);
		await first.waitFor();
		const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
			? page.frameLocator('iframe[name="editor-canvas"]')
			: page;
		return canvas.locator('[data-so-editor="block"]');
	}
	async function activate(boards, index, titles) {
		const current = boards.nth(index);
		await current.waitFor();
		const edit = current.locator('.sop-preview-edit');
		if (await edit.count()) await edit.click();
		await checkCards(current, titles);
		return current;
	}
	const boards = await show();
	const ridge = ['East ridge', 'West ridge'];
	await activate(boards, 0, names);
	async function duplicateBlock(index) {
		await page.evaluate(
			({ index, name }) => {
				const source = wp.data
					.select('core/block-editor')
					.getBlocks()
					.filter((block) => block.name === name)[index];
				const dispatch = wp.data.dispatch('core/block-editor');
				if (dispatch.duplicateBlocks) dispatch.duplicateBlocks([source.clientId], true);
				else dispatch.insertBlocks(wp.blocks.cloneBlock(source), index + 1);
			},
			{ index, name: blockName },
		);
	}
	await duplicateBlock(0);
	await activate(boards, 1, names);
	await activate(boards, 2, ridge);
	await duplicateBlock(2);
	await activate(boards, 3, ridge);
	await saveBlock(page);
	const copied = inspect(id, true);
	assert.equal(copied.length, 4);
	assert.deepEqual(copied[0].order, initial[0].order);
	assert.deepEqual(copied[2].order, initial[1].order);
	assert.deepEqual(copied[1].order, copied[0].order);
	assert.deepEqual(copied[3].order, copied[2].order);

	// Save again without reloading. WordPress can continue exposing the
	// original objects, even when server-side widget updates changed fields.
	const changedNames = [names[0], 'Walking path', ...names.slice(2)];
	const changedRidge = [ridge[0], 'Western hills'];
	for (const [index, prior, title] of [
		[1, names, changedNames[1]],
		[3, ridge, changedRidge[1]],
	]) {
		const board = await activate(boards, index, prior);
		await board.locator('.sop-card-main').nth(1).click();
		await textbox(page, 'Title').fill(title);
		await apply(page);
	}
	await page.evaluate(() =>
		wp.data
			.dispatch('core/block-editor')
			.insertBlocks(
				wp.blocks.createBlock('core/paragraph', { content: 'Before the two pairs' }),
				0,
			),
	);
	await saveBlock(page);
	const sameSession = inspect(id, true);
	assert.equal(sameSession[1].doc.widgets[0].title, changedNames[1]);
	assert.equal(sameSession[3].doc.widgets.west.title, changedRidge[1]);
	assert.deepEqual(sameSession[0], copied[0]);
	assert.deepEqual(sameSession[2], copied[2]);

	const reopened = await show();
	await activate(reopened, 0, names);
	await activate(reopened, 2, ridge);
	await activate(reopened, 3, changedRidge);
	const duplicate = await activate(reopened, 1, changedNames);
	await duplicate.locator('.sop-card-main').nth(2).click();
	const inner = dialog(page).locator('[data-so-editor="field"]').first();
	await checkCards(inner, nested);
	await inner.locator('.sop-card-main').first().click();
	await textbox(page, 'Title').fill('Island lantern');
	await apply(page);
	await apply(page);
	await saveBlock(page);
	const changed = inspect(id, true);
	assert.deepEqual(changed[0], copied[0]);
	assert.deepEqual(changed[2], copied[2]);
	assert.deepEqual(changed[3], sameSession[3]);
	const rendered = (await post(page, id)).content.rendered;
	const ids = await page.evaluate((markup) => {
		const template = document.createElement('template');
		template.innerHTML = markup;
		return [...template.content.querySelectorAll('.panel-layout[id],.so-panel[id]')].map(
			(node) => node.id,
		);
	}, rendered);
	assert.ok(ids.length > 4);
	assert.deepEqual(
		ids.filter((key, i) => ids.indexOf(key) !== i),
		[],
		'Each rendered layout and widget needs a distinct ID.',
	);
	const latest = await show();
	for (const index of [0, 1]) {
		const board = await activate(latest, index, index === 0 ? names : changedNames);
		await board.locator('.sop-card-main').nth(2).click();
		await checkCards(inner, index === 0 ? nested : ['Island lantern', ...nested.slice(1)]);
		await control(dialog(page), 'Cancel').click();
	}
}

export async function checkClonedOrder(t) {
	localSite('');
	const page = await session(t);
	const id = seed(t, false);
	const destination = seed(t, false, true);
	const title = cli('post', 'get', String(id), '--field=post_title');
	const before = inspect(id, false);
	await open(page, 'post.php?post=' + destination + '&action=edit&siteorigin_panels=1');
	const board = classic(page);
	await control(board, 'Layouts').click();
	const modal = dialog(page);
	await control(modal, 'Import file').click();
	const incomplete = structuredClone(before[0].doc);
	delete incomplete.widgets.details;
	await modal.locator('input[type="file"]').setInputFiles({
		name: 'partial-layout.json',
		mimeType: 'application/json',
		buffer: Buffer.from(JSON.stringify(incomplete)),
	});
	await modal.getByRole('alert').waitFor();
	assert.ok(await form(page).isDisabled());
	await control(modal, 'Cancel').click();
	await control(board, 'Layouts').click();
	await modal.getByRole('combobox', { name: 'Browse layouts' }).selectOption('clone_page');
	const search = modal.getByRole('searchbox', { name: 'Search layouts' });
	await search.fill(title);
	await search.press('Enter');
	await modal.getByText(title, { exact: true }).click();
	await modal.getByText('2 rows · 4 widgets', { exact: true }).waitFor();
	await control(modal, 'Insert').click();
	await checkCards(board, names);
	const data = await layout(page);
	assert.ok(
		Array.isArray(data.grids) && Array.isArray(data.grid_cells) && Array.isArray(data.widgets),
	);
	assert.equal(data.widgets[2].builder_id, 'nested-waypoints');
	assert.deepEqual(
		data.widgets[2].panels_data.widgets.map((item) => item.title),
		nested,
	);
	await saveClassic(page);
	await checkCards(board, names);
	assert.deepEqual(inspect(id, false), before);
	assert.deepEqual(inspect(destination, false)[0].order, []);
}
