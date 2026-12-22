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
	$hidden               = clone $fake;
	$hidden->post_content = '<!-- wp:group {"metadata":{"blockVisibility":false}} --><div>' . $coast . '</div><!-- /wp:group -->' .
		'<!-- wp:group {"siteoriginPremium":{"disable_widget":true}} --><div>' . $coast . '</div><!-- /wp:group -->';
	BlockStyles::preload( $hidden );
	$expect( ! $calls && '' === $renderer->pending_css(), 'Hidden Groups must not reserve a duplicate render ID or add styles to the page.' );
	$raw                = $hidden->post_content . $raw;
	$fake->post_content = $raw;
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
	$expect( false === strpos( $css, '#pl-gb_A-5-so-3' . $selector ), 'The head counted an invisible occurrence of a shared builder ID.' );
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
	// A classic theme can print the head first. A block theme can render
	// content before wp_head. Both paths need to agree on the same CSS.
	$renderer->print_inline_css( true );
	$page  = clone $fake;
	$setup = static function ( $key, $layout ) use ( $page ) {
		$page->post_content = serialize_block( Blocks::block( $layout, array( 'builder_id' => $key ) ) );
		return $page;
	};
	$plain = function_exists( 'did_filter' ) && ! array_diff(
		get_option( 'active_plugins' ),
		array( 'siteorigin-panels/siteorigin-panels.php', 'so-widgets-bundle/so-widgets-bundle.php', 'sqlite-database-integration/load.php' )
	) && ( get_template() === 'ipsum' || strpos( get_template(), 'twenty' ) === 0 );
	foreach ( array( 'head', 'body' ) as $earlier ) {
		$key   = 'queue-' . $earlier;
		$view  = $setup( $key, $doc );
		$start = $plain ? did_filter( 'siteorigin_panels_generated_css' ) : 0;
		if ( $earlier === 'head' ) {
			BlockStyles::preload( $view );
			$first    = $renderer->pending_css();
			$rendered = apply_filters( 'the_content', $view->post_content );
		} else {
			$rendered = apply_filters( 'the_content', $view->post_content );
			$first    = $renderer->pending_css();
			BlockStyles::preload( $view );
		}
		$expect( strpos( $rendered, 'Cell contents' ) !== false && $first !== '' && $renderer->pending_css() === $first, 'The two passes disagreed on a simple Layout.' );
		if ( $plain ) {
			$expect( did_filter( 'siteorigin_panels_generated_css' ) === $start + 1, 'The same sheet was compiled twice with ' . $earlier . ' first.' );
		}
		$renderer->print_inline_css( true );
	}
	// A new rule can be registered by the theme or by a widget while
	// rendering content. Removing that rule must affect the next render.
	$view = $setup( 'late-rule', $doc );
	BlockStyles::preload( $view );
	$changed = static function ( $props ) {
		$props['padding-right'] = '79px';
		return $props;
	};
	add_filter( 'siteorigin_panels_general_style_css', $changed );
	try {
		apply_filters( 'the_content', $view->post_content );
		$expect( strpos( $renderer->pending_css(), 'padding-right:79px' ) !== false, 'A new theme rule was ignored.' );
		BlockStyles::preload( $view );
	} finally {
		remove_filter( 'siteorigin_panels_general_style_css', $changed );
	}
	apply_filters( 'the_content', $view->post_content );
	$expect( strpos( $renderer->print_inline_css( true ), 'padding-right:79px' ) === false, 'A removed filter affected later CSS.' );
	$n       = 0;
	$dynamic = static function ( $css ) use ( &$n ) {
		return $css . '.live{order:' . ++$n . '}';
	};
	add_filter( 'siteorigin_panels_generated_css', $dynamic );
	try {
		BlockStyles::preload( $view );
		apply_filters( 'the_content', $view->post_content );
		$expect( $n === 2 && strpos( $renderer->print_inline_css( true ), '.live{order:2}' ) !== false, 'Reused a theme callback that changes between passes.' );
	} finally {
		remove_filter( 'siteorigin_panels_generated_css', $dynamic );
	}
	$key = 'different-row';
	BlockStyles::preload( $setup( $key, $doc ) );
	$change                                    = $doc;
	$change['grids'][0]['style']['background'] = '#bb0911';
	$renderer->render( $key, true, $change );
	$latest = $renderer->print_inline_css( true );
	$expect( strpos( $latest, '#bb0911' ) !== false && strpos( $latest, '#ddeeff' ) === false, 'A block edit retained the old background.' );
	// In a classic layout the caller can hand render() a prepared tree.
	// Changes there must override the raw data used to prepare the head.
	$classicKey = 'classic-atlas';
	$renderer->queueStyles( $classicKey, $doc );
	$tree                                       = $renderer->get_panels_layout_data( $doc );
	$tree[0]['cells'][0]['style']['background'] = '#b4ca09';
	$tree[0]['cells'][0]['widgets'][0]['panels_info']['style'] = array( 'background' => '#49b8dc' );
	$renderer->render( $classicKey, true, $doc, $tree );
	$latest = $renderer->print_inline_css( true );
	$expect( strpos( $latest, '#b4ca09' ) !== false && strpos( $latest, '#49b8dc' ) !== false, 'The prepared widget or cell inherited earlier styles.' );
	$mobile     = static function ( $settings ) {
		return array(
			'mobile-width' => 567,
			'responsive'   => true,
		) + $settings;
	};
	$responsive = $doc;
	$responsive['grids'][0]['style']['mobile_padding'] = '7px';
	$renderer->queueStyles( 'mobile-move', $responsive );
	add_filter( 'siteorigin_panels_settings', $mobile, 999 );
	Settings::single()->clear_cache();
	try {
		$renderer->render( 'mobile-move', true, $responsive );
		$latest = $renderer->print_inline_css( true );
		$expect( strpos( $latest, '567px' ) !== false, 'An earlier breakpoint survived a settings change.' );
	} finally {
		remove_filter( 'siteorigin_panels_settings', $mobile, 999 );
		Settings::single()->clear_cache();
	}
	$generation = 'legacy';
	$switch     = static function () use ( &$generation ) {
		return $generation;
	};
	add_filter( 'siteorigin_css_mode', $switch, 999 );
	try {
		$renderer->queueStyles( 'different-mode', $doc );
		$expect( strpos( $renderer->pending_css(), '--so-tracks' ) === false, 'Expected Classic layout styles first.' );
		$generation = 'modern';
		$renderer->render( 'different-mode', true, $doc );
		$latest = $renderer->print_inline_css( true );
		$expect( strpos( $latest, '--so-tracks' ) !== false, 'The Classic and Modern renderers shared a stylesheet.' );
	} finally {
		remove_filter( 'siteorigin_css_mode', $switch, 999 );
	}
	if ( $plain ) {
		$native = array( SiteOrigin\Panels\Styles::single(), 'general_style_css' );
		$renderer->queueStyles( 'removed-style', $doc );
		$expect( remove_filter( 'siteorigin_panels_row_style_css', $native, 10 ), 'The default row filter must remain removable.' );
		try {
			$renderer->render( 'removed-style', true, $doc );
			$expect( strpos( $renderer->print_inline_css( true ), '#ddeeff' ) === false, 'Removing a built-in rule did not invalidate the first pass.' );
		} finally {
			add_filter( 'siteorigin_panels_row_style_css', $native, 10, 2 );
		}
		$baseCalls = did_filter( 'siteorigin_panels_generated_css' );
		$renderer->generate_css( 'one-off', $doc );
		$renderer->generate_css( 'one-off', $doc );
		$renderer->render( 'one-off', true, $doc );
		$expect( did_filter( 'siteorigin_panels_generated_css' ) === $baseCalls + 3 && $renderer->print_inline_css( true ) !== '', 'A standalone API read stood in for a queued sheet.' );
		foreach ( array(
			'height' => array( 'full_height' => true ),
			'css'    => array( 'row_css' => 'color: #006655;' ),
			'url'    => array( 'background_image_attachment_fallback' => home_url( '/bog.jpg' ) ),
			'large'  => array( 'theme_preset' => str_repeat( 'x', 4097 ) ),
			'nested' => array( 'theme_setting' => array( 'variant' => 'alternate' ) ),
		) as $key => $props ) {
			$d                      = $doc;
			$d['grids'][0]['style'] = $props;
			$baseCalls              = did_filter( 'siteorigin_panels_generated_css' );
			$renderer->queueStyles( 'variable-' . $key, $d );
			$renderer->render( 'variable-' . $key, true, $d );
			$expect( did_filter( 'siteorigin_panels_generated_css' ) === $baseCalls + 2, 'Skipped a dynamic style source for ' . $key );
			$renderer->print_inline_css( true );
		}
	}
	WP_CLI::success( "$checks block stylesheet checks passed." );
} finally {
	$GLOBALS['post'] = $previous;
	remove_filter( 'siteorigin_panels_output_widget', $counter );
	remove_filter( 'siteorigin_panels_settings', $options );
	Settings::single()->clear_cache();
}
