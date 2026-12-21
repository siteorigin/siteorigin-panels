<?php
/** Exercise the native registry, including on older versions of WordPress. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Patterns;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	throw new RuntimeException( 'This test runs on a local WordPress site.' );
}

$count    = 0;
$expect   = static function ( $condition, $note ) use ( &$count ) {
	if ( ! $condition ) {
		throw new RuntimeException( $note );
	}
	++$count;
};
$registry = WP_Block_Patterns_Registry::get_instance();
$expect( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( Patterns::GROUP ), 'SiteOrigin has a pattern category' );
$expect( Patterns::content( 'missing' ) === '', 'Only installed starter patterns can be loaded' );
foreach ( array( 'feature', 'services', 'event', 'profile' ) as $slug ) {
	$name    = Patterns::GROUP . '/' . $slug;
	$pattern = $registry->get_registered( $name );
	$expect( ! empty( $pattern['content'] ) && in_array( Patterns::GROUP, $pattern['categories'], true ), 'Native starter appears in the SiteOrigin group' );
	$blocks = parse_blocks( $pattern['content'] );
	$expect( count( $blocks ) === 1 && $blocks[0]['blockName'] === Editor::BLOCK, 'Insert one editable layout per pattern' );
	$source = $blocks[0]['attrs']['panelsData'];
	$expect( Layout::validate( $source ) === $source && ! empty( $source['widgets'] ), 'Every starter has complete rows and widgets' );
	$expect( array_unique( array_column( array_column( $source['widgets'], 'panels_info' ), 'class' ) ) === array( 'WP_Widget_Text' ), 'Patterns work without extra plugins' );
	$html = do_blocks( $pattern['content'] );
	$expect( strpos( $html, 'panel-layout' ) !== false && strpos( $html, '<h2>' ) !== false, 'The original layout can render without conversion' );
	$expect( strpos( $blocks[0]['innerHTML'], '<h2>' ) !== false && strpos( $blocks[0]['innerHTML'], 'so-content' ) !== false, 'Visible text is saved in every pattern' );
	$copy = parse_blocks( Blocks::sanitizeContent( $pattern['content'] ) )[0];
	$expect( count( $source['widgets'] ) === count( $copy['attrs']['panelsData']['widgets'] ), 'Saving the pattern keeps its widget list' );
	$expect( $registry->get_registered( $name )['content'] === $pattern['content'], 'Editing does not change the preset' );
}
WP_CLI::success( "$count native pattern checks passed." );
