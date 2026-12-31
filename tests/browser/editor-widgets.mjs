import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import {
	control,
	clipboardEvent,
	dialog,
	focused,
	textbox,
	apply,
	layout,
	addText,
	classic,
	draft,
	saveClassic,
	gutenberg,
	getBlocks,
	insert,
	saveBlock,
	whileValidating,
} from './editor-page.mjs';

test(
	'Custom WordPress forms announce a numbered widget, preserve jQuery edits and release it on cancel',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			window.widgetEvents = [];
			jQuery(document).on('widget-added widget-updated', (event, widget) => {
				if (!widget.is('.sop-legacy-widget')) return;
				// The core Customizer handler uses this exact hierarchy.
				const id = widget.find('> .widget-inside > .form > .widget-id').val();
				const base = widget.find('.id_base').val();
				const number = widget.find('.widget_number').val();
				const title = widget.find('.widget-inside .widget-content input[name$="[title]"]');
				window.widgetEvents.push([
					event.type,
					widget[0].isConnected && widget.is('.widget.open') && widget[0].id.endsWith(id),
					id === base + '-' + number,
					title.attr('name') === 'widget-' + base + '[' + number + '][title]',
					title.val(),
				]);
			});
			jQuery(document).on('panelsopen panelsdone panelsclose', (event) => {
				if (event.target.matches('.sop-legacy-form'))
					window.widgetEvents.push([event.type, event.target.isConnected]);
			});
		});
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').first().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Categories"]').click();
		const title = textbox(page, 'Title:');
		await title.fill('Ridgelines');
		const events = () => page.evaluate(() => window.widgetEvents);
		const opened = (value) => [
			['widget-added', true, true, true, value],
			['panelsopen', true],
		];
		const closed = [
			['panelsdone', true],
			['panelsclose', true],
		];
		await whileValidating(page, async () => {}, true);
		await dialog(page).getByText('Check the route title.').waitFor();
		assert.deepEqual(await events(), opened(''));
		const expected = [];
		const accepted = async (initial, value) => {
			await apply(page);
			await title.waitFor({ state: 'hidden' });
			expected.push(
				...opened(initial),
				['widget-updated', true, true, true, value],
				...closed,
			);
			assert.deepEqual(await events(), expected);
			assert.equal((await layout(page)).widgets[0].title, value);
		};
		await accepted('', 'Ridgelines');
		const card = board.locator('.sop-card-main').first();
		await card.click();
		await title.evaluate((input) => {
			jQuery(input).val('Glaciers').trigger('change');
		});
		await accepted('Ridgelines', 'Glaciers');
		await card.click();
		await title.evaluate((input) => {
			jQuery(input).val('Mountain pass').parent().trigger('sortupdate');
		});
		await control(dialog(page), 'Cancel').click();
		await control(dialog(page), 'Discard changes').click();
		await title.waitFor({ state: 'hidden' });
		assert.deepEqual(await events(), [...expected, ...opened('Glaciers'), ...closed]);
		assert.equal((await layout(page)).widgets[0].title, 'Glaciers');
	},
);

test(
	'Widget cards respect hidden captions, decode descriptions once and retain quoted labels',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t);
		const rowLabel = 'Sam’s "Routes" & café';
		const widgetLabel = 'Walk "A" & tide';
		const source = {
			grids: [{ cells: 1, label: rowLabel }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Private nested title',
					panels_data: { grids: [], grid_cells: [], widgets: [] },
				},
				{ text: '<p>Wind &amp; rain&nbsp;today &amp;amp;</p>' },
				{ text: '<p>See &lt;em&gt;letters&lt;/em&gt; here</p>' },
				{ text: '' },
			].map((item, id) => ({
				...item,
				panels_info: {
					class: id === 0 ? 'SiteOrigin_Panels_Widgets_Layout' : 'WP_Widget_Text',
					grid: 0,
					cell: 0,
					id,
					...(id === 1 ? { label: widgetLabel } : {}),
				},
			})),
		};
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			await page.evaluate(() => {
				const widgets = window.SiteOriginPanelsConfig.widgets;
				widgets.SiteOrigin_Panels_Widgets_Layout.description =
					'Arrange <em>rows</em> &amp; columns';
				widgets.WP_Widget_Text.description = 'Words &amp; links';
			});
			if (block) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const cards = board.locator('.sop-card-main');
			await cards.nth(3).waitFor();
			const inspect = async () => {
				assert.deepEqual(await cards.locator('small').allTextContents(), [
					'Arrange rows & columns',
					'Wind & rain\u00a0today &amp;',
					'See <em>letters</em> here',
					'Words & links',
				]);
				assert.equal(await cards.locator('small *').count(), 0);
				assert.doesNotMatch(await cards.first().textContent(), /Private nested title/);
			};
			await inspect();
			await board.locator('.sop-row-label').click();
			assert.equal(await textbox(page, 'Row label').inputValue(), rowLabel);
			await textbox(page, 'Row label').fill(rowLabel + ' 2');
			await apply(page);
			await cards.nth(1).click();
			assert.equal(await textbox(page, 'Widget label').inputValue(), widgetLabel);
			await textbox(page, 'Widget label').fill(widgetLabel + ' 2');
			await apply(page);
			await inspect();
			if (block) await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			const data = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.equal(data.grids[0].label, rowLabel + ' 2');
			assert.equal(data.widgets[1].panels_info.label, widgetLabel + ' 2');
			assert.equal(data.widgets[1].text, source.widgets[1].text);
		}
	},
);

test(
	'Visual formatting, keyboard commands and links round-trip in a draft without normalizing complex HTML',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		const modal = dialog(page);
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		const text = textbox(page, 'Text');
		await text.fill('Around the world');
		for (let i = 0; i < 5; i++) await text.press('Shift+ArrowLeft');
		assert.equal(await page.evaluate(() => getSelection().toString()), 'world');
		await control(modal, 'Bold').click();
		await text.press('ControlOrMeta+i');
		await control(modal, 'Link').click();
		await textbox(page, 'Link URL').fill('https://example.test/stories');
		await control(modal, 'Apply link').click();
		await control(modal, 'HTML').click();
		const source = await text.inputValue();
		assert.match(source, /<strong>/);
		assert.match(source, /<em>/);
		assert.match(source, /<a href="https:\/\/example\.test\/stories">/);
		assert.match(source, /^Around the /);
		await control(modal, 'Visual').click();
		await text.press('End');
		await text.press('Enter');
		await page.keyboard.type('One more line');
		await control(modal, 'HTML').click();
		assert.match(await text.inputValue(), /One more line/);
		const complex = '<div class="chapter"><p><span>Keep the original</span></p></div>';
		await text.fill(complex);
		assert.equal(await control(modal, 'Visual').isDisabled(), true);
		await apply(page);
		assert.equal((await getBlocks(page))[0].attributes.panelsData.widgets[0].text, complex);
		await board.locator('.sop-card-main').click();
		assert.equal(await text.inputValue(), complex);
		await apply(page);
		assert.equal((await getBlocks(page))[0].attributes.panelsData.widgets[0].text, complex);
	},
);

