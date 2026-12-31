import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { cli, localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	apply,
	blockName,
	classic,
	clipboardEvent,
	control,
	dialog,
	draft,
	form,
	getBlocks,
	gutenberg,
	insert,
	layout,
	menu,
	open,
	post,
	saveBlock,
	saveClassic,
	textbox,
} from './editor-page.mjs';

const names = ['Rising tide', 'Bright morning', 'Headland', 'High ground'];
const nested = ['Lighthouse', 'Crossing', 'Railway', 'Disused road'];

const item = (title) => ({
	title,
	text: 'Local story',
	panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' },
});
const fixture = (widgets) => ({
	grids: [{ cells: 1 }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets,
});

export async function checkDelayedOrder(t) {
	const page = await session(t);
	const board = await gutenberg(page);
	const panelsData = fixture({ coast: item('Cape'), 0: item('Pier'), 7: item('Ridge') });
	await insert(page, { builder_id: 'coast', panelsData });
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
	const cards = board.locator('.sop-card-main');
	await cards.first().filter({ hasText: 'Pier' }).waitFor();
	// The content is already displayed when WordPress receives the complete
	// entity record. This response changes only the ordering metadata.
	await page.evaluate(async () => {
		const editor = wp.data.select('core/editor');
		const type = editor.getCurrentPostType();
		const post = wp.data
			.select('core')
			.getEntityRecord('postType', type, editor.getCurrentPostId());
		const siteoriginLayoutOrders = [
			{ builderId: 'coast', order: { widgets: ['coast', '7', '0'] } },
		];
		await wp.data
			.dispatch('core')
			.receiveEntityRecords('postType', type, [{ ...post, siteoriginLayoutOrders }]);
	});
	await cards.first().filter({ hasText: 'Cape' }).waitFor();
	assert.match(await cards.nth(1).innerText(), /Ridge/);
	assert.match(await cards.nth(2).innerText(), /Pier/);
	assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, panelsData);
}

export async function checkPendingOrder(t) {
	const page = await session(t);
	await draft(page);
	const source = fixture({ 0: item('Pier'), 1: item('Ridge'), 2: item('Cape') });
	await page.evaluate((value) => {
		const host = document.createElement('div');
		host.id = 'retained-field';
		document.getElementById('post-body-content').prepend(host);
		const root = wp.element.createRoot?.(host);
		const props = {
			value,
			supports: {},
			onChange(layout) {
				props.value = layout;
				window.lateOrders.changes.push(layout);
				render();
			},
		};
		function render() {
			const element = wp.element.createElement(SiteOriginPanels.LayoutField, props);
			if (root) root.render(element);
			else wp.element.render(element, host);
		}
		window.lateOrders = {
			changes: [],
			supply() {
				props.layoutOrder = { widgets: ['2', '0', '1'] };
				render();
			},
		};
		render();
	}, source);
	const cards = page.locator('#retained-field .sop-card-main');
	await cards.first().click();
	const title = textbox(page, 'Title');
	await title.fill('Jetty');
	await page.evaluate(async () => {
		window.lateOrders.supply();
		await new Promise((done) =>
			requestAnimationFrame(() => requestAnimationFrame(() => done(true))),
		);
	});
	assert.equal(await title.inputValue(), 'Jetty');
	assert.ok(await title.evaluate((field) => field === document.activeElement));
	assert.deepEqual(await page.evaluate(() => window.lateOrders.changes), []);
	await control(dialog(page), 'Next widget').click();
	assert.equal(await title.inputValue(), 'Ridge');
	await title.fill('Dune');
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	await cards.first().filter({ hasText: 'Cape' }).waitFor();
	const writes = await page.evaluate(() => window.lateOrders.changes);
	assert.equal(writes.length, 2);
	assert.deepEqual(
		writes[0].widgets.map((widget) => widget.title),
		['Cape', 'Jetty', 'Ridge'],
	);
	assert.deepEqual(
		writes[1].widgets.map((widget) => widget.title),
		['Cape', 'Jetty', 'Dune'],
	);
}

