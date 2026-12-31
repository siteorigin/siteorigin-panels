import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readColor, rgba, shadowAlpha } from '../editor/colors.ts';

test('The native color picker gets opaque RGB while keeping opacity separately', () => {
	for (const [value, hex, opacity] of [
		['#ABc', '#aabbcc', 1],
		['#ABc0', '#aabbcc', 0],
		['#01357980', '#013579', 128 / 255],
		['rgba( 0, 12, 44, .15 )', '#000c2c', 0.15],
		['rgb(255 0 28 / 12.5%)', '#ff001c', 0.125],
		['rgb(100%,50%,0%)', '#ff8000', 1],
		['transparent', '#000000', 0],
	]) {
		const color = readColor(value);
		assert.equal(color?.hex, hex, value);
		assert.equal(color?.alpha, opacity, value);
	}
	assert.equal(rgba(readColor('#A0C1DE'), 0.00000006), 'rgba(160,193,222,0.00000006)');
	assert.equal(rgba(readColor('rgb(99.5% 1% 30% / 75%)'), 0), 'rgba(99.5%,1%,30%,0)');
});

test('The opacity control leaves theme tokens and unsupported colors intact', () => {
	for (const value of [
		'',
		'red',
		'var(--wp--preset--color--route)',
		'currentColor',
		'hsl(120 10% 15%)',
		'oklab(.57 .07 .02)',
		'rgb(100 20)',
		'rgba(0,0,0,)',
		'rgba(255,0,0,101%)',
		'rgb(256,1,15)',
		'rgb(1x,0,0)',
		'rgba(1,2,3,0);position:fixed',
		'#12345',
	])
		assert.equal(readColor(value), undefined, value);
});

test('Older shadow pairs include zero and are scoped to the two known hex settings', () => {
	const style = { box_shadow_opacity: '0', box_shadow_hover_opacity: 65.5, title_opacity: 20 };
	assert.deepEqual(shadowAlpha('box_shadow_color', '#abc', style), {
		key: 'box_shadow_opacity',
		percent: 0,
	});
	assert.deepEqual(shadowAlpha('box_shadow_hover_color', '#aabbcc', style), {
		key: 'box_shadow_hover_opacity',
		percent: 65.5,
	});
	assert.equal(shadowAlpha('title_color', '#abc', style), undefined);
	assert.equal(shadowAlpha('box_shadow_color', '#abc8', style), undefined);
	assert.equal(shadowAlpha('box_shadow_color', 'rgba(1,2,3,0.55)', style), undefined);
	for (const value of [false, null, ' ', '10vh', '0x10', {}]) {
		assert.equal(
			shadowAlpha('box_shadow_color', '#abc', { box_shadow_opacity: value }),
			undefined,
		);
	}
});
