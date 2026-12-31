<?php
/** Run once per provider on a local single-site install. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\AdminAssets;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\PageLayer;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Requires a disposable test site with an administrator.' );
}
class Panels_Sample_Form_Widget extends WP_Widget {
	public function __construct() {
		parent::__construct( 'gform_widget', 'Sample form' );
	}
	public function widget( $args, $instance ) {
		if ( ! empty( $instance['disable_scripts'] ) && apply_filters( 'gform_disable_print_form_scripts', false ) ) {
			echo 'Form script suppressed';
		}
	}
}
$checks    = 0;
$expect    = static function ( $condition, $why ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$providers = array( 'core' );
$posts     = array();
$create    = static function ( $type = 'page' ) use ( &$posts ) {
	$id = wp_insert_post(
		array(
			'post_title'   => 'Test ' . $type,
			'post_type'    => $type,
			'post_content' => 'Original text',
			'post_status'  => 'publish',
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$posts[] = $id;
	return $id;
};
$doc       = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
			'title'       => 'Trail notes',
			'text'        => "On the parent page \\ the ranger's message",
		),
	),
);
$old       = $GLOBALS['post'] ?? null;
$screen    = $GLOBALS['current_screen'] ?? null;
try {
	$page            = $create();
	$parent          = get_post( $page );
	$GLOBALS['post'] = $parent;
	update_post_meta( $page, 'panels_data', wp_slash( $doc ) );
	$child                       = $create( 'post' );
	$story                       = $doc;
	$story['widgets'][0]['text'] = 'Inside the embedded story';
	update_post_meta( $child, 'panels_data', wp_slash( $story ) );
	$cycle = 0;
	$feed  = static function ( $html, $id ) use ( $page, $child, $expect, &$cycle ) {
		$prior = $GLOBALS['post'];
		try {
			if ( (int) $id === $page ) {
				$GLOBALS['post'] = get_post( $child );
				foreach ( array( 1, 2 ) as $i ) {
					$html .= Plugin::single()->generate_post_content( 'Fallback story' );
				}
			} elseif ( (int) $id === $child ) {
				++$cycle;
				$GLOBALS['post'] = get_post( $page );
				$expect( Plugin::single()->generate_post_content( 'Circular reference' ) === 'Circular reference', 'The Blog widget recursed into its parent.' );
			}
			return $html;
		} finally {
			$GLOBALS['post'] = $prior;
		}
	};
	add_filter( 'siteorigin_panels_render', $feed, 10, 2 );
	try {
		$output = Plugin::single()->generate_post_content( 'Parent fallback' );
		$expect( $cycle === 2 && substr_count( $output, 'Inside the embedded story' ) === 2, 'The second loop could not render a child post layout.' );
		$expect( get_the_ID() === $page && substr_count( $output, 'On the parent page' ) === 1, 'Nested content replaced the outer page.' );
	} finally {
		remove_filter( 'siteorigin_panels_render', $feed );
	}
	$expect( Admin::single()->is_core_js_widget( Widgets::registered( 'WP_Widget_Text' ) ) && ! Admin::single()->is_core_js_widget( Widgets::registered( 'WP_Widget_Search' ) ), 'Core JavaScript widget detection failed.' );
	$form    = new Panels_Sample_Form_Widget();
	$args    = siteorigin_gravity_forms_override_disable_print_scripts( array(), $form, get_class( $form ) );
	$preview = Html::capture(
		static function () use ( $form, $args ) {
			Compatibility::display( $form, array(), $args );
		}
	);
	$expect( $preview === 'Form script suppressed' && ! apply_filters( 'gform_disable_print_form_scripts', false ), 'The Gravity Forms hook contract leaked to a different widget.' );
	$expect( siteorigin_gravity_forms_override_disable_print_scripts( array(), null, 'gone' ) === array(), 'Missing widgets must be ignored.' );
	$expect( siteorigin_panels_photon_exclude_parallax( false, '', '<img data-siteorigin-parallax>' ) && ! siteorigin_panels_photon_exclude_parallax( false, '', array() ), 'Parallax image recognition failed.' );
	$expect( ! siteorigin_panels_photon_exclude_parallax_srcset( true, '', array() ), 'Parallax source set should not be rewritten.' );
	$expect( Widgets::registered( 'AMP_Widget_Text' ) instanceof WP_Widget_Text, 'Historic AMP Text has no core successor.' );
	$amp = Widgets::update(
		'AMP_Widget_Text',
		array(
			'text' => 'New',
			'amp'  => array( 'custom' => 'café' ),
		),
		array(),
		true
	);
	$expect( ( $amp['amp']['custom'] ?? null ) === 'café', 'An imported AMP widget lost its own settings.' );
	$amp['amp']['custom'] = 'fjord';
	$again                = Widgets::update(
		'AMP_Widget_Text',
		array(
			'text' => 'Changed',
			'amp'  => array( 'custom' => 'crête' ),
		),
		$amp,
		true
	);
	$expect( ( $again['amp']['custom'] ?? null ) === 'crête' && $again['text'] === 'Changed', 'An AMP widget could not update its own settings.' );
	$calendar = Widgets::registered( 'WP_Widget_Calendar' );
	$expect( $calendar === Widgets::registered( 'PLL_Widget_Calendar' ), 'A Polylang 3.7 calendar could not be opened.' );
	$expect( $calendar instanceof WP_Widget_Calendar && $calendar === Widgets::registered( 'WP_Syntex\Polylang\Widgets\Calendar' ), 'Polylang Calendar could not be resolved after a plugin state change.' );
	$input    = array(
		'extended_widget_opts' => array(
			'devices' => array(
				'options' => 'hide',
				'mobile'  => 1,
				'desktop' => '0',
				'tablet'  => '',
			),
		),
		'text'                 => 'Visible text',
	);
	$settings = Widgets::update( 'WP_Widget_Text', $input, array(), true );
	$expect( ! empty( $settings['extended_widget_opts']['devices']['mobile'] ) && ! isset( $settings['siteorigin'] ), 'A core widget discarded extension settings or retained the transient flag.' );
	// REST requests may have no admin-only update callbacks. WP_Widget_Text
	// also carries every previous field forward, including unselected options.
	$revised = $input;
	unset( $revised['extended_widget_opts']['devices']['mobile'] );
	$revised['extended_widget_opts']['class']['classes'] = 'revised-coast';
	$saved = Widgets::update( 'WP_Widget_Text', $revised, $settings, true );
	$expect( ! isset( $saved['extended_widget_opts']['devices']['mobile'] ) && ( $saved['extended_widget_opts']['class']['classes'] ?? '' ) === 'revised-coast', 'A second save retained the first device settings.' );
	$missing = Widgets::update( 'WP_Widget_Text', array( 'text' => 'New text only' ), $saved, true );
	$expect( $missing['extended_widget_opts'] === $saved['extended_widget_opts'], 'Omitting the provider panel cleared its settings.' );
	$all = Widgets::update( 'WP_Widget_Text', array( 'pll_lang' => '0' ), array( 'pll_lang' => 'fr' ), true );
	$expect( ! isset( $all['pll_lang'] ), 'A second save could not clear the language outside the admin.' );
	foreach ( array(
		'WP_Widget_Text'        => 'text',
		'WP_Widget_Custom_HTML' => 'content',
	) as $class => $field ) {
		$translated = array(
			$field      => 'The coast',
			'languages' => array(
				'fr' => '<em>La côte</em>',
				'de' => 'Die Küste',
			),
		);
		$first      = Widgets::update( $class, $translated, array(), true );
		$expect( ( $first['languages'] ?? null ) === $translated['languages'], 'A fresh widget lost translations during conversion.' );
		$second = Widgets::update( $class, array( $field => 'The trail' ), $first, true );
		$expect( $second['languages'] === $first['languages'], 'An editor without translation fields removed prior translations.' );
		$locales = array( 'fr' => 'Le sentier' );
		$third   = Widgets::update( $class, array( 'languages' => $locales ) + $translated, $second, true );
		$expect( $third['languages'] === $locales, 'A translation edit restored an old locale.' );
		$removed = Widgets::update( $class, array( 'languages' => null ) + $translated, $third, true );
		$expect( ! isset( $removed['languages'] ), 'The translations could not be cleared.' );
	}
	$filter = static function ( $value, $new, $prior ) {
		if ( ! empty( $prior['extended_widget_opts']['devices']['mobile'] ) ) {
			unset( $value['extended_widget_opts'], $value['languages'] );
		}
		return $value;
	};
	add_filter( 'widget_update_callback', $filter, PHP_INT_MAX, 3 );
	try {
		$filtered = Widgets::update( 'WP_Widget_Text', $revised + array( 'languages' => $locales ), $settings, true );
		$expect( ! isset( $filtered['extended_widget_opts'] ) && ! isset( $filtered['languages'] ), 'A callback could not remove extension data.' );
	} finally {
		remove_filter( 'widget_update_callback', $filter, PHP_INT_MAX );
	}
	if ( class_exists( 'WP_Widget_Options' ) ) {
		$providers[]                = 'Widget Options';
		$withOptions                = $doc;
		$withOptions['widgets'][0] += $settings;
		$clean                      = apply_filters( 'siteorigin_panels_data', $withOptions, $page );
		$expect( count( $clean['widgets'][0]['extended_widget_opts']['devices'] ) === 2, 'Unchecked device flags remained enabled.' );
		$html = siteorigin_panels_render( $page, false, $withOptions );
		$expect( strpos( $html, 'extendedwopts-mobile' ) !== false && strpos( $html, 'extendedwopts-desktop' ) === false && strpos( $html, 'extendedwopts-tablet' ) === false, 'Device rules were applied to the wrong viewports.' );
		$expect( $withOptions['widgets'][0]['extended_widget_opts'] === $settings['extended_widget_opts'], 'Presentation changed stored visibility settings.' );
	}
	if ( class_exists( 'PUM_Site' ) ) {
		$providers[]                 = 'Popup Maker';
		$popup                       = $create( 'popup' );
		$inner                       = $doc;
		$inner['widgets'][0]['text'] = 'Only inside the popup';
		update_post_meta( $popup, 'panels_data', wp_slash( $inner ) );
		$model  = new PUM_Model_Popup( $popup );
		$output = $model->get_content();
		$expect( strpos( $output, 'Only inside the popup' ) !== false && strpos( $output, 'parent page' ) === false, 'Popup Maker rendered the parent layout.' );
		$expect( get_the_ID() === $page && strpos( $output, 'id="pl-' . $popup . '"' ) !== false, 'Popup identity leaked into the main query.' );
		$expect( siteorigin_popup_maker( 'Leave alone', false ) === 'Leave alone', 'Empty popup ID fell back to a global post.' );
		wp_update_post(
			array(
				'ID'            => $popup,
				'post_password' => wp_generate_password( 16 ),
			)
		);
		$expect( siteorigin_popup_maker( 'Locked', $popup ) === 'Locked', 'Password-protected popup was rendered.' );

		// A Custom HTML widget relies on Popup Maker's own shortcode pass.
		$album                = $create( 'popup' );
		$layout               = $doc;
		$layout['widgets'][0] = array(
			'panels_info' => array(
				'class' => 'WP_Widget_Custom_HTML',
				'grid'  => 0,
				'cell'  => 0,
			),
			'content'     => '<section>[gallery ids="53,54"]</section>',
		);
		update_post_meta( $album, 'panels_data', wp_slash( $layout ) );
		$calls   = 0;
		$preview = static function ( $value, $attributes ) use ( &$calls ) {
			if ( ( $attributes['ids'] ?? '' ) !== '53,54' ) {
				return $value;
			}
			++$calls;
			return '<figure>Mountain gallery</figure>';
		};
		add_filter( 'post_gallery', $preview, 10, 2 );
		try {
			$output = ( new PUM_Model_Popup( $album ) )->get_content();
			$expect( $calls === 1 && substr_count( $output, 'Mountain gallery' ) === 1 && strpos( $output, '[gallery' ) === false, 'Popup Maker must expand the gallery in a Classic HTML widget exactly once.' );
			$expect( get_the_ID() === $page && get_post_meta( $album, 'panels_data', true ) === $layout, 'Popup shortcode rendering changed the parent or the saved layout.' );
		} finally {
			remove_filter( 'post_gallery', $preview, 10 );
		}
	}
	if ( defined( 'LSOW_VERSION' ) ) {
		$providers[] = 'Livemesh';
		$sample      = array(
			'text' => 'Reserve a place',
			'href' => 'https://example.org/walk/',
		);
		$expect( strpos( Portable::widget( 'LSOW_Button_Widget', $sample ), 'href="https://example.org/walk/"' ) !== false, 'Livemesh link was lost when disabled.' );
		if ( Widgets::registered( 'LSOW_Button_Widget' ) ) {
			$links               = $doc;
			$links['widgets'][0] = $sample + array(
				'panels_info' => array(
					'class' => 'LSOW_Button_Widget',
					'grid'  => 0,
					'cell'  => 0,
				),
			);
			$html                = siteorigin_panels_render( $page, false, $links );
			$expect( strpos( $html, 'Reserve a place' ) !== false && strpos( $html, 'example.org/walk' ) !== false, 'Active Livemesh widget failed to render.' );
		}
		$expect( has_action( 'update_option_lsow_settings', 'siteorigin_panels_lsow_settings_update' ) !== false, 'Missing legacy catalogue hook.' );
	}
	if ( class_exists( 'Jetpack' ) ) {
		$providers[] = 'Jetpack';
		if ( ! class_exists( 'Jetpack_Copy_Post' ) ) {
			require_once JETPACK__PLUGIN_DIR . 'modules/copy-post.php';
		}
		$service = new Jetpack_Copy_Post();
		$draft   = $service->copy_to_draft( $parent );
		if ( is_wp_error( $draft ) ) {
			throw new RuntimeException( $draft->get_error_message() );
		}
		$posts[] = $draft;
		$expect( get_post_status( $draft ) === 'draft' && get_post_meta( $draft, 'panels_data', true ) === $doc, 'Jetpack lost layout metadata or nested slashes.' );
		$other                       = $doc;
		$other['widgets'][0]['text'] = 'Later draft text';
		update_post_meta( $draft, 'panels_data', wp_slash( $other ) );
		do_action( 'jetpack_copy_post', $parent, $draft, array() );
		$expect( get_post_meta( $draft, 'panels_data', false ) === array( $other ), 'Repeat copy appended to or replaced an edited draft.' );
	}
	if ( class_exists( 'YIKES_Custom_Product_Tabs' ) ) {
		$providers[] = 'Yikes';
		$tabs        = new YIKES_Custom_Product_Tabs_Display();
		$markup      = Html::capture(
			static function () use ( $tabs ) {
				$tabs->custom_product_tabs_panel_content(
					'walk',
					array(
						'title'   => 'Trip',
						'content' => 'Friday departure',
					)
				);
			}
		);
		$expect( strpos( $markup, 'Friday departure' ) !== false && strpos( $markup, 'parent page' ) === false, 'A WooCommerce tab was replaced with page content.' );
	}
	if ( defined( 'PAGELAYER_VERSION' ) ) {
		$providers[] = 'PageLayer';
		$manager     = PageLayer::single();
		$previous    = $GLOBALS['pagelayer']->template_header ?? null;
		try {
			$GLOBALS['pagelayer']->template_header = $page;
			do_action( 'get_header', 'test' );
			$expect( ! apply_filters( 'siteorigin_panels_filter_content_enabled', true, $parent ), 'PageLayer header rendered post content.' );
			$manager->enable_panels_in_content( new WP_Query() );
			$expect( $manager->panelsDisabled, 'A secondary query interrupted the template.' );
			$manager->enable_panels_in_content( $GLOBALS['wp_the_query'] );
			$expect( apply_filters( 'siteorigin_panels_filter_content_enabled', true, $parent ), 'The main loop did not re-enable the layout.' );
		} finally {
			$GLOBALS['pagelayer']->template_header = $previous;
		}
	}
	if ( get_template() === 'vantage' ) {
		$providers[]                 = 'Vantage';
		$legacy                      = $doc;
		$legacy['grids'][0]['style'] = array( 'row_stretch' => 'full-width-stretch' );
		$normalized                  = apply_filters( 'siteorigin_panels_data', $legacy, $page );
		$expect( ( $normalized['grids'][0]['style']['padding'] ?? '' ) === '0px 0px 0px 0px', 'Legacy wide row acquired a theme gutter.' );
		$attributes = apply_filters( 'siteorigin_panels_row_style_attributes', array( 'style' => 'color:red;padding-left: 1000px; padding-right: 1000px;' ), array( 'class' => 'wide-grey' ) );
		$expect( $attributes['style'] === 'color:red;', 'Wide grey row kept the legacy padding workaround.' );
	}
	if ( function_exists( 'amp_bootstrap_plugin' ) ) {
		$providers[] = 'AMP';
		$expect( in_array( 'AMP_Widget_Text', apply_filters( 'siteorigin_panels_core_js_widgets', array() ), true ), 'AMP did not register the historic widget alias.' );
		$amp                                       = $doc;
		$amp['widgets'][0]['panels_info']['class'] = 'AMP_Widget_Text';
		$expect( strpos( siteorigin_panels_render( $page, false, $amp ), 'parent page' ) !== false, 'Legacy AMP text was lost.' );
	}
	if ( defined( 'DITTY_VERSION' ) ) {
		$providers[]                                  = 'Ditty';
		$ticker                                       = $doc;
		$ticker['widgets'][0]['panels_info']['class'] = 'ditty_widget';
		$preview                                      = Admin::single()->generate_panels_preview( $page, $ticker );
		$expect( strpos( $preview, 'so-ditty-preview' ) !== false, 'Ticker initialized on an admin preview.' );
		$expect( empty( $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] ) && strpos( siteorigin_panels_render( $page, false, $ticker ), 'so-ditty-preview' ) === false, 'Ticker placeholder leaked to a live page.' );
		set_current_screen( 'page' );
		$manager = AdminAssets::single();
		$keep    = static function ( $list ) {
			return array_merge( $list, array( 'ditty-editor', 'ditty-editor', '', false, array(), null ) );
		};
		add_filter( 'siteorigin_panels_admin_conflict_script_handles', $keep );
		wp_enqueue_script( 'ditty-editor', '/editor.js', array(), '1' );
		wp_enqueue_style( 'ditty-admin', '/style.css', array(), '1' );
		wp_enqueue_script( Editor::SCRIPT );
		$manager->dequeue_conflicting_assets( 'ditty_page_options' );
		$expect( wp_script_is( 'ditty-editor' ) && wp_style_is( 'ditty-admin' ), 'Editor conflict handling affected Ditty screens.' );
		add_filter( 'siteorigin_panels_admin_conflict_should_dequeue', '__return_false' );
		$manager->dequeue_conflicting_assets( 'post.php' );
		remove_filter( 'siteorigin_panels_admin_conflict_should_dequeue', '__return_false' );
		$expect( wp_script_is( 'ditty-editor' ) && wp_style_is( 'ditty-admin' ), 'Opt-out was ignored.' );
		$manager->dequeue_conflicting_assets( 'post.php' );
		$expect( ! wp_script_is( 'ditty-editor' ) && ! wp_style_is( 'ditty-admin' ) && wp_script_is( Editor::SCRIPT ), 'Only ticker assets should be removed on a builder screen.' );
		$expect( in_array( 'ditty-editor', $manager->removed['scripts'], true ) && in_array( 'ditty-admin', $manager->removed['styles'], true ), 'Removed handles unavailable.' );
		remove_filter( 'siteorigin_panels_admin_conflict_script_handles', $keep );
	}
	WP_CLI::success( "$checks compatibility checks passed with " . implode( ', ', $providers ) . '.' );
} finally {
	$GLOBALS['current_screen'] = $screen;
	$GLOBALS['post']           = $old;
	foreach ( array_reverse( $posts ) as $postId ) {
		wp_delete_post( $postId, true );
	}
}
