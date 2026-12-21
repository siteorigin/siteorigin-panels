<?php
/** Verify the named plugin callbacks a theme can invoke, remove or replace. */
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run the extension tests as an administrator on a disposable site.' );
}

require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';

$checks   = 0;
$expect   = static function ( $value, $why ) use ( &$checks ) {
	if ( ! $value ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$settings = static function ( $options ) {
	$options['home-page']              = true;
	$options['live-editor-quick-link'] = true;
	return $options;
};
$builder  = SiteOrigin_Panels::single();
$renderer = SiteOrigin_Panels_Renderer::single();
$expect( 1 === has_action( 'wp_enqueue_scripts', array( $renderer, 'enqueue_styles' ) ), 'The public frontend style callback moved.' );
$expect( 10 === has_action( 'wp_enqueue_scripts', array( $builder, 'generate_post_css' ) ), 'Themes cannot replace page CSS at the default priority.' );
$expect( 10 === has_filter( 'siteorigin_panels_widgets', array( SiteOrigin_Panels_Admin_Widget_Dialog::single(), 'add_recommended_widgets' ) ), 'Themes cannot replace recommended widget groups.' );
$expect( 10 === has_action( 'save_post', array( SiteOrigin_Panels_Admin::single(), 'save_post' ) ), 'The classic editor save callback moved.' );
$expect( 10 === has_action( 'wp_restore_post_revision', array( SiteOrigin_Panels_Revisions::single(), 'revisions_restore' ) ), 'The revision restore callback moved.' );
$expect( 10 === has_action( 'dynamic_sidebar_before', array( $renderer, 'enter_widget_area' ) ), 'Missing sidebar start callback.' );
$expect( 10 === has_action( 'rest_api_init', array( SiteOrigin_Panels_AI_Exposure::single(), 'register_routes' ) ), 'Missing layout route callback.' );
$expect( 10 === has_action( 'wp_ajax_so_panels_style_form', array( SiteOrigin_Panels_Styles_Admin::single(), 'action_style_form' ) ), 'Missing style form callback.' );
$expect( 10 === has_action( 'init', array( SiteOrigin_Panels_Compat_Layout_Block::single(), 'register_layout_block' ) ), 'Missing Layout block callback.' );
if ( PHP_VERSION_ID >= 80000 ) {
	$expect( 'row-three' === call_user_func_array( array( $renderer, 'canonicalize_layout_id' ), array( 'id' => 'row-three' ) ), 'PHP named renderer argument changed.' );
	$expect( 'Vendor\\Widget' === call_user_func_array( array( $builder, 'fix_namespace_escaping' ), array( 'class' => 'Vendor\\\\Widget' ) ), 'PHP named class argument changed.' );
}
$expect( 100 === has_action( 'admin_bar_menu', array( $builder, 'admin_bar_menu' ) ), 'Toolbar callback changed.' );
$expect( 10 === has_filter( 'map_meta_cap', array( $builder, 'restrict_panels_data_meta_caps' ) ), 'Missing metadata capability filter.' );
$expect( 5 === has_filter( 'siteorigin_panels_widget_class', array( $builder, 'fix_namespace_escaping' ) ), 'Widget type filter changed.' );
$expect( 100 === has_action( 'init', array( $builder, 'init_compat' ) ), 'Compatibility provider not connected.' );
$expect( 'Studio\\ListView' === $builder->fix_namespace_escaping( 'Studio\\\\ListView' ), 'Escaped class separator changed.' );
$expect( 'Studio\\ListView' === apply_filters( 'siteorigin_panels_widget_class', 'Studio&#92;ListView' ), 'Exported class separator changed.' );
$expect( '' === $builder->fix_namespace_escaping( array() ), 'Non-string widget identifier accepted.' );
foreach ( array( 'Layout', 'PostLoop', 'PostContent' ) as $type ) {
	$class = 'SiteOrigin_Panels_Widgets_' . $type;
	SiteOrigin_Panels::autoloader( $class );
	$expect( is_subclass_of( $class, 'WP_Widget' ), 'Built-in widget unavailable.' );
}
$before = get_included_files();
SiteOrigin_Panels::autoloader( 'Other\\Panel' );
$expect( $before === get_included_files(), 'Unrelated class triggered a load.' );
$admin    = get_current_user_id();
$query    = $GLOBALS['wp_query'];
$old_post = $GLOBALS['post'] ?? null;
$old_bar  = $GLOBALS['show_admin_bar'] ?? null;
$scripts  = $GLOBALS['wp_scripts'] ?? null;
$styles   = $GLOBALS['wp_styles'] ?? null;
$front_id = 0;
$home     = static function () use ( &$front_id ) {
	return $front_id;
};
$static   = static function () {
	return 'page';
};
$attrs    = static function ( $attrs ) {
	$attrs['data-test-builder'] = 'ok';
	return $attrs;
};
$render   = static function ( $callable ) {
	ob_start();
	try {
		$callable();
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
};
try {
	$front_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Extension toolbar fixture',
			'post_content' => '<p>Classic copy</p>',
		)
	);
	$expect( $front_id > 0, 'Could not create a test page.' );
	update_post_meta(
		$front_id,
		'panels_data',
		array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(),
		)
	);
	add_filter( 'siteorigin_panels_settings', $settings, 99 );
	add_filter( 'pre_option_page_on_front', $home );
	add_filter( 'pre_option_show_on_front', $static );
	Settings::single()->clear_cache();
	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $front_id ) );
	$GLOBALS['post']     = get_post( $front_id );
	$bar                 = new WP_Admin_Bar();
	$bar->add_node(
		array(
			'id'    => 'edit',
			'title' => 'Edit',
		)
	);
	$expect( $builder->admin_bar_menu( $bar ) === $bar, 'Toolbar return value changed.' );
	$live = $bar->get_node( 'so_live_editor' );
	$expect( $live && $live->meta['class'] === 'live-edit-page' && strpos( $live->href, 'so_live_editor=1' ) !== false, 'Missing Live Editor on classic layout.' );
	$expect( $bar->get_node( 'edit-home-page' ) && ! $bar->get_node( 'edit' ), 'Custom home editor did not replace Edit.' );
	$GLOBALS['wp_styles'] = new WP_Styles();
	$renderer->enqueue_styles();
	$expect( wp_style_is( 'siteorigin-panels-front', 'registered' ) && ! wp_style_is( 'siteorigin-panels-front' ), 'The enqueue action must register the sheet without loading it on ordinary pages.' );
	show_admin_bar( true );
	$builder->live_edit_link_style();
	$expect( false !== strpos( implode( '', (array) wp_styles()->get_data( 'admin-bar', 'after' ) ), 'live-edit-page' ), 'Live Editor style not attached.' );
	$classes = $builder->body_class( array( 'existing' ) );
	$expect( in_array( 'existing', $classes, true ) && in_array( 'siteorigin-panels-before-js', $classes, true ), 'Builder body context changed.' );
	$expect( 99 === has_action( 'wp_footer', array( $builder, 'strip_before_js_without_front_styles' ) ), 'Footer fallback not scheduled.' );
	$GLOBALS['wp_scripts'] = new WP_Scripts();
	add_filter( 'wp_inline_script_attributes', $attrs );
	$handler = array( $builder, 'strip_before_js_without_front_styles' );
	$markup  = $render( $handler );
	$expect( strpos( $markup, 'siteorigin-panels-before-js' ) !== false && strpos( $markup, 'data-test-builder="ok"' ) !== false, 'Inline script filter not applied.' );
	foreach ( array( 'siteorigin-panels-front', 'siteorigin-panels-front-styles' ) as $script ) {
		wp_register_script( $script, false );
		wp_enqueue_script( $script );
		$expect( $render( $handler ) === '', 'Footer cleared the marker before the layout script.' );
		wp_dequeue_script( $script );
		wp_scripts()->done[] = $script;
		$expect( $render( $handler ) === '', 'Footer repeated the layout script.' );
		wp_scripts()->done = array();
	}
	wp_set_current_user( 0 );
	$anon = $builder->admin_bar_menu( new WP_Admin_Bar() );
	$expect( ! $anon->get_node( 'edit-home-page' ) && ! $anon->get_node( 'so_live_editor' ), 'Anonymous visitor saw editing links.' );
	wp_set_current_user( $admin );
	wp_update_post(
		array(
			'ID'           => $front_id,
			'post_content' => '<!-- wp:paragraph --><p>Published block</p><!-- /wp:paragraph -->',
		)
	);
	$GLOBALS['post'] = get_post( $front_id );
	$bar             = new WP_Admin_Bar();
	$bar->add_node(
		array(
			'id'    => 'edit',
			'title' => 'Edit',
		)
	);
	$builder->admin_bar_menu( $bar );
	$expect( $bar->get_node( 'edit' ) && ! $bar->get_node( 'edit-home-page' ) && ! $bar->get_node( 'so_live_editor' ), 'Inactive classic data hijacked the block editor.' );
	$GLOBALS['wp_query']          = new WP_Query();
	$GLOBALS['wp_query']->is_home = true;
	$blog                         = $builder->admin_bar_menu( new WP_Admin_Bar() );
	$expect( $blog->get_node( 'edit-home-page' ) && ! $blog->get_node( 'so_live_editor' ), 'Blog home link missing.' );
	WP_CLI::success( "$checks public plugin API checks passed." );
} finally {
	wp_set_current_user( $admin );
	remove_filter( 'siteorigin_panels_settings', $settings, 99 );
	remove_filter( 'pre_option_page_on_front', $home );
	remove_filter( 'pre_option_show_on_front', $static );
	remove_filter( 'wp_inline_script_attributes', $attrs );
	remove_action( 'wp_footer', array( $builder, 'strip_before_js_without_front_styles' ), 99 );
	Settings::single()->clear_cache();
	$GLOBALS['wp_query']       = $query;
	$GLOBALS['post']           = $old_post;
	$GLOBALS['wp_styles']      = $styles;
	$GLOBALS['wp_scripts']     = $scripts;
	$GLOBALS['show_admin_bar'] = $old_bar;
	if ( $front_id ) {
		wp_delete_post( $front_id, true );
	}
}
