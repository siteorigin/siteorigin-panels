<?php
/**
 * Disposable WordPress fixture managed by portability.browser.mjs.
 * Use the public plugin APIs so the page passes through the actual save paths.
 */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Conversion;

if (!defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), ['local','development'], true) || is_multisite() ||
	!current_user_can('manage_options') || !class_exists(Admin::class) || !function_exists('siteorigin_widgets_render_fallback')) {
	throw new RuntimeException('Use an isolated single-site test install with both plugins active.');
}
if (!isset($args[0]) || !preg_match('/^[a-f0-9-]+$/', $args[0])) {
	throw new RuntimeException('A unique fixture name is required.');
}
$suffix = $args[0];
$specs = [
	['Headline', ['headline'=>['text'=>'Out beyond the harbour'], 'sub_headline'=>['text'=>'A guide to the shoreline']]],
	['Editor', ['title'=>'Field journal', 'text'=>'<p>Follow the headland to the lighthouse.</p>']],
	['Button', ['text'=>'Read the route', 'url'=>'/guide/']],
	['Cta', ['title'=>'A quiet place', 'sub_title'=>'Pack a picnic', 'button'=>['text'=>'Plan the day','url'=>'/plan/']]],
	['Features', ['features'=>[['title'=>'The dune path','text'=>'Walk at low tide'], ['title'=>'The ridge','text'=>'Look for fynbos']]]],
	['Tabs', ['title'=>'Before you go','tabs'=>[['title'=>'Access','content_text'=>'Arrive early.'],['title'=>'Route','content_text'=>'Use the footbridge.']]]],
	['Accordion', ['title'=>'Pack list','panels'=>[['title'=>'Equipment','content_text'=>'Bring binoculars.']]]],
	['Hero', ['frames'=>[['content'=>'<h2>Where the cliffs end</h2>','background'=>['color'=>'#e3f4ed']]]]],
	['SiteOrigin_Widgets_Testimonials_Widget', ['testimonials'=>[['name'=>'Mia', 'text'=>'We saw dolphins.']]]],
	['SiteOrigin_Panels_Widgets_Layout', ['panels_data'=>[
		'grids'=>[['cells'=>1]],'grid_cells'=>[['grid'=>0,'weight'=>1]],
		'widgets'=>[['panels_info'=>['class'=>'WP_Widget_Text','grid'=>0,'cell'=>0],'title'=>'Nested note','text'=>'Keep to the path.']],
	]]],
	['SiteOrigin_Widgets_ContactForm_Widget', ['title'=>'Ask the guide','display_title'=>true,'settings'=>['to'=>'staff-only@example.test']]],
];
$doc = ['grids'=>[], 'grid_cells'=>[], 'widgets'=>[]];
foreach ($specs as $key=>$entry) {
	list($class, $widget) = $entry;
	$row = (int) floor($key / 2);
	$total = $key + 1 === count($specs) && !($key % 2) ? 1 : 2;
	$doc['grids'][$row] = ['cells'=>$total, 'style'=>['gutter'=>'24px', 'bottom_margin'=>'24px']];
	$doc['grid_cells'][] = ['grid'=>$row,'weight'=>1/$total];
	$widget['panels_info'] = [
		'class'=>strpos($class,'SiteOrigin_') === 0 ? $class : 'SiteOrigin_Widget_' . $class . '_Widget',
		'grid'=>$row, 'cell'=>$key%2, 'widget_id'=>'demo-'.$key,
	];
	$doc['widgets'][] = $widget;
}
$classic = wp_insert_post(['post_type'=>'page','post_title'=>'Shoreline classic ' . $suffix, 'post_status'=>'draft'], true);
if (is_wp_error($classic)) {
	throw new RuntimeException($classic->get_error_message());
}
try {
	Admin::single()->save($classic, $doc);
	$block = Conversion::run($classic, 'block');
	if (is_wp_error($block)) {
		throw new RuntimeException($block->get_error_message());
	}
	$pages = [];
	foreach ([$classic, $block] as $id) {
		wp_update_post(['ID'=>$id, 'post_status'=>'publish']);
		$pages[] = ['id'=>$id, 'url'=>get_permalink($id)];
	}
	echo wp_json_encode($pages, JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
	wp_delete_post($classic, true);
	if (!empty($block) && is_int($block)) {
		wp_delete_post($block, true);
	}
	throw $error;
}