// Use PHP to construct the original document. JSON stringification in JS
// would already move the numeric keys ahead of the named ones. Skip plugins
// only during fixture creation so that no 3.x save filters normalize it.
function seed(t, block, mode = 'keyed') {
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
		if (${mode === 'numbered' ? 'true' : 'false'}) {
			$doc = array(
				'grids'=>array(1=>array('cells'=>1,'label'=>'Hill'),0=>array('cells'=>1,'label'=>'Shore')),
				'grid_cells'=>array(1=>array('grid'=>1,'weight'=>1),0=>array('grid'=>0,'weight'=>1)),
				'widgets'=>array(2=>$make('High ground',1),1=>$make('Rising tide',0),0=>$make('Bright morning',0)),
			);
		}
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
		if ($use_blocks && ${mode === 'menu' ? 'true' : 'false'}) {
			$hidden = $named;
			$hidden['widgets']['east'] = $make('Sheltered cove','hill');
			$content = implode("\\n\\n", array(
				$block(array('panelsData'=>$doc)),
				'<!-- wp:paragraph --><p>Walk beside the sea</p><!-- /wp:paragraph -->',
				$block(array('panelsData'=>$hidden,'metadata'=>array('blockVisibility'=>false))),
				$block(array('builder_id'=>'ridge-map','panelsData'=>$named)),
			));
		}
		if ($use_blocks && ${mode === 'empty' ? 'true' : 'false'}) $content = '';
		$id = wp_insert_post(wp_slash(array(
			'post_type'=>'page','post_status'=>'draft','post_title'=>'Historic waypoints ${marker}','post_content'=>$content,
		)));
		if ($id) {
			update_post_meta($id,'_so_order_fixture','${marker}');
			if (!$use_blocks && ${mode === 'empty' ? 'false' : 'true'}) update_post_meta($id,'panels_data',wp_slash($doc));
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

export async function checkRevisionOrder(t) {
	const { revisions } = localSite(
		"'revisions' => version_compare($GLOBALS['wp_version'], '7.2', '>=') && WP_POST_REVISIONS,",
	);
	if (!revisions) return t.skip('This site lacks the WordPress 7.2 visual revisions editor.');
	const page = await session(t);
	const id = seed(t, true, 'menu');
	const saved = inspect(id, true);
	const paragraph = '<!-- wp:paragraph --><p>Full tide</p><!-- /wp:paragraph -->';
	const count = cli(
		'eval',
		`
			wp_save_post_revision(${id});
			wp_update_post(wp_slash(array('ID'=>${id},'post_content'=>'${paragraph}')));
			wp_save_post_revision(${id});
			echo count(wp_get_post_revisions(${id}));
		`,
		'--skip-plugins',
	);
	assert.ok(Number(count) >= 2);
	const board = await gutenberg(page, id);
	const open = page.getByRole('button', { name: /Open revisions screen/ });
	if (!(await open.isVisible())) {
		const settings = control(page, 'Settings').first();
		if ((await settings.getAttribute('aria-pressed')) !== 'true') await settings.click();
	}
	await open.click();
	const slider = page.getByRole('slider', { name: 'Revision' });
	await slider.waitFor();
	const changes = control(page, 'Show changes');
	async function checkPreview(removed) {
		await page.waitForFunction((removed) => {
			const blocks = wp.data.select('core/block-editor').getBlocks();
			const first = blocks[0]?.attributes.__revisionDiffStatus;
			return removed ? first?.status === 'removed' : blocks.length === 4 && !first;
		}, removed);
		// Core can replace the canvas between the comparison and the
		// selected revision. Match and read the populated document in one
		// operation instead of reading the next frame's blank body.
		const content = await board
			.frameLocator('iframe.sop-frame[aria-busy="false"]')
			.locator('main[data-so-preview]')
			.filter({ hasText: 'High ground' })
			.innerText();
		const order = [names[0], names[1], ...nested, names[3]];
		let previous = -1;
		for (const name of order) {
			const position = content.indexOf(name);
			assert.ok(position > previous, 'Unexpected position of ' + name + ' in ' + content);
			previous = position;
		}
		assert.equal(await board.locator('.sop-preview-edit, .sop-board').count(), 0);
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
	}
	// The newest revision has only a paragraph. Its comparison still
	// displays the previous revision's removed layouts in the old order.
	if ((await changes.getAttribute('aria-pressed')) !== 'true') await changes.click();
	await checkPreview(true);
	await slider.press('Home');
	await changes.click();
	await checkPreview(false);
	assert.equal((await post(page, id)).content.raw, paragraph);
	await control(page, 'Restore').click();
	const undo = control(page.locator('.components-snackbar'), 'Undo');
	await undo.waitFor();
	const restored = (await post(page, id)).content.raw;
	const persisted = inspect(id, true);
	await undo.click();
	await page.waitForFunction(() => {
		const editor = wp.data.select('core/editor');
		return (
			!editor.isSavingPost() &&
			!editor.isEditedPostDirty() &&
			wp.data.select('core/block-editor').getBlocks().length === 1
		);
	});
	assert.equal((await post(page, id)).content.raw, paragraph);
	assert.deepEqual(
		persisted.map((item) => item.order),
		saved.map((item) => item.order),
	);
	assert.equal(persisted[0].doc.widgets.details.panels_data.widgets.line.title, 'Railway');
	assert.equal(persisted[1].doc.widgets.east.title, 'Sheltered cove');
	const hidden = await page.evaluate((raw) => {
		const block = wp.blockSerializationDefaultParser
			.parse(raw)
			.find((item) => item.attrs?.metadata?.blockVisibility === false);
		return block?.innerHTML;
	}, restored);
	assert.equal(hidden, '', 'The hidden sibling remains hidden with no readable copy');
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

export async function checkNumberedRows(t, block) {
	localSite('');
	const page = await session(t);
	const id = seed(t, block, 'numbered');
	const activate = async () => {
		if (!block) {
			await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
			return classic(page);
		}
		const board = await gutenberg(page, id);
		await board.waitFor();
		const edit = board.locator('.sop-preview-edit');
		if (await edit.count()) await edit.click();
		return board;
	};
	const board = await activate();
	await checkCards(board, ['Rising tide', 'Bright morning', 'High ground']);
	await board.locator('.sop-card-main').first().click();
	assert.equal(await textbox(page, 'Title').inputValue(), 'Rising tide');
	await textbox(page, 'Title').fill('Shallow pool');
	await apply(page);
	if (block) await saveBlock(page);
	else await saveClassic(page);
	await checkCards(await activate(), ['Shallow pool', 'Bright morning', 'High ground']);
	const { doc } = inspect(id, block)[0];
	for (const item of Object.values(doc.widgets)) {
		const row = doc.grids[item.panels_info.grid];
		assert.equal(row.label, item.title === 'High ground' ? 'Hill' : 'Shore');
	}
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

export async function checkInterruptedOrder(t) {
	localSite('');
	const page = await session(t);
	const first = await session(t);
	const id = seed(t, false);
	const original = inspect(id, false)[0];
	const path = 'post.php?post=' + id + '&action=edit&siteorigin_panels=1';
	const route = '/siteorigin-panels/v3/autosave';
	const recovery = () =>
		page.evaluate(
			async ({ route, id }) => (await wp.apiFetch({ path: route + '?postId=' + id })).draft,
			{ route, id },
		);

	// Two editing sessions start from the same document. One writes a recovery
	// point and closes without saving. The other changes the layout structure.
	const ready = page.waitForResponse(
		(response) =>
			response.request().method() === 'GET' &&
			decodeURIComponent(response.url()).includes(route),
	);
	await open(page, path);
	const board = classic(page);
	await checkCards(board, names);
	assert.equal((await ready).status(), 200);
	await first.clock.install();
	await open(first, path);
	const before = classic(first);
	await checkCards(before, names);
	await before.locator('.sop-card-main').nth(2).click();
	const pane = dialog(first).locator('[data-so-editor="field"]').first();
	await checkCards(pane, nested);
	await pane.locator('.sop-card-main').first().click();
	await textbox(first, 'Title').fill('Keeper cottage');
	await apply(first);
	await apply(first);
	await first.clock.fastForward(5500);
	await first.locator('input[name="so_panels_autosave_token"]').waitFor({ state: 'attached' });
	await first.close();
	const pending = await recovery();
	assert.equal(pending.stale, false);
	assert.deepEqual(pending.order, original.order);
	assert.equal(
		pending.panelsData.widgets.details.panels_data.widgets.tower.title,
		'Keeper cottage',
	);
	assert.deepEqual(inspect(id, false)[0], original);

	await board.locator('.so-row-move').last().press('ArrowUp');
	const moved = [names[3], names[0], names[1], names[2]];
	await checkCards(board, moved);
	await saveClassic(page);
	await checkCards(board, moved);
	const banner = board.locator('.sop-recovery');
	await banner.getByText(/page has changed since then/).waitFor();
	const stale = await recovery();
	assert.equal(stale.stale, true);
	assert.deepEqual(stale.order, pending.order);
	const [download] = await Promise.all([
		page.waitForEvent('download'),
		control(banner, 'Download copy').click(),
	]);
	const backup = JSON.parse(await readFile(await download.path(), 'utf8'));
	const restored = ['Keeper cottage', ...nested.slice(1)];
	assert.deepEqual(
		backup.widgets.map((widget) => widget.title || widget.panels_info.label),
		names,
	);
	assert.deepEqual(
		backup.widgets[2].panels_data.widgets.map((widget) => widget.title),
		restored,
	);
	assert.deepEqual(backup.custom, original.doc.custom);
	assert.ok(await form(page).isDisabled());
	await control(banner, 'Restore layout').click();
	await control(dialog(page), 'Cancel').click();
	await checkCards(board, moved);
	await control(banner, 'Restore layout').click();
	await control(dialog(page), 'Restore layout').click();
	await checkCards(board, names);
	assert.deepEqual(await layout(page), backup);
	await control(board, 'Undo').click();
	await checkCards(board, moved);
	await control(board, 'Redo').click();
	await checkCards(board, names);
	await saveClassic(page);
	await checkCards(board, names);
	const saved = inspect(id, false)[0].doc;
	assert.deepEqual(
		saved.widgets[2].panels_data.widgets.map((widget) => widget.title),
		restored,
	);
	assert.equal(saved.widgets[2].builder_id, 'nested-waypoints');
	assert.equal(await recovery(), null);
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

// Core writes serialized blocks straight to the clipboard in its options
// menu. Capture only this isolated browser context's write. Older WordPress
// uses an off-screen text area and execCommand instead of the async API.
async function captureMenuWrites(page) {
	await page.addInitScript(() => {
		window.copiedMenu = [];
		Object.defineProperty(navigator, 'clipboard', {
			configurable: true,
			value: { writeText: async (text) => window.copiedMenu.push(text) },
		});
		const exec = document.execCommand;
		document.execCommand = function (command, ...args) {
			if (command.toLowerCase() === 'copy') {
				window.copiedMenu.push(document.activeElement.value);
				return true;
			}
			return exec.call(this, command, ...args);
		};
	});
}

export async function checkMenuOrder(t) {
	localSite('');
	const page = await session(t, { reducedMotion: 'reduce' });
	const id = seed(t, true, 'menu');
	const destination = seed(t, true, 'empty');
	const before = inspect(id, true);
	await captureMenuWrites(page);
	const canvas = async (browser) =>
		(await browser.locator('iframe[name="editor-canvas"]').count())
			? browser.frameLocator('iframe[name="editor-canvas"]')
			: browser;
	const clean = async () => {
		const board = await gutenberg(page, id);
		await board.waitFor();
		const editor = await page.evaluate(() => {
			const store = wp.data.select('core/editor');
			return [store.isEditedPostDirty(), store.hasEditorUndo()];
		});
		assert.deepEqual(editor, [false, false]);
		const blocks = await getBlocks(page);
		assert.deepEqual(
			blocks.map((block) => block.name),
			[blockName, 'core/paragraph', blockName, blockName],
		);
		for (const [i, block] of blocks.filter((item) => item.name === blockName).entries()) {
			assert.ok(block.isValid);
			assert.deepEqual(block.attributes.panelsData, before[i].doc);
			assert.deepEqual(block.attributes.soLayoutOrder, before[i].order);
		}
		return blocks;
	};
	const original = await clean();
	const embedded = await page.evaluate(() => {
		const [layout] = wp.data.select('core/block-editor').getBlocks();
		const block = window.SiteOriginPanels.fromBlocks([layout]);
		return block.attributes.panelsData.widgets[0].panels_data;
	});
	assert.deepEqual(
		embedded.widgets.map((item) => item.title || item.panels_info.label),
		names,
	);
	assert.deepEqual(
		embedded.widgets[2].panels_data.widgets.map((item) => item.title),
		nested,
	);
	assert.deepEqual(await getBlocks(page), original);
	const neighbour = 'Walk above the dunes';
	await page.evaluate(
		({ clientId, content }) => {
			wp.data.dispatch('core/block-editor').updateBlockAttributes(clientId, { content });
		},
		{ clientId: original[1].clientId, content: neighbour },
	);
	await saveBlock(page);
	assert.deepEqual(inspect(id, true), before);
	const checkSource = () => {
		const content = cli('post', 'get', String(id), '--field=post_content');
		assert.ok(!content.includes('soLayoutOrder'));
		assert.ok(content.includes(neighbour));
	};
	checkSource();
	const blocks = await clean();
	const writer = await canvas(page);
	const select = async () => {
		const ids = blocks.map((block) => block.clientId);
		await page.evaluate((id) => wp.data.dispatch('core/block-editor').selectBlock(id), ids[0]);
		await writer.locator('[data-so-layout-owner]').first().focus();
		await page.evaluate(async (ids) => {
			wp.data.dispatch('core/block-editor').multiSelect(ids[0], ids[3]);
			await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
		}, ids);
		assert.deepEqual(
			await page.evaluate(() =>
				wp.data.select('core/block-editor').getSelectedBlockClientIds(),
			),
			ids,
		);
		const toolbar = page.locator('.block-editor-block-toolbar:visible').first();
		await toolbar
			.getByRole('button', { name: /^(More options|Options)$/ })
			.first()
			.click();
		const popup = page
			.getByRole('menu')
			.filter({ has: page.getByRole('menuitem', { name: /^Copy(?! styles)/ }) })
			.first();
		await popup.waitFor();
		return popup;
	};
	const popup = await select();
	const cut = popup.getByRole('menuitem', { name: /^Cut/ });
	const supportsCut = (await cut.count()) > 0;
	await popup
		.getByRole('menuitem', { name: /^Copy(?! styles)/ })
		.first()
		.click();
	await page.waitForFunction(() => window.copiedMenu.length === 1);
	const copied = await page.evaluate(() => window.copiedMenu[0]);
	assert.ok(copied.includes('soLayoutOrder') && copied.includes(neighbour));
	assert.deepEqual(await getBlocks(page), blocks);
	if (supportsCut) {
		await select();
		await cut.click();
		await page.waitForFunction(
			() =>
				window.copiedMenu.length === 2 &&
				wp.data.select('core/block-editor').getBlockCount() < 2,
		);
		assert.equal(await page.evaluate(() => window.copiedMenu[1]), copied);
		await control(page, 'Undo').first().click();
		await page.waitForFunction(() => wp.data.select('core/block-editor').getBlockCount() === 4);
		assert.deepEqual(await getBlocks(page), blocks);
	}
	checkSource();

	const target = await session(t, { reducedMotion: 'reduce' });
	await gutenberg(target, destination);
	const key = await target.evaluate(() => {
		const paragraph = wp.blocks.createBlock('core/paragraph');
		wp.data.dispatch('core/block-editor').insertBlocks([paragraph]);
		return paragraph.clientId;
	});
	const field = (await canvas(target)).locator('[data-block="' + key + '"]');
	await field.focus();
	assert.ok((await clipboardEvent(field, 'paste', { 'text/plain': copied })).prevented);
	const verify = async () => {
		await target.waitForFunction(
			() => wp.data.select('core/block-editor').getBlockCount() === 4,
		);
		const pasted = await getBlocks(target);
		assert.deepEqual(
			pasted.map((block) => block.name),
			blocks.map((block) => block.name),
		);
		const [first, text, hidden, last] = pasted.map((block) => block.attributes);
		assert.equal(text.content, neighbour);
		for (const attrs of [first, hidden, last]) {
			assert.equal(attrs.soLayoutOrder, undefined);
			for (const part of ['grids', 'grid_cells', 'widgets'])
				assert.ok(Array.isArray(attrs.panelsData[part]));
		}
		assert.deepEqual(
			first.panelsData.widgets.map((item) => item.title || item.panels_info.label),
			names,
		);
		assert.deepEqual(
			first.panelsData.widgets[2].panels_data.widgets.map((item) => item.title),
			nested,
		);
		assert.equal(hidden.metadata.blockVisibility, false);
		assert.equal(hidden.panelsData.widgets[0].title, 'Sheltered cove');
		assert.equal(last.builder_id, 'ridge-map');
		assert.equal(last.panelsData.widgets[0].title, 'East ridge');
	};
	await verify();
	await saveBlock(target);
	await gutenberg(target, destination);
	await verify();
	const inactive = cli(
		'eval',
		`
		$raw = get_post_field('post_content',${destination},'raw');
		if (strpos($raw, 'soLayoutOrder') !== false) throw new RuntimeException('Copy marker in post');
		echo do_blocks($raw);
	`,
		'--skip-plugins',
	);
	assert.match(inactive, /Rising tide[\s\S]*Bright morning[\s\S]*Lighthouse[\s\S]*East ridge/);
	assert.ok(!inactive.includes('Sheltered cove'));
	assert.ok(inactive.includes(neighbour));
}

function attachCloneMaps(id) {
	const result = cli(
		'eval',
		`
		$id = ${id};
		$doc = get_post_meta($id, 'panels_data', true);
		$map = (object) array('fr' => (object) array(), 'en' => (object) array(0 => 'Coast'), 'ar' => array());
		$doc['custom']['map'] = $map;
		$doc['widgets']['dawn']['languages'] = $map;
		$doc['widgets']['details']['panels_data']['widgets']['tower']['languages'] = $map;
		$encoded = wp_json_encode($doc);
		$plain = json_decode($encoded, true);
		update_post_meta($id, 'panels_data', wp_slash($plain));
		$types = SiteOrigin\\Panels\\ClassicMaps::capture($plain, $encoded);
		if ($types && SiteOrigin\\Panels\\ClassicMaps::store($id, $plain, $types)) echo 'stored';
	`,
	);
	assert.equal(result, 'stored');
}

function checkCloneMaps(doc) {
	const maps = { fr: {}, en: { 0: 'Coast' }, ar: [] };
	assert.deepEqual(doc.custom.map, maps);
	assert.deepEqual(doc.widgets[0].languages, maps);
	assert.deepEqual(doc.widgets[2].panels_data.widgets[0].languages, maps);
}

export async function checkCodeOrder(t) {
	localSite('');
	const page = await session(t, { reducedMotion: 'reduce' });
	const id = seed(t, true, 'menu');
	const before = inspect(id, true);
	const board = await gutenberg(page, id);
	await board.waitFor();
	const edit = board.locator('.sop-preview-edit');
	if (await edit.count()) await edit.click();
	await checkCards(board, names);
	await board.locator('.sop-card-main').nth(1).click();
	const title = 'Late morning';
	await textbox(page, 'Title').fill(title);
	await apply(page);
	const first = (await getBlocks(page))[0].attributes;
	assert.equal(first.panelsData.widgets[0].title, title);

	const mode = (name) =>
		page.evaluate((name) => {
			const editor = wp.data.dispatch('core/editor');
			(editor.switchEditorMode
				? editor
				: wp.data.dispatch('core/edit-post')
			).switchEditorMode(name);
		}, name);
	const code = page.locator('textarea.editor-post-text-editor');
	await mode('text');
	try {
		const value = await code.inputValue();
		assert.ok(value.includes('Walk beside the sea') && value.includes(title));
		await code.fill(value.replace('Walk beside the sea', 'On the pier'));
		await control(page, 'Exit code editor').click();
	} finally {
		if (await code.isVisible()) await mode('visual');
	}
	await page.waitForFunction(() => {
		const blocks = wp.data.select('core/block-editor').getBlocks();
		return blocks.length === 4 && wp.blocks.serialize(blocks[1]).includes('On the pier');
	});
	const parsed = await getBlocks(page);
	assert.deepEqual(parsed[0].attributes.panelsData, first.panelsData);
	assert.deepEqual(parsed[0].attributes.soLayoutOrder, first.soLayoutOrder);
	// Updating a different block makes core serialize the parsed document
	// instead of reusing the raw string from the code editor.
	await page.evaluate((id) => {
		wp.data
			.dispatch('core/block-editor')
			.updateBlockAttributes(id, { content: 'On the sunny pier' });
	}, parsed[1].clientId);
	await saveBlock(page);
	const saved = inspect(id, true);
	assert.deepEqual(
		saved.map(({ order }) => order),
		before.map(({ order }) => order),
	);
	assert.equal(saved[0].doc.widgets[0].title, title);
	assert.deepEqual(saved.slice(1), before.slice(1));
	const raw = cli('post', 'get', String(id), '--field=post_content');
	assert.ok(raw.includes('On the sunny pier') && !raw.includes('soLayoutOrder'));
	await gutenberg(page, id);
	await board.waitFor();
	const [restored] = await getBlocks(page);
	assert.deepEqual(restored.attributes.panelsData, saved[0].doc);
	assert.deepEqual(restored.attributes.soLayoutOrder, before[0].order);
	assert.equal(
		await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
		false,
	);
}

export async function checkClonedOrder(t) {
	localSite('');
	const page = await session(t);
	const id = seed(t, false);
	const destination = seed(t, false, 'empty');
	attachCloneMaps(id);
	const title = cli('post', 'get', String(id), '--field=post_title');
	const before = inspect(id, false);
	await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	const board = classic(page);
	const modal = dialog(page);
	await page.evaluate(() => {
		wp.hooks.addFilter(
			'siteorigin.panels.libraryActions',
			'test/portable',
			(node, { layout }) => {
				window.exportedCopy = structuredClone(layout);
				layout.custom.code = 'changed';
				return node;
			},
		);
	});
	await menu(board, 'More layout actions', 'Layouts and import');
	await control(modal, 'Cancel').click();
	const exported = await page.evaluate(() => window.exportedCopy);
	assert.equal(exported.custom.code, '007');
	checkCloneMaps(exported);
	assert.deepEqual(
		exported.widgets.map((widget) => widget.title || widget.panels_info.label),
		names,
	);
	assert.deepEqual(
		exported.widgets[2].panels_data.widgets.map((widget) => widget.title),
		nested,
	);
	assert.equal((await layout(page)).custom.code, '007');
	assert.ok(await form(page).isDisabled());
	await open(page, 'post.php?post=' + destination + '&action=edit&siteorigin_panels=1');
	await control(board, 'Layouts').click();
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
	checkCloneMaps(data);
	assert.deepEqual(
		data.widgets[2].panels_data.widgets.map((item) => item.title),
		nested,
	);
	await saveClassic(page);
	await checkCards(board, names);
	checkCloneMaps(await layout(page));
	assert.deepEqual(inspect(id, false), before);
	assert.deepEqual(inspect(destination, false)[0].order, []);
}