test(
	'Adjacent links in a Text widget keep separate destinations and attributes in both editors',
	{ skip, timeout: 110000 },
	async (t) => {
		const page = await session(t);
		const original =
			'<a href="/first/trail" title="Long &amp; winding" target="_blank" rel="nofollow noopener">First<em>way</em></a>' +
			'<a href="https://example.test/second" title="Book walk" rel="sponsored">Second</a> route.';
		const destination = '/first/climb?type=hike&length=long';
		const inspect = (html) =>
			page.evaluate((source) => {
				const template = document.createElement('template');
				template.innerHTML = source;
				return Array.from(template.content.querySelectorAll('a'), (a) => ({
					body: a.innerHTML,
					...Object.fromEntries(
						Array.from(a.attributes, ({ name, value }) => [name, value]),
					),
				}));
			}, html);
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			const modal = dialog(page);
			await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
			const text = textbox(page, 'Text');
			await control(modal, 'HTML').click();
			await text.fill(original);
			const expected = await inspect(original);
			expected[0].href = destination;
			const edit = async (index, edge) => {
				await text.evaluate(
					(node, { index, edge }) => {
						node.focus();
						const anchor = node.querySelectorAll('a')[index];
						const range = document.createRange();
						range.selectNodeContents(anchor);
						if (!edge) range.setStart(anchor.firstChild, 2);
						range.collapse(edge !== 'end');
						const selection = getSelection();
						selection.removeAllRanges();
						selection.addRange(range);
					},
					{ index, edge },
				);
				await page.keyboard.press('ControlOrMeta+k');
				return textbox(page, 'Link URL');
			};
			await control(modal, 'Visual').click();
			const unchanged = await edit(0, 'end');
			assert.equal(await unchanged.inputValue(), '/first/trail');
			await unchanged.press('Enter');
			await control(modal, 'HTML').click();
			assert.equal(await text.inputValue(), original);
			await control(modal, 'Visual').click();
			const first = await edit(0);
			assert.equal(await first.inputValue(), '/first/trail');
			await first.fill(destination);
			await first.press('Enter');
			const second = await edit(1, 'start');
			assert.equal(await second.inputValue(), expected[1].href);
			await second.press('Escape');
			await control(modal, 'Unlink').click();
			assert.equal(await text.locator('a').count(), 1);
			assert.equal(await text.locator('a').getAttribute('href'), destination);
			assert.equal(await text.textContent(), 'FirstwaySecond route.');
			await text.press('ControlOrMeta+z');
			await control(modal, 'HTML').click();
			assert.deepEqual(await inspect(await text.inputValue()), expected);
			await apply(page);
			if (block) await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			const stored = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.deepEqual(await inspect(stored.widgets[0].text), expected);
		}
	},
);

test(
	'Pasting into a Text widget preserves the selection on unsupported data and treats pasted text literally',
	{ skip, timeout: 79000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			const modal = dialog(page);
			await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
			const text = textbox(page, 'Text');
			await control(modal, 'HTML').click();
			const original = '<p>Harbour <em>ferry</em> returns</p>';
			await text.fill(original);
			await control(modal, 'Visual').click();
			const selection = () =>
				text.evaluate((node) => String(node.ownerDocument.getSelection()));
			await text.evaluate((node) => {
				node.focus();
				const range = document.createRange();
				range.setStart(node.firstChild, 0);
				range.setEnd(node.firstChild, 7);
				const sel = node.ownerDocument.getSelection();
				sel.removeAllRanges();
				sel.addRange(range);
			});
			assert.equal(await selection(), 'Harbour');
			const outer = block ? await getBlocks(page) : await layout(page);
			const status = modal.getByRole('status').filter({ hasText: 'no plain text to paste' });
			for (const formats of [
				{ 'application/x-editor-attachment': 'opaque' },
				{ 'text/plain': '', 'text/html': '<br>' },
				{ 'text/html': '<b>Formatted content only</b>' },
			]) {
				const pasted = await clipboardEvent(text, 'paste', formats);
				assert.equal(pasted.prevented, true);
				await status.waitFor();
				assert.equal(await text.textContent(), 'Harbour ferry returns');
				assert.equal(await selection(), 'Harbour');
			}
			await clipboardEvent(text, 'paste', {
				'text/plain': 'North\r\nCafé & coast',
				'text/html': '<strong>Ignored formatting</strong>',
			});
			await page.keyboard.type('!');
			await status.waitFor({ state: 'hidden' });
			await control(modal, 'HTML').click();
			assert.equal(
				await text.inputValue(),
				'<p>North<br>Café &amp; coast! <em>ferry</em> returns</p>',
			);
			assert.deepEqual(block ? await getBlocks(page) : await layout(page), outer);
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			const saved = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.equal(
				saved.widgets[0].text,
				'<p>North<br>Café &amp; coast! <em>ferry</em> returns</p>',
			);
		}
	},
);

test(
	'The visual editor preserves fast typing, selected text and its own undo stack in classic mode',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		const modal = dialog(page);
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		const text = textbox(page, 'Text');
		await text.focus();
		await control(modal, 'Bold').click();
		await page.keyboard.type('New words');
		await text.press('ControlOrMeta+z');
		await text.press('ControlOrMeta+Shift+z');
		await control(modal, 'HTML').click();
		// Older WordPress serializers move the separating space outside the strong element.
		assert.match(
			await text.inputValue(),
			/^<strong>New(?: |<\/strong> <strong>)words<\/strong>$/,
		);
		await control(modal, 'Visual').click();
		await text.press('ControlOrMeta+a');
		await control(modal, 'Bold').click();
		await text.press('ArrowRight');
		await text.press('Enter');
		await page.keyboard.type('Plain text');
		await apply(page);
		assert.equal((await layout(page)).widgets[0].text, 'New words\nPlain text');
		await control(board, 'Undo').click();
		assert.equal((await layout(page)).widgets.length, 0);
	},
);

test(
	'Typing in long formatted Text reuses the active selection and preserves every link through undo',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const article = Array.from(
			{ length: 36 },
			(_, index) =>
				`Café <em>by the sea</em> and <a href="/shore/${index}">route ${index}</a>. `,
		).join('');
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			const modal = dialog(page);
			await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
			const text = textbox(page, 'Text');
			await control(modal, 'HTML').click();
			await text.fill(`<p>${article}End here.</p>`);
			await control(modal, 'Visual').click();
			await text.evaluate((node) => {
				const api = wp.richText;
				window.textCalls = { source: 0, range: 0 };
				wp.richText = {
					...api,
					create(data) {
						if (data?.html?.includes('/shore/35')) window.textCalls.source++;
						if (data?.element === node && data.range) window.textCalls.range++;
						return api.create(data);
					},
				};
				node.focus();
				getSelection().collapse(node.querySelector('em').firstChild, 3);
			});
			await modal
				.locator('.sop-format button[aria-label="Italic"][aria-pressed="true"]')
				.waitFor();
			await text.evaluate((node) => {
				const end = node.lastChild;
				getSelection().collapse(end, end.length - ' here.'.length);
			});
			await page.keyboard.type(' the walk');
			await page.keyboard.press('ControlOrMeta+z');
			assert.match(await text.textContent(), /End the wal here\.$/);
			await page.keyboard.press('ControlOrMeta+Shift+z');
			await page.keyboard.type(' now');
			const calls = await page.evaluate(() => window.textCalls);
			assert.ok(calls.range > 0);
			assert.equal(calls.source, 0);
			await apply(page);
			const data = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.equal(data.widgets[0].text, `<p>${article}End the walk now here.</p>`);
		}
	},
);

