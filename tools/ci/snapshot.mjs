/** Check the external staging report at the end of a disposable install. */
import assert from 'node:assert/strict';
import { join } from 'node:path';

export function checkSnapshot(wp, work) {
	const run = (...args) =>
		wp(['--user=builder', '--skip-plugins', '--skip-themes', ...args]).trim();
	const title = 'Winter staging sample';
	const id = run(
		'post',
		'create',
		'--post_type=page',
		'--post_status=draft',
		'--post_title=' + title,
		'--post_content=[gallery ids="15,16"]<p>Example post: 123</p><!-- wp:block {"ref":758619} /-->',
		'--porcelain',
	);
	assert.match(id, /^[1-9][0-9]*$/);
	const capture = () => {
		const output = run('eval-file', join(work, 'tools/upgrade-snapshot.php'), id, id);
		assert.ok(!output.includes(title));
		assert.doesNotMatch(
			output,
			/winter-harbour|15,16|winter_sidebar|post: |post__|"ref"|\b758619\b/,
		);
		const result = JSON.parse(output);
		assert.deepEqual(Object.keys(result.posts), [id]);
		for (const [name, value] of Object.entries(result.posts[id])) {
			if (name !== 'review_on_import') assert.match(value, /^[0-9a-f]{64}$/);
		}
		return result;
	};
	const initial = capture();
	assert.deepEqual(initial.posts[id].review_on_import, ['gallery', 'synced_pattern']);
	assert.deepEqual(capture(), initial);
	run('option', 'add', 'widget_winter_sidebar', '{"_multiwidget":1}', '--format=json');
	const empty = capture();
	assert.equal(empty.empty_widgets.count, initial.empty_widgets.count + 1);
	assert.notEqual(empty.empty_widgets.digest, initial.empty_widgets.digest);
	assert.equal(empty.widget_areas, initial.widget_areas);
	run('post', 'meta', 'add', id, 'panels_data', 'winter-harbour-300x250.png');
	run('option', 'update', 'widget_winter_sidebar', 'winter-harbour');
	const changed = capture();
	assert.notEqual(initial.widget_areas, changed.widget_areas);
	assert.notEqual(initial.posts[id].layout, changed.posts[id].layout);
	assert.deepEqual(changed.posts[id].review_on_import, [
		'gallery',
		'resized_file',
		'synced_pattern',
	]);
	initial.widget_areas = changed.widget_areas;
	initial.posts[id].layout = changed.posts[id].layout;
	initial.posts[id].review_on_import = changed.posts[id].review_on_import;
	assert.deepEqual(initial, changed);
	run('post', 'meta', 'add', id, 'panels_data', 'winter-harbour-300x250.png');
	assert.notEqual(changed.posts[id].layout, capture().posts[id].layout);
	const controls = { url: 'post: 758619', text: 'Winter', posts: { post__in: [758619] } };
	for (const source of [
		controls,
		JSON.stringify(controls),
		{ ...controls, posts: 'post_type=page&amp;post__not_in%5B0%5D=758619' },
	]) {
		run(
			'post',
			'meta',
			'update',
			id,
			'_so_panels_import_source',
			JSON.stringify({ controls: source }),
			'--format=json',
		);
		assert.deepEqual(capture().posts[id].review_on_import, [
			'gallery',
			'post_link',
			'post_selection',
			'resized_file',
			'synced_pattern',
		]);
	}
	console.log('Verified the staging comparison, including duplicate layout metadata.');
}
