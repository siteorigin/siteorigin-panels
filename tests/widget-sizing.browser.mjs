import { strict as assert } from 'node:assert';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { engine } from './browser/engine.mjs';

test('Widgets retain readable flex children and responsive media at phone widths', async (t) => {
	const browser = await engine.launch();
	t.after(() => browser.close());
	const page = await browser.newPage();
	await page.setContent(
		'<style>body{margin:0 24px}.sow-features-feature{width:calc(33.333% - 25px);display:flex;flex-direction:row-reverse}.sow-icon-container{width:84px;flex:none}.textwidget{font:16px sans-serif}.textwidget h5{margin:0}</style>' +
			'<div class="panel-layout"><div class="panel-grid panel-no-style"><div class="panel-grid-cell">' +
			'<div class="so-panel widget_sow-features">' +
			'<div class="sow-features-feature sow-icon-container-position-">' +
			'<div class="sow-icon-container sow-container-none"> </div>' +
			'<div class="textwidget"><h5>The summit</h5>Look for flowers</div></div>' +
			'<div class="sow-features-feature sow-icon-container-position-">' +
			'<div class="sow-icon-container sow-container-none"><span>✓</span></div></div>' +
			'</div><div class="so-panel"><img width="1024" height="683" alt="" src="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'1024\' height=\'683\'/%3E"></div>' +
			'<div class="so-panel">' +
			'word'.repeat(150) +
			'</div>' +
			'</div></div></div>',
	);
	await page.addStyleTag({
		path: fileURLToPath(new URL('../assets/front.css', import.meta.url)),
	});
	for (const width of [320, 390, 768]) {
		await page.setViewportSize({ width, height: 950 });
		const values = await page.evaluate(() => {
			const body = document.querySelector('.textwidget');
			const img = document.querySelector('.so-panel img');
			const icons = [...document.querySelectorAll('.sow-icon-container')];
			return {
				x: body.getBoundingClientRect().left,
				textWidth: body.clientWidth,
				textHeight: body.clientHeight,
				icons: icons.map((icon) => icon.clientWidth),
				image: [img.clientWidth, img.clientHeight],
				scroll: document.documentElement.scrollWidth,
			};
		});
		assert.ok(values.x >= 24 && values.textWidth >= 64 && values.textHeight <= 110);
		assert.deepEqual(values.icons, [0, 84]);
		assert.equal(values.image[0], width - 48);
		assert.ok(Math.abs(values.image[1] - ((width - 48) * 683) / 1024) < 1);
		assert.equal(values.scroll, width);
	}
});