test(
	'An existing plain paragraph opens visually, preserving its wrapper and richer source markup',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		const initial = '\n<P >Watch <em>the sea</em> &amp; sky.</P>\n';
		await addText(page, board, 'Coastal path', initial);
		const card = board.locator('.sop-card-main');
		const modal = dialog(page);
		const text = textbox(page, 'Text');
		await card.click();
		assert.equal(await text.locator('em').textContent(), 'the sea');
		await control(modal, 'HTML').click();
		assert.equal(await text.inputValue(), initial);
		await apply(page);
		assert.equal((await layout(page)).widgets[0].text, initial);
		await card.click();
		await text.fill('A new trail.');
		await text.press('End');
		await text.press('Enter');
		await page.keyboard.type('A second line.');
		await apply(page);
		const result = (await layout(page)).widgets[0].text;
		assert.match(result, /^\n<P >A new trail\.<br\s*\/?>A second line\.<\/P>\n$/);
		await card.click();
		await control(modal, 'HTML').click();
		assert.equal(await text.inputValue(), result);
		for (const source of [
			'<p class="intro">Styled</p>',
			'<p>One</p><p>Two</p>',
			'<p>One\nTwo</p>',
			'<p><span id="caption">Anchor</span></p>',
		]) {
			await text.fill(source);
			assert.equal(await control(modal, 'Visual').isDisabled(), true);
			assert.equal(await text.inputValue(), source);
		}
	},
);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode + ' preserves marked backgrounds and keyboard focus when removing an image',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			let board = block ? await gutenberg(page) : await draft(page);
			const primary = url('wp-includes/images/w-logo-blue.png?file=blue%20logo#640x480');
			const secondary = url('wp-includes/images/blank.gif');
			const replacement = url('wp-includes/images/blank.gif?file=replacement');
			const style = {
				background_image_attachment: primary,
				background_image_attachment_fallback: secondary,
				background_display: 'cover',
				background_image_alt: 'Bay entrance',
				background_image_opacity: 100,
				background_image_size: 'thumbnail',
			};
			const source = {
				grids: [{ cells: 1, style }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
						text: 'Narrow path',
					},
				],
			};
			if (block) await insert(page, { panelsData: source });
			else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page))
					.grids[0].style;
			const modal = dialog(page);
			const field = (name) => modal.locator('[data-so-style-field="' + name + '"]');
			const background = field('background_image_attachment');
			const image = background.getByRole('textbox', { name: 'Image URL', exact: true });
			const fallback = background.getByRole('textbox', {
				name: 'Fallback image URL',
				exact: true,
			});
			async function showBoard() {
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			}
			async function design() {
				await control(board, 'Styles for Row 1').click();
				const section = modal.locator('[data-so-style-group="design"]');
				if (!(await section.evaluate((el) => el.open)))
					await section.locator('summary').click();
			}
			await showBoard();
			await design();
			assert.equal(await image.inputValue(), primary);
			assert.equal(await image.isEditable(), false);
			assert.equal(await fallback.inputValue(), secondary);
			assert.equal(await background.locator('img').count(), 0);
			await fallback.fill(replacement);
			await apply(page);
			assert.deepEqual(await read(), {
				...style,
				background_image_attachment_fallback: replacement,
			});
			if (block) board = await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			await showBoard();
			await control(board, 'Live editor').click();
			const text = page.frameLocator('iframe.sop-frame').getByText('Narrow path').first();
			const pictures = await text.evaluate((node) => {
				const images = [];
				for (let el = node; el; el = el.parentElement) {
					images.push(el.ownerDocument.defaultView.getComputedStyle(el).backgroundImage);
				}
				return images.join(' ');
			});
			assert.ok(pictures.includes(primary), pictures);
			assert.equal(pictures.includes(replacement), false);
			await control(dialog(page), 'Close').last().click();
			await design();
			assert.equal(await image.inputValue(), primary);
			assert.equal(await fallback.inputValue(), replacement);
			const dependent = [
				'background_image_size',
				'background_image_alt',
				'background_display',
				'background_image_opacity',
			];
			for (const name of dependent) assert.equal(await field(name).isVisible(), true, name);
			await control(background, 'Use fallback image only').press('Enter');
			await focused(control(background, 'Replace image'));
			assert.equal(await image.inputValue(), replacement);
			assert.equal(await image.isEditable(), true);
			for (const name of dependent) assert.equal(await field(name).isVisible(), true, name);
			await control(background, 'Remove image').press('Enter');
			await focused(control(background, 'Choose image'));
			for (const name of dependent) assert.equal(await field(name).isVisible(), false, name);
			assert.equal(await field('border_thickness').isVisible(), false);
			await textbox(page, 'Border color').fill('#173094');
			assert.equal(await field('border_thickness').isVisible(), true);
			await image.fill(secondary);
			for (const name of dependent) assert.equal(await field(name).isVisible(), true, name);
			await apply(page);
			assert.deepEqual(await read(), {
				...style,
				background_image_attachment: '',
				border_color: '#173094',
			});
		},
	);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode + ' keeps uploaded backgrounds and authored fallback URLs independent on save',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			let board = block ? await gutenberg(page) : await draft(page);
			const files = await page.evaluate(() =>
				wp.apiFetch({ path: '/wp/v2/media?media_type=image&per_page=2' }),
			);
			const id = files[0]?.id ?? 990017;
			const style = {
				background_image_attachment: String(id),
				background_image_attachment_fallback: url('wp-includes/images/blank.gif'),
				background_display: 'cover',
			};
			const source = {
				grids: [{ cells: 1, style }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						text: 'Low tide',
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
					},
				],
			};
			if (block) await insert(page, { panelsData: source });
			else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page))
					.grids[0].style;
			const modal = dialog(page);
			const background = modal.locator('[data-so-style-field=background_image_attachment]');
			const fallback = background.getByRole('textbox', { name: 'Fallback image URL' });
			async function open() {
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
				await control(board, 'Styles for Row 1').click();
				await modal.getByRole('searchbox').first().fill('Background image');
			}
			async function select(replace) {
				await control(background, 'Replace image').click();
				const media = page.locator('.media-modal').last();
				await media.waitFor();
				const library = media.getByRole('tab', { name: 'Media Library' });
				if (await library.isVisible()) await library.click();
				await media
					.locator('.attachment.selected[data-id="' + id + '"]')
					.first()
					.waitFor();
				if (replace)
					await media
						.locator('.attachment[data-id="' + replace + '"]')
						.first()
						.click();
				await control(media, 'Use selection').click();
				await media.waitFor({ state: 'hidden' });
			}
			await open();
			assert.equal(await fallback.inputValue(), style.background_image_attachment_fallback);
			if (files.length) await select();
			await apply(page);
			assert.deepEqual(await read(), style);
			const updated = url('wp-includes/images/blank.gif?source=authored');
			await open();
			await fallback.fill(updated);
			await apply(page);
			assert.deepEqual(await read(), {
				...style,
				background_image_attachment_fallback: updated,
			});
			const replacement = files[1]?.id;
			if (replacement) {
				await open();
				await select(replacement);
				assert.equal(await fallback.inputValue(), updated);
				await apply(page);
			}
			if (block) board = await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			await open();
			const saved = await read();
			assert.equal(Number(saved.background_image_attachment), replacement ?? id);
			assert.equal(saved.background_image_attachment_fallback, updated);
			assert.equal(saved.background_display, 'cover');
			assert.equal(await fallback.inputValue(), updated);
			await control(background, 'Use fallback image only').press('Enter');
			await focused(control(background, 'Replace image'));
			await apply(page);
			assert.deepEqual(await read(), { ...saved, background_image_attachment: '' });
			await control(board, 'Live editor').click();
			const text = page.frameLocator('iframe.sop-frame').getByText('Low tide').first();
			assert.ok(
				await text.evaluate((node, url) => {
					for (let el = node; el; el = el.parentElement)
						if (
							el.ownerDocument.defaultView
								.getComputedStyle(el)
								.backgroundImage.includes(url)
						)
							return true;
					return false;
				}, updated),
			);
		},
	);

