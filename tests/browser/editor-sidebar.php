<?php
/**
 * Temporary sidebar for editor-surfaces.browser.mjs on a disposable site.
 * This must-use fixture does nothing until the CLI test harness supplies a mode.
 */
if ( ! defined( 'ABSPATH' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || is_multisite() ) {
	return;
}

$so_panels_test_mode = get_option( 'so_panels_test_sidebar', '' );
if ( ! in_array( $so_panels_test_mode, array( 'classic', 'blocks' ), true ) ) {
	return;
}

add_filter( 'use_widgets_block_editor', 'blocks' === $so_panels_test_mode ? '__return_true' : '__return_false', PHP_INT_MAX );

add_filter(
	'siteorigin_panels_layout_builder_supports',
	static function ( $supports, $encoded ) {
		$doc      = json_decode( $encoded, true );
		$widget   = $doc['widgets'][0] ?? array();
		$locked   = ( $widget['title'] ?? '' ) === 'Locked route';
		$editable = ( $widget['marker'] ?? '' ) === 'Cliffs & sea';
		if ( ! $locked && ! $editable ) {
			return $supports;
		}
		$disabled = array( 'addRow', 'editRow', 'deleteRow', 'moveRow', 'addWidget', 'deleteWidget', 'moveWidget', 'history', 'prebuilt', 'liveEditor' );
		return array_merge( $supports, array_fill_keys( $disabled, false ), array( 'editWidget' => $editable ) );
	},
	10,
	2
);

add_action(
	'widgets_init',
	static function () {
		register_sidebar(
			array(
				'name'          => 'Page Builder test sidebar',
				'id'            => 'so-panels-test-sidebar',
				'before_widget' => '<section id="%1$s" class="widget %2$s">',
				'after_widget'  => '</section>',
			)
		);
		// Register an instance. The factory key is not always the class name.
		register_widget( new SiteOrigin_Panels_Test_Compass() );
	},
	50
);

add_action(
	'wp_footer',
	static function () {
		echo '<aside data-test-sidebar>';
		dynamic_sidebar( 'so-panels-test-sidebar' );
		echo '</aside>';
	},
	5
);

class SiteOrigin_Panels_Test_Compass extends WP_Widget {
	public function __construct() {
		parent::__construct( 'sop-test-compass', 'Route compass', array( 'description' => 'Trail guide &amp; route marker' ) );
	}

	public function form( $instance ) {
		printf(
			'<label>Route marker<input name="%s" value="%s"></label>',
			esc_attr( $this->get_field_name( 'marker' ) ),
			esc_attr( $instance['marker'] ?? '' )
		);
	}

	public function update( $next, $previous ) {
		return array( 'marker' => sanitize_text_field( $next['marker'] ?? '' ) );
	}

	public function widget( $args, $instance ) {
		echo $args['before_widget'], '<span data-test-compass>', esc_html( $instance['marker'] ?? '' ), '</span>', $args['after_widget'];
	}
}
