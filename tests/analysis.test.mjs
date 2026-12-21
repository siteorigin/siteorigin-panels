import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fragment, layouts, missing, parts, replaceLayouts, sections } from '../editor/analysis.ts';

const page = (label) => ({
	grids: [{ cells: 1, label }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets: [],
});
const prefix = '<!-- wp:siteorigin-panels/layout-block ';
const close = '<!-- /wp:siteorigin-panels/layout-block -->';
const start = (fields) => prefix + JSON.stringify(fields) + ' -->';
const block = (fields) => prefix + JSON.stringify(fields) + ' /-->';

test('SEO projection replaces each layout once while preserving every neighbouring block comment', () => {
	const before = '<!-- wp:group --><div class="wp-block-group"><p>Río.</p>\n';
	const first = block({ panelsData: page('Breathe') });
	const middle = '\n<!-- wp:sowb/button {"instance":{"text":"More"}} /-->';
	const second =
		start({ panelsData: JSON.stringify(page('Imagine')) }) +
		'<article>Last <em>saved</em>.</article>' +
		close;
	const after = '<!-- wp:gallery /--></div><!-- /wp:group -->';
	const source = before + first + middle + second + after;
	const document = parts(source);
	assert.equal(layouts(document).length, 2);
	const render = ({ layout }) => '<h2>' + layout.grids[0].label + '</h2>';
	const html = replaceLayouts(document, render);
	assert.equal(html, before + '<h2>Breathe</h2>' + middle + '<h2>Imagine</h2>' + after);
	assert.equal(sections(document, render).join(''), html);
	assert.equal(layouts(document)[1].fallback, '<article>Last <em>saved</em>.</article>');
});

test('SEO analysis accepts historic content previews and ignores unrelated or unfinished blocks', () => {
	const saved = '<p>Saved body</p>';
	const old = block({ contentPreview: saved });
	const outer = start({ panelsData: page('Outer') }) + old + close;
	const unfinished = start({ panelsData: page('Open') }) + 'Next paragraph';
	const unrelated = '<!-- wp:siteorigin-panels/layout-block-extra /-->';
	const source = old + outer + unrelated + unfinished;
	const doc = parts(source);
	assert.equal(layouts(doc).length, 2);
	assert.equal(layouts(doc)[0].fallback, saved);
	assert.equal(layouts(doc)[1].fallback, old);
	assert.equal(
		replaceLayouts(doc, (item) => (item.layout ? 'NEW' : item.fallback)),
		saved + 'NEW' + unrelated + unfinished,
	);
	assert.deepEqual(parts(unrelated), [unrelated]);
	const malformed = parts(block({ panelsData: 'broken' }));
	assert.equal(layouts(malformed)[0].layout, undefined);
	assert.deepEqual(missing(malformed, new Map()), []);
});

test('SEO rendering batches unique layouts and caches even an intentionally empty response', () => {
	const items = Array.from({ length: 44 }, (_, i) => fragment(page('Page ' + i)));
	const cache = new Map([[items[0].key, '']]);
	const groups = missing([...items, 'Native', ...items], cache);
	assert.deepEqual(
		groups.map((group) => group.length),
		[20, 20, 3],
	);
	assert.equal(groups[0][0], items[1]);
});