test(
	'The WordPress media picker stays usable over a block editor dialog',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		await control(board, 'Edit Row 1').click();
		const modal = dialog(page);
		await control(modal, 'Row styles').click();
		await modal.getByRole('searchbox').fill('Background image');
		const field = modal.getByRole('group', { name: 'Background image', exact: true });
		const media = page.locator('.media-modal').last();
		await control(field, 'Choose image').click();
		await media.waitFor();
		await media.locator('.media-modal-close').click();
		await media.waitFor({ state: 'hidden' });
		assert.equal(await field.isVisible(), true);
		const files = await page.evaluate(() =>
			wp.apiFetch({ path: '/wp/v2/media?media_type=image&per_page=1' }),
		);
		if (files.length) {
			const id = files[0].id;
			await control(field, 'Choose image').click();
			await media.waitFor();
			const library = media.getByRole('tab', { name: 'Media Library' });
			if (await library.isVisible()) await library.click();
			await media
				.locator('[data-id="' + id + '"]')
				.first()
				.click();
			await control(media, 'Use selection').click();
			await media.waitFor({ state: 'hidden' });
			await field.locator('img').waitFor();
			assert.equal(
				await field.getByRole('textbox', { name: 'Fallback image URL' }).inputValue(),
				'',
			);
			await apply(page);
			assert.equal(
				(await getBlocks(page))[0].attributes.panelsData.grids[0].style
					.background_image_attachment,
				id,
			);
			await control(board, 'Edit Row 1').click();
			await control(modal, 'Row styles').click();
			await modal.getByRole('searchbox').fill('Background image');
			await control(field, 'Replace image').click();
			await media.waitFor();
			if (await library.isVisible()) await library.click();
			await media
				.locator('.attachment.selected[data-id="' + id + '"]')
				.first()
				.waitFor();
			await media.locator('.media-modal-close').click();
			await media.waitFor({ state: 'hidden' });
			await field.locator('img').waitFor();
			await apply(page);
			assert.equal(
				(await getBlocks(page))[0].attributes.panelsData.grids[0].style
					.background_image_attachment,
				id,
			);
		} else {
			const input = field.getByRole('textbox', { name: 'Image URL' });
			await input.fill(url('wp-includes/images/w-logo-blue.png'));
			await apply(page);
			assert.equal(
				(await getBlocks(page))[0].attributes.panelsData.grids[0].style
					.background_image_attachment_fallback,
				url('wp-includes/images/w-logo-blue.png'),
			);
		}
	},
);

test(
	'Gutenberg keeps Undo and Redo inside widget title, visual text and markup fields',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const raw = '<!-- wp:latest-posts {"postsToShow":3} /-->';
		const data = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Autumn',
					text: 'Cove',
					panels_info: { grid: 0, cell: 0, id: 0, class: 'WP_Widget_Text' },
				},
				{
					content: raw,
					panels_info: { grid: 0, cell: 0, id: 1, class: 'WP_Widget_Block' },
				},
			],
		};
		await insert(page, { panelsData: data });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const cards = board.locator('.sop-card-main');
		const modal = dialog(page);
		async function check(label, initial, visual = false) {
			const field = textbox(page, label);
			const value = () => (visual ? field.textContent() : field.inputValue());
			await field.click();
			await page.keyboard.press('End');
			await page.keyboard.type('!');
			assert.equal(await value(), initial + '!');
			for (const [key, expected] of [
				['ControlOrMeta+z', initial],
				['ControlOrMeta+Shift+z', initial + '!'],
			]) {
				await page.keyboard.press(key);
				const blocks = await getBlocks(page);
				assert.equal(blocks.length, 1, key + ' must stay in ' + label);
				assert.deepEqual(blocks[0].attributes.panelsData, data);
				assert.equal(await value(), expected);
			}
		}
		async function discard() {
			await control(modal, 'Cancel').click();
			await control(modal, 'Discard changes').click();
			await modal.waitFor({ state: 'hidden' });
		}
		await cards.first().click();
		await check('Title', 'Autumn');
		await check('Text', 'Cove', true);
		await discard();
		await cards.last().click();
		await check('Block markup', raw);
		await discard();
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, data);
	},
);

test(
	'The nested WordPress block editor isolates edits until Apply and preserves dynamic markup',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const source = '<!-- wp:paragraph --><p>Early spring</p><!-- /wp:paragraph -->';
		const dynamic = '<!-- wp:latest-posts {"postsToShow":3} /-->';
		const oldType =
			'<!-- wp:paragraph {"dropCap":"yes"} --><p>Original setting</p><!-- /wp:paragraph -->';
		const extension =
			'<!-- wp:paragraph {"futureOption":"keep"} --><p>Stored extension</p><!-- /wp:paragraph -->';
		const data = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [source, dynamic, extension, oldType].map((content, id) => ({
				content,
				panels_info: { grid: 0, cell: 0, id, class: 'WP_Widget_Block' },
			})),
		};
		await insert(page, { panelsData: data });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const cards = board.locator('.sop-card-main');
		await cards.first().click();
		const modal = dialog(page);
		await modal.locator('.sop-native').getByText('Early spring', { exact: true }).click();
		await page.keyboard.press('ControlOrMeta+a');
		await page.keyboard.type('Late autumn');
		await page.keyboard.press('Enter');
		await page.keyboard.type('A second paragraph');
		await modal
			.locator('.sop-native')
			.getByText('A second paragraph', { exact: true })
			.waitFor();
		await page.keyboard.press('ControlOrMeta+z');
		await modal
			.locator('.sop-native')
			.getByText('A second paragraph', { exact: true })
			.waitFor({ state: 'hidden' });
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, data);
		await control(modal, 'Redo block change').click();
		await modal
			.locator('.sop-native')
			.getByText('A second paragraph', { exact: true })
			.waitFor();
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, data);
		await control(modal, 'Markup').click();
		const markup = await textbox(page, 'Block markup').inputValue();
		assert.match(markup, /<p>Late autumn<\/p>/);
		assert.match(markup, /<p>A second paragraph<\/p>/);
		await apply(page);
		assert.equal((await getBlocks(page)).length, 1);
		await cards.nth(1).click();
		assert.equal(await textbox(page, 'Block markup').inputValue(), dynamic);
		await apply(page);
		await cards.nth(2).click();
		assert.equal(await textbox(page, 'Block markup').inputValue(), extension);
		await apply(page);
		await cards.last().click();
		assert.equal(await textbox(page, 'Block markup').inputValue(), oldType);
		await control(modal, 'Blocks').click();
		await modal.getByText(/can still edit its original block markup/).waitFor();
		assert.equal(await textbox(page, 'Block markup').inputValue(), oldType);
		await apply(page);
		const updated = (await getBlocks(page))[0].attributes.panelsData;
		assert.deepEqual(
			updated.widgets.map((w) => w.content),
			[markup, dynamic, extension, oldType],
		);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await board.waitFor();
		const saved = (await getBlocks(page))[0];
		assert.equal(saved.isValid, true);
		assert.match(saved.attributes.soFallback, /Late autumn/);
		assert.equal(saved.attributes.panelsData.widgets[1].content, dynamic);
		assert.equal(saved.attributes.panelsData.widgets[2].content, extension);
		assert.equal(saved.attributes.panelsData.widgets[3].content, oldType);
	},
);

test(
	'Editing a widget field preserves line endings in untouched textareas and Custom HTML',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const notes = 'First\r\nSecond\rThird\nLast';
		const content = '<p>Coast</p>\r\n<p>Fields</p>';
		const source = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 0, id: 0 },
					content,
					extra: { notes, name: 'Pier' },
				},
			],
		};
		const prefix = 'widget-custom_html[8421]';
		await page.route(/siteorigin-panels\/v3\/form\b/, (route) => {
			const { instance, widgetClass } = route.request().postDataJSON();
			if (widgetClass !== 'WP_Widget_Custom_HTML') return route.fallback();
			const html =
				'<label>Route name<input name="' +
				prefix +
				'[extra][name]" value="' +
				instance.extra.name +
				'"></label>' +
				'<label>Route notes<textarea name="' +
				prefix +
				'[extra][notes]">' +
				instance.extra.notes +
				'</textarea></label>';
			return route.fulfill({ json: { prefix, html } });
		});
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			await page.evaluate(() => {
				const config = window.SiteOriginPanelsConfig;
				config.widgets.WP_Widget_Custom_HTML.formExtensions = true;
				delete config.widgetExtensionAjax;
				delete config.widgetFormAjax;
			});
			if (block) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page))
					.widgets[0];
			await board.locator('.sop-card-main').click();
			const field = textbox(page, 'Route notes');
			assert.equal(await field.inputValue(), 'First\nSecond\nThird\nLast');
			await textbox(page, 'Route name').fill('Quay');
			await apply(page);
			const saved = await read();
			assert.equal(saved.content, content);
			assert.deepEqual(saved.extra, { name: 'Quay', notes });
			await board.locator('.sop-card-main').click();
			await field.fill('New\nEntry');
			await apply(page);
			assert.deepEqual((await read()).extra, { name: 'Quay', notes: 'New\nEntry' });
		}
	},
);

