<?php
use SiteOrigin\Panels\Css;
use SiteOrigin\Panels\Grid;
use SiteOrigin\Panels\Styles;

require_once __DIR__ . '/../src/Layout.php';
require_once __DIR__ . '/../src/Css.php';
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
cssCheck( Styles::color( 'var(--wp--preset--color--base)' ), 'var(--wp--preset--color--base)' );
$css = new Css();
$css->add_row_css( 7, 0, '', array( 'margin' => 0 ) );
$css->add_row_css( 7, 1, '', array( 'margin' => 0 ) );
$css->add_cell_css( 7, 1, 0, '', array( 'color' => '#111' ), 480 );
$css->add_cell_css( 7, 1, 0, '', array( 'color' => '#fff' ), 1024 );
cssCheck( $css->get_css(), '#pg-7-0,#pg-7-1{margin:0}@media(max-width:1024px){#pgc-7-1-0{color:#fff}}@media(max-width:480px){#pgc-7-1-0{color:#111}}' );
cssCheck( $css->element_selector( 'w-1', 'café', 2, 0 ), '#panel-w-1-café-2-0' );
echo "CSS tests passed\n";
