<?php
use SiteOrigin\Panels\Layout;
require_once __DIR__ . '/../src/Layout.php';

function expectLayout($ok, string $case) {
	if (!$ok) {
		throw new RuntimeException($case);
	}
}

$example = [
	'grids' => [['label' => 'intro'], ['cells' => 1]],
	'grid_cells' => [['grid' => 0], ['grid' => '0'], ['grid' => 1]],
	'widgets' => [
		['info' => ['grid' => '1', 'cell' => '0', 'class' => 'Vendor&#92;Card'], 'text' => '0'],
		['panels_info' => ['grid' => 0, 'cell' => 1, 'class' => 'WP_Widget_Text'], 'theme' => ['custom' => true]],
	],
	'future' => ['extension' => []],
];
expectLayout(Layout::validate($example) === $example, 'Preserve extension fields and order');
expectLayout(Layout::decode(json_encode(json_encode($example))) === $example, 'Old JSON exports');
$rows = Layout::tree($example);
expectLayout($rows[1]['cells'][0]['widgets'][0]['panels_info']['class'] === 'Vendor\\Card', 'Namespaced widget');
expectLayout($rows[0]['cells'][1]['widgets'][0]['panels_info']['widget_index'] === 1, 'Widget index');
expectLayout(!isset($example['widgets'][0]['panels_info']), 'Rendering does not rewrite the input');
expectLayout(Layout::validate(Layout::emptyLayout()) !== null, 'Empty layout');
expectLayout(Layout::validate(['grids' => []]) === null, 'No partial document');
expectLayout(Layout::validate($example + ['version' => 1])['version'] === 1, 'Preserve version');
foreach ([-1, 2, 1.25, null, '', '2', [], 'text', true] as $value) {
	$doc = $example;
	$doc['widgets'][1]['panels_info']['cell'] = $value;
	expectLayout(Layout::validate($doc) === null, 'No orphaned widget');
}
$keyed = ['grids' => ['旧' => []], 'grid_cells' => [['grid' => '旧']]];
expectLayout(Layout::validate($keyed) === null && Layout::validate($keyed, true) !== null, 'Historical row IDs');
expectLayout(Layout::identifier('a-b_4/東京') === 'a-b_4東京', 'Preserve Unicode selectors');
echo "Layout tests passed\n";