test(
	'Custom widget fields initialize once and merge zero-valued choices with native controls',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.widgets.WP_Widget_Text.acf = true;
			window.fieldEvents = [];
			window.acf = {
				doAction(action, target) {
					window.fieldEvents.push([action, target.find('.acf-field').length]);
				},
			};
		});
		const prefix = 'widget-text[7509]';
		const field = (tail) => prefix + '[acf]' + tail;
		const name = field('[field_caption]');
		await page.route(/siteorigin-panels\/v3\/form\b/, (route) => {
			const { instance, extensionsOnly } = route.request().postDataJSON();
			assert.equal(extensionsOnly, true);
			const html =
				'<div class="acf-field"><label>Photograph credit<input name="' +
				name +
				'" value="' +
				(instance.acf?.field_caption || '') +
				'"></label>' +
				'<input type="hidden" name="' +
				prefix +
				'[_acf_fields][]" value="render-only">' +
				'<input type="hidden" name="' +
				field('[field_options]') +
				'" value="">' +
				'<label><input type="checkbox" name="' +
				field('[field_options][]') +
				'" value="0" checked>Free entry</label>' +
				'<label><input type="checkbox" name="' +
				field('[field_options][]') +
				'" value="1">Booking</label>' +
				'<div class="acf-clone"><input name="' +
				field('[field_rows][acfcloneindex][field_title]') +
				'" value="placeholder"></div></div>';
			return route.fulfill({ json: { prefix, html } });
		});
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
		await textbox(page, 'Photograph credit').fill('K. Adams');
		await textbox(page, 'Title').fill('The old lighthouse');
		await textbox(page, 'Text').fill('A photo from above.');
		await apply(page);
		const widget = (await layout(page)).widgets[0];
		assert.deepEqual(widget.acf, { field_caption: 'K. Adams', field_options: ['0'] });
		assert.equal('_acf_fields' in widget, false);
		assert.equal(widget.title, 'The old lighthouse');
		assert.equal(widget.text, 'A photo from above.');
		await board.locator('.sop-card-main').click();
		const credit = textbox(page, 'Photograph credit');
		assert.equal(await credit.inputValue(), 'K. Adams');
		await credit.evaluate((el) => window.jQuery(el).val('New author').trigger('change'));
		await apply(page);
		assert.equal((await layout(page)).widgets[0].acf.field_caption, 'New author');
		await page.waitForFunction(() => window.fieldEvents.length === 4);
		assert.deepEqual(await page.evaluate(() => window.fieldEvents), [
			['append', 1],
			['remove', 1],
			['append', 1],
			['remove', 1],
		]);
	},
);

test(
	'Case-varied Text and Button classes use their active controls without renaming saved widgets',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const button = await page.evaluate(
			() =>
				!!window.SiteOriginWidgets?.hasWidget('SiteOrigin_Widget_Button_Widget') &&
				!!window.SiteOriginPanelsConfig.widgets.SiteOrigin_Widget_Button_Widget,
		);
		const widgets = [
			{
				title: 'Mixed type',
				text: 'Boat landing',
				filter: false,
				languages: { fr: {}, en: { 0: 'Sea' }, ar: [] },
				panels_info: { class: 'wp_widget_text', grid: 0, cell: 0, id: 0 },
			},
		];
		if (button)
			widgets.push({
				text: 'Booking',
				url: '/boat/',
				panels_info: { class: 'siteorigin_Widget_button_Widget', grid: 0, cell: 0, id: 1 },
			});
		await page.evaluate(
			(widgets) =>
				window.soPanelsBuilderView.setData({
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets,
				}),
			widgets,
		);
		const cards = board.locator('.sop-card-main');
		await cards.first().waitFor();
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		await cards.first().click();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Mixed type');
		await textbox(page, 'Text').fill('Harbour ferry');
		await apply(page);
		if (button) {
			await cards.last().click();
			assert.equal(await textbox(page, 'Button Text').inputValue(), 'Booking');
			await textbox(page, 'Button Text').fill('Book passage');
			await apply(page);
		}
		await saveClassic(page);
		await cards.first().waitFor();
		const saved = (await layout(page)).widgets;
		assert.deepEqual(
			saved.map((item) => item.panels_info.class),
			widgets.map((item) => item.panels_info.class),
		);
		assert.equal(saved[0].text, 'Harbour ferry');
		assert.equal(saved[0].filter, false);
		assert.deepEqual(saved[0].languages, widgets[0].languages);
		if (button) {
			assert.equal(saved[1].text, 'Book passage');
			assert.equal(saved[1].url, '/boat/');
		}
	},
);

test(
	'The block editor recognizes a case-varied WordPress Block class and keeps its spelling on save',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const name = 'Wp_wIdgEt_Block';
		const original = '<!-- wp:paragraph --><p>Boat launch</p><!-- /wp:paragraph -->';
		await insert(page, {
			panelsData: {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{ content: original, panels_info: { class: name, grid: 0, cell: 0, id: 0 } },
				],
			},
		});
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const card = board.locator('.sop-card-main');
		await card.click();
		const modal = dialog(page);
		await modal.locator('.sop-native').getByText('Boat launch', { exact: true }).click();
		await page.keyboard.press('ControlOrMeta+a');
		await page.keyboard.type('Ferry launch');
		await apply(page);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await board.waitFor();
		const block = (await getBlocks(page))[0];
		assert.equal(block.isValid, true);
		const widget = block.attributes.panelsData.widgets[0];
		assert.equal(widget.panels_info.class, name);
		assert.match(widget.content, /<p>Ferry launch<\/p>/);
		assert.match(block.attributes.soFallback, /Ferry launch/);
	},
);

test(
	'Text paragraph controls follow the saved WordPress mode and keep imported plain text plain',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() =>
			window.soPanelsBuilderView.setData({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{ visual: true, filter: true },
					{ filter: 'content' },
					{},
					{ filter: false },
				].map((flags, id) => ({
					title: 'Route ' + id,
					text: 'Bridge\n\nHill',
					...flags,
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id },
				})),
			}),
		);
		const modal = dialog(page);
		const paragraphs = modal.getByRole('checkbox', { name: 'Automatically add paragraphs' });
		for (let index = 0; index < 4; index++) {
			await board.locator('.sop-card-main').nth(index).click();
			const text = textbox(page, 'Text');
			await text.waitFor();
			if (index < 2) assert.equal(await paragraphs.count(), 0);
			else assert.equal(await paragraphs.isChecked(), false);
			if (index === 3) await paragraphs.check();
			if (index % 2) await control(modal, 'HTML').click();
			await text.fill('Updated ' + index);
			await apply(page);
		}
		assert.deepEqual(
			(await layout(page)).widgets.map((w) => w.filter),
			[true, 'content', false, true],
		);
		await board.locator('.sop-add-widget').click();
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		assert.equal(await paragraphs.isChecked(), true);
		await textbox(page, 'Text').fill('New');
		await apply(page);
		await saveClassic(page);
		const saved = (await layout(page)).widgets;
		assert.deepEqual(
			saved.map((w) => w.filter),
			[true, true, false, true, true],
		);
		assert.equal(saved[0].visual, true);
		assert.equal(saved[1].visual, true);
		assert.equal(saved[2].text, 'Updated 2');
	},
);

