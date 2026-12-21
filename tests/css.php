<?php
use SiteOrigin\Panels\Css;
use SiteOrigin\Panels\Grid;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Styles;

require_once __DIR__ . '/../src/Layout.php';
require_once __DIR__ . '/../src/Css.php';
require_once __DIR__ . '/../src/Spacing.php';
require_once __DIR__ . '/../src/Styles.php';
require_once __DIR__ . '/../src/Grid.php';

function cssCheck( $actual, $expected ) {
	if ( $actual !== $expected ) {
		throw new RuntimeException( var_export( array( $actual, $expected ), true ) );
	}
}

cssCheck( Grid::tracks( array( 0.5, 0.5 ), '15px' ), 'repeat(2,minmax(0,1fr))' );
cssCheck( Grid::tracks( array( 65, 35 ), '20px' ), 'minmax(0,calc(65% - 20px * 0.35)) minmax(0,calc(35% - 20px * 0.65))' );
cssCheck( Styles::length( '5% 1rem 0 20' ), '5% 1rem 0 20px' );
cssCheck( Styles::length( '' ), '' );
foreach ( array( PHP_INT_MIN, -13, 0, 27, PHP_INT_MAX ) as $number ) {
	$unit = $number === 0 ? '0' : $number . 'px';
	cssCheck( Styles::length( $number, '2em' ), $unit );
	cssCheck( Styles::length( (string) $number, '2em' ), $unit );
	cssCheck( Layout::identifier( $number ), (string) $number );
	cssCheck( Css::id( $number ), (string) $number );
}
foreach ( array( null, false, true, '', '  ', array(), '1 2 3 4 5' ) as $missing ) {
	cssCheck( Styles::length( $missing, '2em' ), '2em' );
	cssCheck( Styles::length( $missing, '1px' ), '1px' );
}
foreach ( array( 'auto', '0', '1.0rem', '-20px', 'var(--space)', '.25ch', '008px' ) as $value ) {
	cssCheck( Styles::length( ' ' . $value ), $value );
	cssCheck( Styles::length( $value, '1px' ), $value );
}
cssCheck( Styles::length( '008' ), '008px' );
cssCheck( Styles::length( '8' ), '8px' );
cssCheck( Styles::length( '0.0' ), '0.0' );
for ( $i = 1; $i <= 160; $i++ ) {
	cssCheck( Styles::length( "$i  0\t-1px auto" ), $i . 'px 0 -1px auto' );
}
cssCheck( Styles::length( '5% 1rem 0 20' ), '5% 1rem 0 20px' );
cssCheck( Css::id( '008' ), '008' );
cssCheck( Layout::identifier( '008' ), '008' );
cssCheck(
	Css::declarations(
		array(
			'padding' => '',
			'width'   => false,
			'height'  => null,
			'left'    => 0,
			'margin'  => array( false, 0, '', null, '2em' ),
		)
	),
	'left:0;margin:0;margin:2em'
);
cssCheck( Styles::color( 'var(--wp--preset--color--base)' ), 'var(--wp--preset--color--base)' );
$fromTheme = array( 'color' => '#888' );
cssCheck( Styles::general_style_css( $fromTheme, array() ), $fromTheme );
cssCheck( Styles::general_style_tablet_css( $fromTheme, array() ), $fromTheme );
cssCheck( Styles::general_style_mobile_css( $fromTheme, array() ), $fromTheme );
$css = new Css( true );
$css->add_css( '.empty', array(), 390 );
cssCheck( $css->css, array() );
$css->add_row_css( 7, 0, '', array( 'margin' => 0 ) );
$css->add_row_css( 7, 1, '', array( 'margin' => 0 ) );
$css->add_cell_css( 7, 1, 0, '', array( 'color' => '#111' ), 480 );
$css->add_cell_css( 7, 1, 0, '', array( 'color' => '#fff' ), 1024 );
cssCheck( $css->get_css(), '#pg-7-0,#pg-7-1{margin:0}@media(max-width:1024px){#pgc-7-1-0{color:#fff}}@media(max-width:480px){#pgc-7-1-0{color:#111}}' );
cssCheck( $css->element_selector( 'w-1', 'café', 2, 0 ), '#panel-w-1-café-2-0' );
$theme = new Css();
$theme->add_row_css( 17, '0', '.panel-no-style', array( 'color' => 'navy' ) );
$theme->add_row_css( 17, 0, '', array( 'color' => 'navy' ) );
cssCheck( $theme->get_css(), '#0.panel-no-style , #pg-17-0 { color:navy } ' );
cssCheck( $theme->element_selector( 'gb-5', '海', 1, 1 ), '#panel-gb-5-海-1-1' );
$order = new Css( true );
$order->add_css( '.first', array( 'color' => 'teal' ) );
$order->add_css( '.second', array( 'color' => 'red' ) );
$order->add_css( '.third', array( 'color' => 'teal' ) );
$order->css[1920]['color:red'][0] = '.override';
$order->css[1920]['color:blue'][] = '.extra';
cssCheck( $order->get_css(), '.first{color:teal}.override{color:red}.third{color:teal}.extra{color:blue}' );
$bounds = new Css( true );
$bounds->add_css( '.min', array( 'display' => 'block' ), ':900' );
$bounds->add_css( '.both', array( 'display' => 'flex' ), '800:600' );
cssCheck( $bounds->get_css(), '@media(min-width:900px){.min{display:block}}@media(max-width:800px) and (min-width:600px){.both{display:flex}}' );
$wide = new Css( true );
$wide->add_css( '.item', array( 'color' => 'blue' ), Css::maximum( 1920 ) );
$wide->add_css( '.item', array( 'color' => 'green' ), 2160 );
$wide->add_css( '.item', array( 'color' => 'red' ) );
cssCheck( $wide->get_css(), '.item{color:red}@media(max-width:2160px){.item{color:green}}@media(max-width:1920px){.item{color:blue}}' );
echo "CSS tests passed\n";
