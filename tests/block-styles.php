<?php
/** The head pass should compute layout styles without executing a widget or touching stored IDs. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\BlockStyles;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires a local site and an administrator.' );
}
$checks                                 = 0;
$expect                                 = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$previous                               = $GLOBALS['post'] ?? null;
$mode                                   = 'header';
$options                                = static function ( $settings ) use ( &$mode ) {
	$settings['output-css-header'] = $mode;
	return $settings;
};
$calls                                  = 0;
$counter                                = static function ( $output ) use ( &$calls ) {
	++$calls;
	return $output;
};
$renderer                               = Plugin::renderer();
$doc                                    = array(
	'grids'      => array(
		array(
			'cells' => 1,
			'style' => array( 'background' => '#ffeedd' ),
		),
	),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'text'        => 'Cell contents',
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
		),
	),
);
$coast                                  = serialize_block( Blocks::block( $doc, array( 'builder_id' => 'gb_A-5' ) ) );
$doc['grids'][0]['style']['background'] = '#ddeeff';
$hill                                   = serialize_block( Blocks::block( $doc, array( 'builder_id' => 'gb_A-5' ) ) );
$auto                                   = serialize_block( Blocks::block( $doc ) );
$raw                                    = '<!-- wp:group --><div class="wp-block-group">' . $coast . $hill . $auto . $auto . '</div><!-- /wp:group -->';
$ids                                    = static function ( $markup ) {
	preg_match_all( '/id="pl-([^"]+)"/', $markup, $matches );
	return $matches[1];
};
$fake                                   = new WP_Post(
	(object) array(
		'ID'           => 27182,
		'filter'       => 'raw',
		'post_title'   => 'Block rendering test',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => $raw,
	)
);
add_filter( 'siteorigin_panels_output_widget', $counter );
add_filter( 'siteorigin_panels_settings', $options );
Settings::single()->clear_cache();
try {
	$GLOBALS['post']       = $fake;
	$locked                = clone $fake;
	$locked->post_password = 'locked';
	BlockStyles::preload( $locked );
	$expect( $renderer->pending_css() === '', 'Password-protected layout CSS reached the head.' );
	$mode = 'footer';
	Settings::single()->clear_cache();
	BlockStyles::preload( $fake );
	$expect( $renderer->pending_css() === '', 'The footer preference was ignored.' );
	$mode = 'header';
	Settings::single()->clear_cache();
	Blocks::single()->maybe_generate_layout_block_css();
	$expect( $calls === 0 && $renderer->pending_css(), 'Header styles ran a widget or did not reach the queue.' );
	$css      = Html::capture(
		static function () use ( $renderer ) {
			$renderer->print_inline_css();
		}
	);
	$selector = siteorigin_panels_css_mode() === 'legacy' ? ' .so-panel' : '{';
	$expect( strpos( $css, '#pl-gb_A-5' . $selector ) !== false && strpos( $css, '#pl-gb_A-5-so-2' . $selector ) !== false, 'An explicit ID was lost or a duplicate overwrote the first block.' );
	$expect( strpos( $css, '#ffeedd' ) !== false && strpos( $css, '#ddeeff' ) !== false, 'Different row styles were combined.' );
	$body = apply_filters( 'the_content', $raw );
	$keys = $ids( $body );
	$expect( count( array_unique( $keys ) ) === 4 && $keys[0] === 'gb_A-5', 'Repeated or synthetic IDs collided.' );
	$expect( $calls === 4, 'Each widget must render exactly once per content pass.' );
	foreach ( $keys as $key ) {
		$expect( strpos( $css, '#pl-' . $key . $selector ) !== false, 'Generated selector missed its block.' );
	}
	$expect( $renderer->pending_css() === '', 'The footer duplicated unchanged header CSS.' );
	$expect( $ids( apply_filters( 'the_content', $raw ) ) === $keys, 'An earlier inspection by a content filter changed the active IDs.' );
	$expect( $fake->post_content === $raw, 'A render modified the source document.' );
	$expect( $renderer->canonicalize_layout_id( 42 ) === 42 && $renderer->canonicalize_layout_id( '42' ) === '42', 'Integer IDs and numeric strings must keep their type.' );
	$expect( $renderer->canonicalize_layout_id( 'gb_cold' ) === 'gb_cold', 'A historical prefix was reserved accidentally.' );
	$expect( strpos( $body, 'Cell contents' ) !== false, 'The nested block did not render.' );
	$widget          = array(
		'panels_info' => array(
			'class' => 'SiteOrigin_Panels_Widgets_Layout',
			'grid'  => 0,
			'cell'  => 0,
		),
		'builder_id'  => 'coast',
		'panels_data' => $doc,
	);
	$pair            = $doc;
	$pair['widgets'] = array( $widget, $widget );
	$pair['widgets'][1]['panels_data']['grids'][0]['style']['background'] = '#123456';
	$expected = array( 'outer', 'wcoast', 'wcoast-so-2' );
	foreach ( array( 1, 2 ) as $pass ) {
		$classic = siteorigin_panels_render( 'outer', true, $pair );
		$expect( $ids( $classic ) === $expected, 'Direct renders did not isolate repeated inner layout IDs.' );
	}
	$pair['widgets'] = array( $widget );
	$repeated        = serialize_block( Blocks::block( $pair, array( 'builder_id' => 'outing' ) ) );
	$expected        = array( 'outing', 'wcoast', 'outing-so-2', 'wcoast-so-2' );
	foreach ( array( 1, 2 ) as $pass ) {
		$markup = apply_filters( 'the_content', $repeated . $repeated );
		$expect( $ids( $markup ) === $expected, 'Duplicated blocks generated conflicting nested IDs.' );
		$expect( strpos( $markup, 'id="panel-wcoast-so-2-0-0-0"' ) !== false, 'Nested widget ID did not match its layout.' );
	}
	$expect( strpos( $renderer->pending_css(), '#pl-wcoast-so-2' ) !== false, 'No styles were scoped to the duplicate.' );
	WP_CLI::success( "$checks block stylesheet checks passed." );
} finally {
	$GLOBALS['post'] = $previous;
	remove_filter( 'siteorigin_panels_output_widget', $counter );
	remove_filter( 'siteorigin_panels_settings', $options );
	Settings::single()->clear_cache();
}