test(
	'AMP Text widgets keep their own class while using the native text editor',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() =>
			window.soPanelsBuilderView.setData({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						title: 'Ridge',
						text: 'The first trail.',
						filter: false,
						amp: { custom: 'café' },
						panels_info: { class: 'AMP_Widget_Text', grid: 0, cell: 0, id: 0 },
					},
				],
			}),
		);
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('Summit');
		await textbox(page, 'Text').fill('A new trail.');
		await apply(page);
		const [edited] = (await layout(page)).widgets;
		assert.equal(edited.panels_info.class, 'AMP_Widget_Text');
		assert.equal(edited.filter, false);
		assert.deepEqual(edited.amp, { custom: 'café' });
		assert.equal(edited.title, 'Summit');
		assert.equal(edited.text, 'A new trail.');
		await saveClassic(page);
		await classic(page).locator('.sop-card-main').first().waitFor();
		const saved = (await layout(page)).widgets[0];
		assert.equal(saved.panels_info.class, 'AMP_Widget_Text');
		assert.equal(saved.text, 'A new trail.');
		assert.deepEqual(saved.amp, { custom: 'café' });
	},
);

test(
	'Core and Polylang Calendar widgets use the active form and retain their saved class names',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const names = [
			'WP_Widget_Calendar',
			'PLL_Widget_Calendar',
			'WP_Syntex\\Polylang\\Widgets\\Calendar',
		];
		await page.evaluate((list) => {
			window.soPanelsBuilderView.setData({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: list.map((name, id) => ({
					title: 'Week ' + id,
					panels_info: { class: name, grid: 0, cell: 0, id },
				})),
			});
		}, names);
		const items = board.locator('.sop-card-main');
		await items.nth(2).waitFor();
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		for (const i of names.keys()) {
			await items.nth(i).click();
			const title = dialog(page).locator('.sop-legacy-form input[name$="[title]"]');
			assert.equal(await title.inputValue(), 'Week ' + i);
			await title.fill('Calendar ' + i);
			await apply(page);
			await dialog(page).waitFor({ state: 'hidden' });
		}
		await saveClassic(page);
		await items.nth(2).waitFor();
		const saved = (await layout(page)).widgets;
		assert.deepEqual(
			saved.map((w) => w.panels_info.class),
			names,
		);
		assert.deepEqual(
			saved.map((w) => w.title),
			['Calendar 0', 'Calendar 1', 'Calendar 2'],
		);
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
	},
);

