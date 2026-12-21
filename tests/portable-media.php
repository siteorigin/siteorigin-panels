<?php
/** Readable content is also used in themes with no media-width defaults. */
use SiteOrigin\Panels\MirrorImport;
use SiteOrigin\Panels\Portable;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a local WordPress site.' );
}
$checks = 0;
$expect = static function ( $pass, $description ) use ( &$checks ) {
	if ( ! $pass ) {
		throw new RuntimeException( $description );
	}
	++$checks;
};
$input  = '<figure><img width="1024" height="683" alt="Cape &amp; bay" src="/photo.jpg" /></figure>';
$media  = Portable::safe( $input );
$expect( false !== strpos( $media, 'max-width:100%;height:auto' ), 'The attachment must fit a narrow column.' );
$expect( false !== strpos( $media, 'alt="Cape &amp; bay"' ) && false !== strpos( $media, 'width="1024"' ) && false !== strpos( $media, 'height="683"' ), 'Retain intrinsic size and description.' );
$expect( Portable::safe( $media ) === $media, 'A second pass changed the portable image.' );
$tag = Portable::safe( "<img style='border-color:#336699;max-width:75%' src='/img' />" );
$expect( 1 === substr_count( $tag, 'style=' ) && 1 === substr_count( $tag, 'max-width:' ) && false !== strpos( $tag, 'max-width:75%' ) && false !== strpos( $tag, 'border-color:' ), 'Keep author styling in one attribute.' );
$text = Portable::safe( '<p>Use &lt;img src="/file.jpg"&gt; here.</p>' );
$expect( false === strpos( $text, 'max-width' ), 'Encoded markup is plain text.' );
$sound = Portable::safe( '<audio controls src="/wildlife.mp3"></audio>' );
$expect( false !== strpos( $sound, 'max-width:100%' ) && false === strpos( $sound, 'height:' ), 'Fit audio while leaving player height alone.' );
$film = Portable::safe( '<video height="400" width="800" controls><source src="/scenery.mp4"></video>' );
$expect( false !== strpos( $film, 'max-width:100%;height:auto' ) && false !== strpos( $film, '/scenery.mp4' ), 'Scale portable video.' );
$local = Portable::safe( '<video><source src="/first.mp4"><source src="/second.webm"></video>' );
$expect( false !== strpos( $local, '/first.mp4' ) && Portable::safe( $local ) === $local, 'Preserve a video with no attributes or direct URL.' );
$sound = Portable::safe( '<audio src="/original.mp3"><source src="/second.ogg"></audio>' );
$expect( false !== strpos( $sound, '/original.mp3' ), 'A nested source replaced the supplied player URL.' );
$closed = Portable::safe( '<video></video><audio><source src="/sound.mp3"></audio>' );
$expect( false === strpos( strstr( $closed, '</video>', true ), '/sound.mp3' ), 'An earlier player acquired a sibling URL.' );

$sample = array(
	'grids'      => array( array( 'cells' => 2 ) ),
	'grid_cells' => array(),
	'widgets'    => array(),
);
foreach ( array( 0.2, 0.8 ) as $index => $weight ) {
	$sample['grid_cells'][] = array(
		'grid'   => 0,
		'weight' => $weight,
	);
	$sample['widgets'][]    = array(
		'panels_info' => array(
			'class'     => 'WP_Widget_Custom_HTML',
			'grid'      => 0,
			'cell'      => $index,
			'widget_id' => 'trail-' . $index,
		),
		'content'     => $input,
	);
}
$html = Portable::layout( $sample );
$expect( 2 === substr_count( $html, 'max-width:100%' ), 'An image was lost or styled twice.' );
$expect( false !== strpos( $html, 'data-weight="0.2"' ) && false !== strpos( $html, 'flex:80 1 15rem' ), 'Keep the original weight separate from CSS growth.' );
if ( class_exists( 'DOMDocument' ) ) {
	$recovered = MirrorImport::read( $html )['panelsData'];
	$expect( array( 0.2, 0.8 ) === array_column( $recovered['grid_cells'], 'weight' ), 'Recover real ratios after scaling flex values.' );
	$previous = str_replace( array( ' data-weight="0.2"', ' data-weight="0.8"', 'flex:20 ', 'flex:80 ' ), array( '', '', 'flex:0.2 ', 'flex:0.8 ' ), $html );
	$expect( array( 0.2, 0.8 ) === array_column( MirrorImport::read( $previous )['panelsData']['grid_cells'], 'weight' ), 'Continue reading unannotated portable columns.' );
}
WP_CLI::success( "$checks portable media and column checks passed." );
