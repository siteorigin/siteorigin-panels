import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { engine } from './browser/engine.mjs';

const { WP_CLI_PATH, WP_ROOT, WP_USER } = process.env;
const skip =
	WP_CLI_PATH && WP_ROOT && WP_USER
		? false
		: 'Provide WP_CLI_PATH, WP_ROOT and WP_USER on a local WordPress fixture.';
const near = (actual, expected, label) => {
	assert.ok(Math.abs(actual - expected) < 1, label + ': ' + actual + ' vs ' + expected);
};
function documentFor(mode) {
	return execFileSync(
		'php',
		[
			'-d',
			'memory_limit=512M',
			WP_CLI_PATH,
			'--path=' + WP_ROOT,
			'--user=' + WP_USER,
			'eval-file',
			fileURLToPath(new URL('./browser/grid.php', import.meta.url)),
			mode,
		],
		{ encoding: 'utf8' },
	).trim();
}
async function measure(page, width) {
	await page.setViewportSize({ width, height: 800 });
	return page.evaluate(() => {
		const one = (selector) => {
			const node = document.querySelector(selector);
			const style = getComputedStyle(node);
			const { x, y, width, height } = node.getBoundingClientRect();
			return {
				x,
				y,
				width,
				height,
				padding: style.paddingTop,
				margin: style.marginBottom,
				border: style.borderLeftWidth,
				color: style.color,
				mode: style.display,
			};
		};
		return {
			row: one('#pg-317-0'),
			outer: one('#pg-317-0 > .panel-row-style'),
			cells: [0, 1, 2].map((i) => one('#pgc-317-0-' + i)),
			kept: [0, 1].map((i) => one('#pgc-317-1-' + i)),
			widget: one('#panel-317-0-0-0'),
			decor: one('#panel-317-0-0-0 .panel-widget-style'),
			last: one('#panel-317-0-0-1'),
			heading: one('#panel-317-0-0-0 h3'),
			tall: one('#pg-317-2 > .panel-row-style'),
			layers: document.querySelectorAll('.panel-background-overlay .shore-backdrop').length,
			overflow: document.documentElement.scrollWidth - innerWidth,
		};
	});
}
test(
	'Disabling the widget gap lets a Classic theme control spacing and cancels the Modern fallback',
	{ skip, timeout: 90000 },
	async (t) => {
		const browser = await engine.launch();
		t.after(() => browser.close());
		const page = await browser.newPage();
		await page.route('**/*', (route) =>
			['127.0.0.1', '[::1]', 'localhost'].includes(new URL(route.request().url()).hostname)
				? route.continue()
				: route.abort(),
		);
		for (const layout of ['classic', 'classic-legacy', 'modern', 'modern-legacy']) {
			for (const position of ['sheet', 'inline']) {
				const mode = layout + '-' + position + '-no-gap';
				await page.setContent(documentFor(mode));
				const first = page.locator('#panel-317-0-0-0');
				const gap = () => first.evaluate((e) => getComputedStyle(e).marginBottom);
				assert.ok(await page.locator('link[rel="stylesheet"]').evaluate((e) => !!e.sheet));
				for (const width of [1280, 390]) {
					await page.setViewportSize({ width, height: 800 });
					assert.equal(await gap(), '0px', mode + ' at ' + width);
				}
				if (layout.startsWith('classic')) {
					await page.addStyleTag({ content: '.so-panel { margin-bottom: 11px }' });
					assert.equal(await gap(), '11px', mode + ' with theme spacing');
				}
			}
		}
	},
);
test(
	'Responsive grid, spacing and background extension hooks preserve outer and inner boxes',
	{ skip, timeout: 120000 },
	async (t) => {
		const browser = await engine.launch();
		t.after(() => browser.close());
		const page = await browser.newPage();
		await page.route('**/*', (route) =>
			['127.0.0.1', '[::1]', 'localhost'].includes(new URL(route.request().url()).hostname)
				? route.continue()
				: route.abort(),
		);
		await t.test('Classic keeps direct theme selectors and both link states', async () => {
			for (const mode of [
				'classic-selectors',
				'classic-selectors-inline',
				'legacy-classic-selectors',
			]) {
				await page.setContent(documentFor(mode));
				const direct = '#pg-317-1 > .panel-grid-cell > .so-panel > .custom-html-widget > a';
				const links = page.locator(direct);
				assert.equal(await links.count(), 2, mode);
				await page.addStyleTag({ content: direct + ' { letter-spacing: 3px }' });
				for (const width of [1320, 390]) {
					await page.setViewportSize({ width, height: 800 });
					for (const [index, plain, hovered] of [
						[0, 'rgb(17, 102, 72)', 'rgb(65, 66, 98)'],
						[1, 'rgb(116, 32, 85)', 'rgb(136, 60, 24)'],
					]) {
						const link = links.nth(index);
						await page.mouse.move(0, 0);
						const color = () => link.evaluate((node) => getComputedStyle(node).color);
						assert.equal(await color(), plain);
						assert.equal(
							await link.evaluate((node) => getComputedStyle(node).letterSpacing),
							'3px',
						);
						await link.hover();
						assert.equal(await color(), hovered);
					}
				}
			}
		});
		await t.test('Long words stay within Classic cells unless the theme opts out', async () => {
			for (const mode of ['classic', 'legacy-classic']) {
				await page.setContent(documentFor(mode));
				await page.setViewportSize({ width: 390, height: 800 });
				const widget = page.locator('#panel-317-0-0-0');
				await widget.evaluate((node) => {
					document.body.style.overflowWrap = 'normal';
					node.textContent = 'LongWordWithoutSpaces'.repeat(16);
				});
				const wrap = () =>
					widget.evaluate((node) => ({
						wrapping: getComputedStyle(node).overflowWrap,
						inside: node.scrollWidth <= node.clientWidth + 1,
					}));
				assert.deepEqual(await wrap(), { wrapping: 'break-word', inside: true });
				await page.addStyleTag({ content: '.panel-layout { overflow-wrap: inherit; }' });
				assert.deepEqual(await wrap(), { wrapping: 'normal', inside: false });
			}
		});
		await t.test(
			'Only Modern constrains WordPress media unless the theme overrides it',
			async () => {
				for (const mode of ['classic', 'legacy-classic', 'standard', 'legacy']) {
					await page.setContent(documentFor(mode));
					await page.setViewportSize({ width: 360, height: 800 });
					const widget = page.locator('#panel-317-0-0-0');
					await widget.evaluate((node) => {
						node.classList.add('widget_media_image', 'widget_media_gallery');
						node.innerHTML =
							'<figure class="wp-caption" style="width:1024px"><img width="1024" style="max-width:100%" alt="Path"><figcaption>A path</figcaption></figure>' +
							'<div class="gallery-item"><img width="800" height="400" alt="Coast"></div>';
					});
					const inside = await widget.evaluate(
						(node) => node.scrollWidth <= node.clientWidth + 1,
					);
					if (mode.includes('classic')) {
						near(
							(await widget.locator('.wp-caption').boundingBox()).width,
							1024,
							'Original caption width',
						);
					} else {
						assert.ok(inside, mode + ' caption and gallery fit');
					}
					await page.addStyleTag({ content: '.wp-caption { max-width: 100px; }' });
					near(
						(await widget.locator('.wp-caption').boundingBox()).width,
						100,
						'Theme caption rule',
					);
				}
			},
		);
		await t.test(
			'Classic leaves the cell box model to the theme and keeps margin-only widgets unwrapped',
			async () => {
				await page.setContent(documentFor('classic-inline-static-boxes'));
				await page.setViewportSize({ width: 1280, height: 800 });
				const cell = page.locator('#pgc-317-0-0');
				const inner = cell.locator('> .panel-cell-style');
				const widgets = inner.locator('> .so-panel');
				assert.equal(await widgets.count(), 2);
				assert.equal(await widgets.locator('.panel-widget-style').count(), 0);
				assert.equal(
					await widgets.first().evaluate((el) => getComputedStyle(el).marginBottom),
					'29px',
				);
				assert.equal(
					await widgets.last().evaluate((el) => getComputedStyle(el).marginBottom),
					'0px',
				);
				assert.equal(
					await inner.evaluate((el) => getComputedStyle(el).boxSizing),
					'content-box',
				);
				await page.addStyleTag({ content: '*{box-sizing:border-box}' });
				assert.equal(
					await inner.evaluate((el) => getComputedStyle(el).boxSizing),
					'border-box',
				);
				await page.setViewportSize({ width: 390, height: 800 });
				const wrapper = page.locator('#pg-317-0 > .panel-row-style');
				const [padding, direction] = await wrapper.evaluate((el) => [
					getComputedStyle(el).paddingTop,
					getComputedStyle(el).flexDirection,
				]);
				assert.equal(padding, '4px');
				assert.equal(direction, 'row');
			},
		);
		for (const mode of [
			'legacy-classic',
			'legacy-classic-rtl',
			'legacy-classic-inline',
			'legacy-classic-static',
		]) {
			await t.test(mode, async () => {
				const html = documentFor(mode);
				assert.ok(html.includes('panel-legacy-grid'));
				assert.ok(!html.includes('--so-tracks'));
				await page.setContent(html);
				const rtl = mode.includes('rtl');
				for (const width of [1320, 780, 601, 600, 390]) {
					const phone = width <= 600 && !mode.includes('static');
					const state = await measure(page, width);
					const {
						cells: [left, middle, right],
						row,
						outer,
						kept,
						widget,
						last,
					} = state;
					assert.equal(state.overflow, 0);
					assert.equal(outer.mode, 'block');
					assert.equal(row.margin, '47px');
					assert.equal(widget.margin, mode.includes('inline') ? '13px' : '29px');
					assert.equal(last.margin, '0px');
					if (phone) {
						const first = rtl ? left : right;
						const end = rtl ? right : left;
						near(middle.y - first.y - first.height, 29, 'Original mobile spacing');
						near(end.y - middle.y - middle.height, 29, 'Spacing before last cell');
						assert.equal(end.margin, '0px');
						assert.equal(kept[1].margin, '29px');
						near(
							kept[1].y - kept[0].y - kept[0].height,
							29,
							'Same breakpoint for every floating row',
						);
					} else {
						near(left.y, right.y, 'Floats share a line');
						near(middle.x - left.x, left.width, 'Physical direction of legacy floats');
						near(right.width, 2 * left.width, 'Stored proportions');
					}
				}
			});
		}
		for (const mode of [
			'standard',
			'inline',
			'addons',
			'addons-inline',
			'zero-rtl',
			'inline-rtl',
			'legacy',
			'legacy-rtl',
			'legacy-inline',
			'legacy-addons',
			'classic',
			'classic-inline',
			'classic-zero-rtl',
			'classic-inline-rtl',
			'classic-addons',
			'classic-addons-inline',
		]) {
			await t.test(mode, async () => {
				const html = documentFor(mode);
				assert.ok(html.startsWith('<!doctype html>'));
				await page.setContent(html);
				const addons = mode.includes('addons');
				const zero = mode.includes('zero');
				const rtl = mode.includes('rtl');
				const legacy = mode.includes('legacy');
				const classic = mode.includes('classic');
				const inline = mode.includes('inline');
				assert.equal(html.includes('panel-legacy-grid'), legacy);
				assert.equal(html.includes('data-so-layout="classic"'), classic);
				const gutter = zero ? (classic ? 24 : 0) : 18;
				for (const width of [1320, 961, 960, 601, 600, 390, 320]) {
					const phone = width <= 600,
						tablet = width <= 960 && !phone;
					const state = await measure(page, width);
					const {
						cells: [left, middle, right],
						outer,
						row,
						widget,
						decor,
						last,
						heading,
						tall,
						kept,
					} = state;
					assert.equal(state.overflow, 0);
					assert.equal(heading.color, 'rgb(37, 69, 112)');
					// With Classic's 960px range, desktop declarations follow tablet
					// declarations on PHP 8. Inline responsive styles take precedence.
					const useTablet =
						tablet && (!classic || inline || html.includes('data-php-major="7"'));
					assert.equal(outer.padding, phone ? '4px' : useTablet ? '12px' : '20px');
					assert.equal(row.margin, phone ? '21px' : useTablet ? '36px' : '47px');
					assert.equal(
						widget.margin,
						phone
							? addons
								? '4px'
								: zero
									? classic
										? '13px'
										: '0px'
									: '7px'
							: useTablet
								? addons
									? '7px'
									: '11px'
								: '13px',
					);
					assert.equal(decor.padding, phone ? '2px' : useTablet ? '9px' : '18px');
					assert.equal(decor.margin, '0px');
					assert.equal(widget.border, addons ? '3px' : '0px');
					assert.equal(last.margin, addons && !(classic && inline) ? '2px' : '0px');
					if (classic) assert.equal(outer.mode, 'flex');
					assert.equal(state.layers, addons ? 1 : 0);
					near(tall.height, addons ? 600 : 800, 'Full height');
					near(kept[0].y, kept[1].y, 'Never collapse');
					assert.ok(kept[1].width > kept[0].width);
					if (phone) {
						near(
							middle.y - right.y - right.height,
							addons ? 31 : 23,
							'Gap after first visible cell',
						);
						near(
							left.y - middle.y - middle.height,
							23,
							'Gap after second visible cell',
						);
						near(left.width, width - 68, 'Collapsed width');
						near(left.x, right.x, 'Collapsed alignment');
					} else if (classic && tablet) {
						near(
							left.width,
							(width - (useTablet ? 84 : 100)) / 2,
							'Classic tablet column with inner gutter',
						);
						near(middle.x - left.x, left.width, 'Paired columns');
						near(left.y - right.y - right.height, 47, 'Reverse the pair order');
					} else if (legacy) {
						const available = width - 60 - (tablet ? 24 : 40) + gutter;
						assert.equal(outer.mode, 'block');
						near(left.width, available / 4, 'Legacy quarter, including half gutters');
						near(right.width, available / 2, 'Legacy half, including half gutters');
						near(left.y, right.y, 'Legacy desktop columns share a line');
						near(left.y, middle.y, 'Legacy desktop pairs share a line');
						near(
							rtl ? left.x - middle.x : middle.x - left.x,
							left.width,
							'Legacy column order',
						);
					} else {
						near(left.y, middle.y, 'First two on a line');
						near(
							(rtl && !classic ? left.x - middle.x : middle.x - left.x) - left.width,
							gutter,
							'Horizontal gap',
						);
						if (tablet) {
							near(left.width, (width - 84 - gutter) / 2, 'Tablet column');
							near(left.y - right.y - right.height, 47, 'Right on top pairs');
						} else {
							near(right.y, left.y, 'Desktop line');
							near(
								left.width,
								(width - 100 + gutter) * 0.25 - gutter,
								'Quarter width',
							);
							near(right.width, (width - 100 + gutter) * 0.5 - gutter, 'Half width');
						}
					}
				}
			});
		}
	},
);