test(
	'Widgets Bundle visual editor captures the final keystroke and preserves original HTML in both editors',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			let board = block ? await gutenberg(page) : await draft(page);
			const enabled = await page.evaluate(() =>
				window.SiteOriginWidgets?.hasWidget('SiteOrigin_Widget_Editor_Widget'),
			);
			if (!enabled)
				return t.skip(
					'Activate SiteOrigin Editor in Widgets Bundle to exercise the visual editor.',
				);
			if (block) await insert(page);
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').first().click();
			await dialog(page)
				.locator('[data-so-widget="SiteOrigin_Widget_Editor_Widget"]')
				.click();
			const rich = dialog(page).locator('[data-field="text"] .sowb-rich-editor');
			const html = control(rich, 'HTML');
			const editor = rich.locator('textarea');
			await html.click();
			const original = '<p>Black <em>oystercatcher</em></p>';
			await editor.fill(original);
			await control(rich, 'Visual').click();
			const body = rich
				.frameLocator('.sowb-visual:not([inert]):not([aria-busy="true"]) iframe')
				.locator('body');
			await body.getByText('oystercatcher').waitFor();
			await body.click();
			await page.keyboard.press('Control+End');
			if (block) await page.keyboard.type(' off the rocks');
			else {
				await page.keyboard.type(' off');
				// Core debounces this event. wpAutoResize can focus the hidden
				// post editor while an author is typing in the widget's iframe.
				await page.evaluate(() => {
					jQuery(document).trigger('wp-window-resized');
				});
				await page.keyboard.type(' the rocks');
			}
			await apply(page);
			const value = async () => {
				const layoutData = block
					? (await getBlocks(page))[0].attributes.panelsData
					: await layout(page);
				return layoutData.widgets[0].text;
			};
			await board.locator('.sop-card-main').waitFor();
			assert.match(await value(), /off the rocks/);
			await board.locator('.sop-card-main').click();
			await html.click();
			const source = '<p>  Morning <strong>light</strong>  </p>' + '\n\n' + '[gull id="73"]';
			await editor.fill(source);
			await apply(page);
			assert.equal(await value(), source);
			if (block) board = await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			await board.waitFor();
			assert.equal(await value(), source);
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await board.locator('.sop-card-main').click();
			await control(rich, 'Visual').click();
			await body.getByText('light').waitFor();
			await html.click();
			assert.equal(
				await editor.inputValue(),
				source,
				'An untouched visual tab must not normalize source markup',
			);
			await apply(page);
			assert.equal(await value(), source);
			await board.locator('.sop-card-main').click();
			await control(rich, 'Visual').click();
			await body.getByText('light').waitFor();
			await body.click();
			// A provider can add text directly to TinyMCE while the iframe
			// still owns focus, without a native input or blur event.
			await control(dialog(page), 'Preview')
				.first()
				.evaluate((button) => {
					const area = button
						.closest('.sop-modal')
						.querySelector('.sowb-visual textarea');
					window.tinymce
						.get(area.id)
						.setContent('<p>Late <strong>afternoon</strong></p>');
					button.click();
				});
			await dialog(page)
				.frameLocator('iframe.sop-frame')
				.getByText('afternoon', { exact: true })
				.waitFor();
			assert.equal(await value(), source, 'Preview must leave the page untouched');
			await control(dialog(page), 'Content').click();
			assert.equal(await body.innerText(), 'Late afternoon');
			await apply(page);
			assert.match(await value(), /Late <strong>afternoon<\/strong>/);
		}
	},
);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode + ' protects form edits and focus after synchronous and delayed widget vetoes',
		{ skip, timeout: 95000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await control(board, 'One column').click();
			const modal = dialog(page);
			const category = () => modal.locator('[data-so-widget="WP_Widget_Categories"]');
			const title = textbox(page, 'Title:');
			const values = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
			const before = await values();
			let updates = 0;
			page.on('request', (request) => {
				if (/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)widget\b/i.test(request.url()))
					updates++;
			});
			await page.evaluate(() => {
				window.verdict = 'veto';
				window.checked = [];
				window.providerErrors = [];
				wp.hooks.addAction(
					'siteorigin.panels.extensionError',
					'editor-test/checked',
					(reason, key) => window.providerErrors.push([reason.message, key]),
				);
				jQuery(document).on('open_dialog.test', (_event, view) => {
					if (view.$el.find('[data-so-dialog="widget"]').length) window.opened = view;
				});
				jQuery(document).on(
					'close_dialog_validation.test',
					(event, instance, widget, id, view, signal) => {
						const field = view.$el.find('input[name$="[title]"]')[0];
						window.checked.push([
							widget,
							instance.title,
							view === window.opened,
							field.name === 'widget-categories[' + id + '][title]',
							signal.aborted,
						]);
						instance.title = 'Unrelated change';
						if (window.verdict === 'veto') {
							field.setAttribute('aria-invalid', 'true');
							return false;
						}
						field.removeAttribute('aria-invalid');
						if (window.verdict === 'prevent') {
							event.preventDefault();
							return true;
						}
						if (window.verdict === 'wait')
							return new Promise((resolve, reject) => {
								window.pendingCheck = { view, resolve, reject, signal };
							});
						return true;
					},
				);
			});
			await board.locator('.sop-add-widget').first().click();
			await category().click();
			await title.fill('Tidal flats');
			await modal.locator('.sop-legacy-form input[type=checkbox]').last().check();
			const vetoed = async () => {
				await modal.getByText(/widget could not be saved/).waitFor();
				assert.equal(await title.inputValue(), 'Tidal flats');
				assert.ok(await title.evaluate((node) => node === document.activeElement));
				assert.equal(updates, 0);
				assert.deepEqual(await values(), before);
			};
			await apply(page);
			await vetoed();
			assert.deepEqual(await page.evaluate(() => window.checked), [
				['WP_Widget_Categories', 'Tidal flats', true, true, false],
			]);
			await page.evaluate(() => (window.verdict = 'prevent'));
			await apply(page);
			await vetoed();
			await page.evaluate(() => (window.verdict = 'wait'));
			await apply(page);
			await control(modal, 'Stop waiting').waitFor();
			await page.keyboard.press(process.platform === 'darwin' ? 'Meta+s' : 'Control+s');
			await page.evaluate(() => window.pendingCheck.reject(Error('Check the entry')));
			await vetoed();
			assert.deepEqual(await page.evaluate(() => window.providerErrors), [
				['Check the entry', 'close_dialog_validation'],
			]);
			await apply(page);
			await control(modal, 'Stop waiting').click();
			assert.equal(await page.evaluate(() => window.pendingCheck.signal.aborted), true);
			await control(modal, 'Cancel').click();
			await control(modal, 'Discard changes').click();
			await modal.waitFor({ state: 'hidden' });
			assert.equal((await page.evaluate(() => window.checked)).length, 4);

			// An old provider can retain its view and respond after another
			// dialog opened. Neither closing it nor approving it may commit.
			await board.locator('.sop-add-widget').first().click();
			await category().click();
			await title.fill('New entry');
			await page.evaluate(async () => {
				const { view, resolve } = window.pendingCheck;
				view.closeDialog();
				resolve(true);
				await new Promise((done) =>
					requestAnimationFrame(() => requestAnimationFrame(done)),
				);
				window.verdict = 'pass';
			});
			assert.equal(await title.inputValue(), 'New entry');
			assert.deepEqual(await values(), before);
			assert.equal(updates, 0);
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.equal((await values()).widgets[0].title, 'New entry');
			assert.equal(updates, 1);
		},
	);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode +
			' widget navigation follows the board, skips read-only entries and waits for validation',
		{ skip, timeout: 85000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			const board = block ? await gutenberg(page) : await draft(page);
			const example = (title, grid, cell, options = {}) => ({
				title,
				text: 'Visit ' + title,
				panels_info: { class: 'WP_Widget_Text', grid, cell, ...options },
			});
			// The saved widget list is deliberately out of board order.
			const document = {
				grids: [{ cells: 2 }, { cells: 1 }],
				grid_cells: [
					{ grid: 0, weight: 0.5 },
					{ grid: 0, weight: 0.5 },
					{ grid: 1, weight: 1 },
				],
				widgets: [
					example('Pier', 1, 0),
					example('Bay', 0, 0),
					example('Template', 0, 0, { read_only: true }),
					{
						title: 'Places',
						panels_info: { class: 'WP_Widget_Categories', grid: 0, cell: 1 },
					},
				],
			};
			if (block) await insert(page, { panelsData: document });
			else
				await page.evaluate(
					(record) => window.soPanelsBuilderView.setData(record),
					document,
				);
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			const read = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
			const modal = dialog(page);
			const previous = control(modal, 'Previous widget');
			const next = control(modal, 'Next widget');
			const title = textbox(page, 'Title');
			const category = textbox(page, 'Title:');
			await board.locator('.sop-card-main').first().click();
			await title.waitFor();
			const before = await read();
			assert.equal(await title.inputValue(), 'Bay');
			assert.ok(await previous.isDisabled());
			const save = modal.getByRole('checkbox', { name: 'Save all changes now' });
			await save.check();
			const initial = page.url();
			await next.press('Enter');
			await category.waitFor();
			assert.equal(await category.inputValue(), 'Places');
			assert.ok(await save.isChecked());
			assert.deepEqual(await read(), before, 'Reviewing a widget should leave it untouched');
			await category.fill('Dunes');
			await page.evaluate(() => {
				jQuery(document).one(
					'close_dialog_validation.navigate',
					() => new Promise((resolve) => (window.finishNavigation = resolve)),
				);
			});
			await next.click();
			await control(modal, 'Stop waiting').waitFor();
			assert.ok(await previous.isDisabled());
			assert.ok(await next.isDisabled());
			await page.evaluate(() => window.finishNavigation(false));
			await modal.getByText(/widget could not be saved/).waitFor();
			assert.deepEqual(await read(), before);
			assert.equal(await category.inputValue(), 'Dunes');
			assert.ok(await category.evaluate((node) => node === node.ownerDocument.activeElement));
			await next.click();
			await title.waitFor();
			assert.equal(await title.inputValue(), 'Pier');
			assert.ok(await next.isDisabled());
			assert.ok(await save.isChecked());
			await title.fill('Lighthouse');
			await previous.press('Space');
			await category.waitFor();
			assert.equal(await category.inputValue(), 'Dunes');
			await previous.click();
			await title.waitFor();
			assert.equal(await title.inputValue(), 'Bay');
			assert.ok(await previous.isDisabled());
			assert.equal(page.url(), initial);
			await save.uncheck();
			await control(modal, 'Cancel').click();
			await modal.waitFor({ state: 'hidden' });
			const edited = await read();
			assert.deepEqual(
				edited.widgets.map((entry) => entry.title),
				['Lighthouse', 'Bay', 'Template', 'Dunes'],
			);
			assert.deepEqual(edited.widgets[2], before.widgets[2]);
			await control(board, 'Undo').click();
			assert.equal((await read()).widgets[0].title, 'Pier');
			await control(board, 'Undo').click();
			assert.deepEqual(await read(), before);
		},
	);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode +
			' duplicates edited settings and deletes from the dialog without losing the original',
		{ skip, timeout: 95000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			const board = block ? await gutenberg(page) : await draft(page);
			const document = {
				grids: [
					{ cells: 1, label: 'Coast', style: { background: '#edf3f6' } },
					{ cells: 1, label: 'Inland' },
				],
				grid_cells: [
					{ grid: 0, weight: 1, style: { class: 'place' } },
					{ grid: 1, weight: 1 },
				],
				widgets: [
					{
						title: 'Bay',
						text: 'The bay',
						panels_info: {
							class: 'WP_Widget_Text',
							grid: 0,
							cell: 0,
							widget_id: 'one',
							style: { class: 'caption' },
						},
					},
					{
						title: 'Hill',
						text: 'The hill',
						panels_info: { class: 'WP_Widget_Text', grid: 1, cell: 0, read_only: true },
					},
				],
			};
			if (block) await insert(page, { panelsData: document });
			else
				await page.evaluate(
					(record) => window.soPanelsBuilderView.setData(record),
					document,
				);
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			const read = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
			const modal = dialog(page);
			const rows = board.locator('.sop-row-label');
			const widgets = board.locator('.sop-card-main');
			const closed = () => modal.waitFor({ state: 'hidden' });
			const title = textbox(page, 'Title');
			const label = textbox(page, 'Row label');
			const initial = page.url();
			const original = await read();
			await widgets.first().click();
			await title.fill('Cove');
			await modal.getByRole('checkbox', { name: 'Save all changes now' }).check();
			await page.evaluate(() => {
				jQuery(document).one('close_dialog_validation.copy', () => false);
			});
			await control(modal, 'Duplicate widget').press('Enter');
			await modal.getByText(/widget could not be saved/).waitFor();
			assert.deepEqual(await read(), original);
			assert.equal(await title.inputValue(), 'Cove');
			await control(modal, 'Duplicate widget').click();
			await closed();
			const pair = await read();
			assert.deepEqual(
				pair.widgets.map((widget) => widget.title),
				['Bay', 'Cove', 'Hill'],
			);
			assert.equal(pair.widgets[0].panels_info.widget_id, 'one');
			assert.notEqual(pair.widgets[1].panels_info.widget_id, 'one');
			assert.deepEqual(pair.widgets[1].panels_info.style, { class: 'caption' });
			await widgets.nth(1).click();
			await title.fill('Pending');
			await control(modal, 'Delete widget').click();
			await control(modal, 'Cancel').click();
			assert.equal(await title.inputValue(), 'Pending');
			assert.deepEqual(await read(), pair);
			await control(modal, 'Delete widget').press('Space');
			await control(modal, 'Delete').click();
			await closed();
			assert.deepEqual(
				(await read()).widgets.map((widget) => widget.title),
				['Bay', 'Hill'],
			);
			await control(board, 'Undo').click();
			assert.deepEqual(await read(), pair);
			await rows.first().click();
			await label.fill('Shore');
			await control(modal, 'Duplicate row').click();
			await closed();
			const copy = await read();
			assert.deepEqual(
				copy.grids.map((row) => row.label),
				['Coast', 'Shore', 'Inland'],
			);
			assert.deepEqual(copy.grids[1].style, copy.grids[0].style);
			assert.deepEqual(copy.grid_cells[1].style, copy.grid_cells[0].style);
			const inCopy = copy.widgets.filter((widget) => Number(widget.panels_info.grid) === 1);
			assert.deepEqual(
				inCopy.map((widget) => widget.title),
				['Bay', 'Cove'],
			);
			assert.equal(
				new Set(copy.widgets.slice(0, 4).map((widget) => widget.panels_info.widget_id))
					.size,
				4,
			);
			await rows.nth(1).click();
			await label.fill('Still editing');
			await control(modal, 'Delete row').click();
			await control(modal, 'Cancel').click();
			assert.equal(await label.inputValue(), 'Still editing');
			assert.deepEqual(await read(), copy);
			await control(modal, 'Delete row').click();
			await control(modal, 'Delete').click();
			await closed();
			assert.deepEqual(await read(), pair);
			await control(board, 'Undo').click();
			assert.deepEqual(await read(), copy);
			await rows.last().click();
			await label.waitFor();
			assert.equal(
				await control(modal, 'Delete row').count(),
				0,
				'Protect read-only children',
			);
			await control(modal, 'Cancel').click();
			await closed();
			assert.equal(page.url(), initial, 'Only Apply and save should save the entire post');
		},
	);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode + ' reopens a gallery after WordPress filters duplicate attachments',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			let board = block ? await gutenberg(page) : await draft(page);
			const files = await page.evaluate(() =>
				wp.apiFetch({ path: '/wp/v2/media?media_type=image&per_page=1' }),
			);
			const first = files[0]?.id ?? 990017;
			const second = first + 990018;
			const source = {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						ids: [first, first, second],
						title: 'Tide pools',
						panels_info: { class: 'WP_Widget_Media_Gallery', grid: 0, cell: 0, id: 0 },
					},
				],
			};
			if (block) await insert(page, { panelsData: source });
			else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page))
					.widgets[0];
			async function save() {
				if (block) board = await gutenberg(page, await saveBlock(page));
				else await saveClassic(page);
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			}
			await save();
			const original = await read();
			// Core removes the duplicate but keeps its neighbors at 0 and 2.
			assert.deepEqual(original.ids, { 0: first, 2: second });
			const card = board.locator('.sop-card-main');
			const modal = dialog(page);
			const gallery = modal.locator('.sop-media-selection [role=group]');
			await card.click();
			await gallery.last().waitFor();
			assert.deepEqual(
				await gallery.evaluateAll((nodes) =>
					nodes.map((node) => node.getAttribute('aria-label')),
				),
				['Attachment ' + first, 'Attachment ' + second],
			);
			if (files.length) {
				await control(modal, 'Select images').click();
				const media = page.locator('.media-modal').last();
				await media.waitFor();
				const library = media.getByRole('tab', { name: 'Media Library' });
				if (await library.isVisible()) await library.click();
				await media
					.locator('.attachment.selected[data-id="' + first + '"]')
					.first()
					.waitFor();
				await control(media, 'Use selection').click();
				await media.waitFor({ state: 'hidden' });
			}
			await apply(page);
			assert.deepEqual((await read()).ids, original.ids);
			await card.click();
			await control(gallery.last(), 'Move up').press('Enter');
			await apply(page);
			assert.deepEqual((await read()).ids, [second, first]);
			await save();
			const saved = await read();
			assert.equal(saved.title, original.title);
			assert.deepEqual(saved.ids, [second, first]);
		},
	);

