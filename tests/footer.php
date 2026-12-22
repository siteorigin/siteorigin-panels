<?php
/** Run the real WordPress footer hook with independent style and script queues. */
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires a local site and an administrator.' );
}

$checks                = 0;
$expect                = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$doc                   = array(
	'grids'      => array(
		array(
			'cells' => 1,
			'style' => array( 'row_stretch' => 'full' ),
		),
	),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(),
);
$hook                  = $GLOBALS['wp_filter']['wp_footer'] ?? null;
$actions               = $GLOBALS['wp_actions'];
$styles                = wp_styles();
$scripts               = wp_scripts();
$GLOBALS['wp_styles']  = clone $styles;
$GLOBALS['wp_scripts'] = clone $scripts;
$renderer              = new Renderer();
try {
	$GLOBALS['wp_filter']['wp_footer'] = new WP_Hook();
	$renderer->add_inline_css( 'A', '#A{color:red}' );
	$raw = $renderer->pending_css();
	$expect( strpos( $raw, '#A{color:red}' ) !== false && $raw === $renderer->pending_css(), 'Reading raw CSS consumed the queue.' );
	$markup = $renderer->print_inline_css( true );
	$expect( strpos( $markup, '<style ' ) === 0 && strpos( $markup, $raw ) !== false && ! $renderer->pending_css(), 'Returned styles must be HTML and drain just this queue.' );
	$expect( false === $renderer->add_inline_css( 'A', '<invalid>' ) && ! $renderer->pending_css(), 'Invalid style element content was queued.' );
	$renderer->add_inline_css( 'A', '#A{color:red}' );
	$expect( $raw === $renderer->pending_css(), 'A returned string was marked printed.' );
	add_action( 'wp_footer', array( $renderer, 'print_inline_css' ), 19 );
	add_action(
		'wp_footer',
		static function () {
			// Simulate a footer hook after the normal WordPress assets have gone out.
			$GLOBALS['wp_actions']['wp_print_footer_scripts'] = 1;
		},
		20
	);
	foreach ( array( 25, 40 ) as $when ) {
		add_action(
			'wp_footer',
			static function () use ( $renderer, $doc ) {
				echo $renderer->render( 'sidebar', true, $doc );
			},
			$when
		);
	}
	add_action(
		'wp_footer',
		static function () use ( $renderer ) {
			$renderer->add_inline_css( 'A', '#A{color:blue}' );
			$renderer->add_inline_css( 'A', '#A{color:red}' );
		},
		50
	);
	add_action(
		'wp_footer',
		static function () use ( $renderer, $doc ) {
			echo $renderer->render( 'visible', true, $doc );
		},
		PHP_INT_MAX - 1
	);
	$returned = '';
	add_action(
		'wp_footer',
		static function () use ( $renderer, $doc, &$returned ) {
			$returned = $renderer->render( 'discarded', true, $doc );
			$renderer->render( 'other', false, $doc );
		},
		PHP_INT_MAX
	);
	$footer = Html::capture(
		static function () {
			do_action( 'wp_footer' );
		}
	);
	$expect( substr_count( $footer, 'id="pl-sidebar"' ) === 2 && substr_count( $footer, '/* Layout sidebar */' ) === 1, 'Repeated layout printed duplicate styles.' );
	$expect( strpos( $footer, '#A{color:blue}' ) === false && substr_count( $footer, '#A{color:red}' ) === 2, 'An obsolete queued change won the cascade.' );
	$expect( 1 === substr_count( $footer, 'siteorigin-panels-front-css' ) && wp_style_is( 'siteorigin-panels-front', 'done' ), 'Late stylesheet did not print once.' );
	$expect( 1 === preg_match_all( '/\bid=["\x27]siteorigin-panels-front-js["\x27]/', $footer ) && wp_script_is( 'siteorigin-panels-front', 'done' ), 'Late frontend script did not print once.' );
	$expect( 1 === substr_count( $footer, 'window.parallaxStyles=' ) && strpos( $footer, 'window.parallaxStyles=' ) < strpos( $footer, '/assets/front.js' ), 'Late settings print once, before the external script.' );
	$expect( strpos( $returned, '/* Layout discarded */' ) !== false && strpos( $returned, 'visible' ) === false, 'Discarded layout consumed another layout’s rules.' );
	$expect( strpos( $footer, '/* Layout visible */' ) !== false && strpos( $footer, 'discarded' ) === false, 'Max-priority callback lost an earlier layout.' );
	preg_match_all( '/<style [^>]*id="(siteorigin-panels-layouts-footer[^"]*)"/', $footer . $returned, $ids );
	$expect( count( $ids[1] ) === 5 && count( array_unique( $ids[1] ) ) === 5, 'Style IDs must stay unique.' );
	$expect( ! $renderer->pending_css(), 'Unused CSS remained after the footer.' );
	$expect( strpos( $renderer->render( 'after', true, $doc ), '/* Layout after */' ) !== false, 'Layout after the hook did not return CSS.' );

	// A template can preload style rules in the head but wait until a late
	// widget area to render the markup that first enqueues the stretch script.
	foreach ( array( 20, 100, PHP_INT_MAX ) as $priority ) {
		$GLOBALS['wp_filter']['wp_footer'] = new WP_Hook();
		$GLOBALS['wp_actions']             = $actions;
		$GLOBALS['wp_styles']              = clone $styles;
		$GLOBALS['wp_scripts']             = clone $scripts;
		$late                              = new Renderer();
		Styles::register_scripts();
		$late->queueStyles( 'seaside', $doc );
		$head = Html::capture(
			static function () use ( $late, $priority ) {
				// One theme preloads just the rules. Another also loads the sheet.
				if ( 100 !== $priority ) {
					$late->enqueueAssets();
					wp_print_styles( 'siteorigin-panels-front' );
				}
				$late->print_inline_css();
			}
		);
		$expect( 1 === substr_count( $head, '/* Layout seaside */' ) && ! wp_script_is( 'siteorigin-panels-front', 'enqueued' ), 'The header should only prepare layout styles.' );
		add_action( 'wp_footer', array( $late, 'print_inline_css' ), 19 );
		add_action(
			'wp_footer',
			static function () {
				$GLOBALS['wp_actions']['wp_print_footer_scripts'] = 1;
			},
			20
		);
		add_action(
			'wp_footer',
			static function () use ( $late, $doc, $priority ) {
				if ( PHP_INT_MAX === $priority ) {
					// A discarded string cannot consume the script for the next render.
					$late->render( 'seaside', true, $doc );
				}
				echo $late->render( 'seaside', true, $doc );
			},
			$priority
		);
		$footer = Html::capture(
			static function () {
				do_action( 'wp_footer' );
			}
		);
		$expect( 1 === substr_count( $footer, 'id="pl-seaside"' ) && false === strpos( $footer, 'siteorigin-panels-layouts-footer' ), "Unchanged head styles printed again at $priority." );
		$expect( 1 === substr_count( $footer, '/assets/front.js' ), "A preloaded layout lost its stretch script at $priority." );
		$expect( 1 === substr_count( $head . $footer, 'siteorigin-panels-front-css' ), "A preloaded layout lost or repeated its stylesheet at $priority." );
	}
	WP_CLI::success( "$checks late stylesheet checks passed." );
} finally {
	$GLOBALS['wp_filter']['wp_footer'] = $hook;
	$GLOBALS['wp_actions']             = $actions;
	$GLOBALS['wp_styles']              = $styles;
	$GLOBALS['wp_scripts']             = $scripts;
}