test(
	'A paged gallery keeps missing IDs, custom sizes and keyboard focus while reordering',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.setViewportSize({ width: 375, height: 812 });
		const ids = Array.from({ length: 14 }, (_, i) => 990000 + i);
		const document = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Unresolved photos',
					ids,
					size: 'former-theme-crop',
					columns: 13,
					link_type: 'none',
					panels_info: { class: 'WP_Widget_Media_Gallery', grid: 0, cell: 0 },
				},
				{
					title: 'From a URL',
					url: url('wp-includes/images/blank.gif'),
					width: 84,
					height: 42,
					caption: 'Line one\nLine two',
					attachment_id: 0,
					panels_info: { class: 'WP_Widget_Media_Image', grid: 0, cell: 0 },
				},
			],
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), document);
		const cards = board.locator('.sop-card-main');
		const modal = dialog(page);
		const selected = (name) => modal.getByRole('combobox', { name, exact: true });
		const image = modal.getByRole('group', { name: 'Attachment ' + ids[11], exact: true });
		const focused = (button) =>
			button.evaluate((element) => element === element.ownerDocument.activeElement);
		await cards.first().click();
		assert.equal(await selected('Image size').inputValue(), 'former-theme-crop');
		assert.equal(await selected('Columns').inputValue(), '13');
		assert.equal(await selected('Link to').inputValue(), 'none');
		assert.equal(await modal.locator('.sop-media-selection li').count(), 12);
		const first = modal.locator('.sop-media-selection [role=group]').first();
		await control(modal, 'Next').press('Enter');
		assert.equal(await first.getAttribute('aria-label'), 'Attachment ' + ids[12]);
		assert.ok(await focused(first));
		// Even an item outside the normal Tab sequence should regain
		// focus after TinyMCE runs its delayed resize behind the dialog.
		await page.evaluate(() => {
			jQuery(document).trigger('wp-window-resized');
		});
		assert.ok(await focused(first));
		await page.keyboard.press('Backspace');
		assert.ok(await focused(first));
		await page.keyboard.press('Tab');
		assert.ok(await focused(control(first, 'Move up')));
		await control(modal, 'Previous').press('Enter');
		assert.equal(await first.getAttribute('aria-label'), 'Attachment ' + ids[0]);
		assert.ok(await focused(first));
		const down = control(image, 'Move down');
		await down.press('Enter');
		assert.equal(await modal.locator('.sop-media-selection li').count(), 2);
		assert.ok(await focused(down));
		await down.press('Space');
		assert.ok(await focused(control(image, 'Move up')));
		assert.ok(await modal.evaluate((dialog) => dialog.scrollWidth <= dialog.clientWidth + 1));
		await apply(page);
		await modal.waitFor({ state: 'hidden' });
		const after = await layout(page);
		assert.deepEqual(after.widgets[0].ids, [...ids.slice(0, 11), ids[12], ids[13], ids[11]]);
		assert.equal(after.widgets[0].size, 'former-theme-crop');
		assert.equal(after.widgets[0].columns, 13);
		await cards.first().click();
		await control(modal, 'Clear').press('Enter');
		assert.ok(await focused(control(modal, 'Select images')));
		// Core debounces this event after a viewport change. In older
		// WebKit runs the underlying TinyMCE took focus during wpAutoResize.
		await page.evaluate(() => {
			jQuery(document).trigger('wp-window-resized');
		});
		assert.ok(await focused(control(modal, 'Select images')));
		await control(modal, 'Cancel').click();
		await control(modal, 'Discard changes').click();
		await modal.waitFor({ state: 'hidden' });
		assert.deepEqual(await layout(page), after);
		await cards.last().click();
		assert.equal(await textbox(page, 'Caption').inputValue(), 'Line one\nLine two');
		assert.equal(await selected('Image size').count(), 0);
		const width = modal.getByRole('spinbutton', { name: 'Width' });
		assert.equal(await width.inputValue(), '84');
		await width.fill('96');
		await apply(page);
		const updated = (await layout(page)).widgets[1];
		assert.equal(Number(updated.width), 96);
		assert.equal(updated.height, 42);
		assert.equal(updated.caption, document.widgets[1].caption);
	},
);
