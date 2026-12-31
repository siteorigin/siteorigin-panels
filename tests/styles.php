<?php
/** Style and template round trips on a local site with real filters and widget APIs. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\StyleFields;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires a local site and an administrator.' );
}
$count      = 0;
$expect     = static function ( $ok, $message ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$count;
};
$fields     = StyleFields::single();
$route      = 'https://cdn.example.test/images/forest%20walk.jpg?width=80&height=40';
$marked     = $route . '#640x480';
$offline    = static function () {
	throw new RuntimeException( 'Background dimensions must not make a remote request.' );
};
$attachment = static function () {
	throw new RuntimeException( 'An external style URL is not a media library ID.' );
};
add_filter( 'pre_http_request', $offline );
add_filter( 'wp_get_attachment_image_src', $attachment );
try {
	foreach ( array( $route, '/uploads/beach.jpg', '//cdn.example.test/tide.jpg' ) as $url ) {
		$reference = $url . '#640x480';
		$expect( Styles::get_attachment_image_src( $reference, 'thumbnail' ) === array( $reference, $url, '640', '480' ), 'Return the historical image URL and size fields.' );
		$image = array(
			'background_image_attachment'          => $reference,
			'background_image_attachment_fallback' => '/cached.png',
			'background_display'                   => 'cover',
		);
		$css   = Styles::generate_background_style( $image );
		$expect( strpos( $css['background-image'] ?? '', $reference ) !== false, 'The marked URL wins over an older fallback.' );
		$image['background_image_opacity'] = 50;
		$css                               = Styles::generate_background_style( $image );
		$expect( strpos( $css['--so-image'] ?? '', $reference ) !== false, 'The overlay uses the same source as ordinary CSS.' );
	}
	foreach ( array( false, null, array(), $route, '54#640x480', 'ftp://example.test/image#4x4', 'data:image/gif;base64,AB#4x4', 'javascript:alert(1)#3x3', '/a.jpg)#3x3', '///a#1x1', '//person:pw@example.test/a.jpg#2x1', '/img#0x0', '/img#640x', '/img#4x5a', '/img#4x' . PHP_INT_MAX . '0' ) as $ref ) {
		$expect( Styles::get_attachment_image_src( $ref ) === false, 'Reject an invalid external source.' );
	}
	$expect( Styles::backgroundUrl( 'false' ) === '' && Styles::backgroundUrl( '0' ) === '', 'An unset URL is not a hostname.' );
} finally {
	remove_filter( 'wp_get_attachment_image_src', $attachment );
	remove_filter( 'pre_http_request', $offline );
}
$legacy   = array(
	'row_stretch'                          => 'full-stretched',
	'padding'                              => '12px 14px 8px 4px',
	'mobile_padding'                       => '5.5rem 12%',
	'tablet_padding'                       => '21px 7px 4px',
	'box_shadow'                           => true,
	'box_shadow_color'                     => '#ABC',
	'box_shadow_opacity'                   => 0,
	'box_shadow_hover_color'               => '#0D78FA',
	'box_shadow_hover_opacity'             => 40,
	'background_display'                   => 'parallax-original',
	'background_image_attachment'          => $marked,
	'background_image_attachment_fallback' => 'false',
	'vendor'                               => array( 'unavailable' => true ),
	'row_css'                              => 'border: 1px solid red;',
);
$doc      = array(
	'grids'      => array(
		array(
			'style' => $legacy,
			'cells' => 1,
			'label' => '<em>Trail</em>',
		),
	),
	'grid_cells' => array(
		array(
			'grid'  => 0,
			'style' => null,
		),
	),
	'widgets'    => array(
		array(
			'panels_info' => array(
				'class' => 'Unavailable_Example',
				'grid'  => 0,
				'cell'  => 0,
				'style' => '',
				'label' => '<i>Notes</i>',
			),
			'style'       => 'Widget-owned field',
			'info'        => array( 'style' => 'An unrelated field' ),
		),
	),
);
$reviewed = array();
$fields->observe_next_sanitize_all(
	static function ( $data ) use ( &$reviewed, $fields ) {
		$reviewed[] = $data['grids'][0]['style']['row_stretch'];
		$fields->sanitize_all( array() );
	}
);
$saved  = $fields->sanitize_all( $doc );
$styles = $saved['grids'][0]['style'];
$expect( $reviewed === array( 'full-width-stretch' ), 'One observer sees migrated styles before field sanitization' );
$expect( $styles['padding'] === '12px 0px 8px 0px', 'Unpadded stretch removes side spacing' );
$expect( $styles['tablet_padding'] === '21px 0px 4px 0px', 'Tablet stretch keeps vertical spacing' );
$expect( $styles['mobile_padding'] === '5.5rem 0rem 5.5rem 0rem', 'Two-value stretch spacing preserves decimal units' );
$expect( $styles['box_shadow_color'] === 'rgba(170,187,204,0)' && ! isset( $styles['box_shadow_opacity'] ), 'Zero opacity is a real value' );
$expect( $styles['box_shadow_hover_color'] === 'rgba(13,120,250,0.4)', 'Hover shadow opacity persists' );
$expect( $styles['background_display'] === 'parallax', 'Historical background mode still works' );
$expect( $styles['background_image_attachment'] === $marked, 'Keep percent escapes in a validated background URL.' );
$expect( empty( $styles['background_image_attachment_fallback'] ), 'Do not transform a placeholder into an external URL on save.' );
$expect( $styles['vendor'] === $legacy['vendor'] && $styles['row_css'] === $legacy['row_css'], 'An inactive extension does not erase its style' );
$expect( ! array_key_exists( 'style', $saved['grid_cells'][0] ) && ! array_key_exists( 'style', $saved['widgets'][0]['panels_info'] ), 'Invalid styles are removed at structural paths' );
$expect( $saved['widgets'][0]['style'] === 'Widget-owned field' && $saved['widgets'][0]['info'] === $doc['widgets'][0]['info'], 'Widget-owned fields survive cleanup' );
$expect( $fields->sanitize_all( $saved ) === $saved && count( $reviewed ) === 1, 'Style conversion is stable after another edit' );
$expect( $saved['grids'][0]['label'] === 'Trail' && $saved['widgets'][0]['panels_info']['label'] === 'Notes', 'Editor labels are plain text' );
$padded                = $legacy;
$padded['row_stretch'] = 'full-stretched-padded';
$expect( $fields->style_migration( $padded, 0, 'row', array() )['padding'] === $padded['padding'], 'Padded stretch keeps both sides' );
$short    = array(
	'row_stretch'    => 'full-stretched',
	'padding'        => '18px',
	'tablet_padding' => '2em 15px',
	'mobile_padding' => '4% 5% 7%',
);
$expected = array(
	'row_stretch'    => 'full-width-stretch',
	'padding'        => '18px 0px 0px 0px',
	'tablet_padding' => '2em 0em 0em 0em',
	'mobile_padding' => '4% 0% 7% 0%',
);
$expect( $fields->style_migration( $short, 0, 'row', array() ) === $expected, 'Unpadded rows used no bottom space until a third value was set.' );
$expect( $fields->style_migration( $expected, 0, 'row', array() ) === $expected, 'Saving a second time changed migrated stretch padding.' );
$expect( Styles::general_style_css( array(), $styles )['padding'] === $styles['padding'], 'Migrated measurements reach the style compiler' );
$expect( $fields->remove_invalid_styles( 'unrelated' ) === 'unrelated', 'Unrelated values are left alone' );

$register  = static function ( $existing ) {
	$existing['levels'] = array(
		'type'    => 'multi-select',
		'options' => array(
			'a' => 'A',
			'b' => 'B',
		),
	);
	$existing['count']  = array(
		'type' => 'number',
		'min'  => 0,
		'max'  => 5,
	);
	$existing['token']  = array( 'type' => 'so-test-token' );
	return $existing;
};
$normalize = static function ( $value, $key, $definition, $all, $sub ) {
	return $key === 'token' && $definition['type'] === 'so-test-token' && isset( $all['count'] ) && ! $sub ? strtoupper( $value ) : '';
};
$derive    = static function ( $values, $value, $key, $definition, $all ) {
	$values['derived'] = $key . '-' . $value . '-' . $all['count'];
	return $values;
};
add_filter( 'siteorigin_panels_cell_style_fields', $register, 15 );
add_filter( 'siteorigin_panels_style_field_sanitize_so-test-token', $normalize, 10, 5 );
add_filter( 'siteorigin_panels_style_field_sanitize_all_so-test-token', $derive, 10, 5 );
$options = $fields->sanitize_style_fields(
	'cell',
	array(
		'levels' => array( 'a', 'c' ),
		'count'  => 7,
		'token'  => 'lead',
	)
);
$expect( $options['levels'] === array( 'a' => 'a' ), 'Only configured selections are stored' );
$expect( $options['count'] === 5.0, 'Numeric field limits apply' );
$expect( $options['derived'] === 'token-LEAD-7', 'Add-ons can normalize fields and set companion options' );
remove_filter( 'siteorigin_panels_cell_style_fields', $register, 15 );
remove_filter( 'siteorigin_panels_style_field_sanitize_so-test-token', $normalize, 10 );
remove_filter( 'siteorigin_panels_style_field_sanitize_all_so-test-token', $derive, 10 );
add_image_size( 'editor_hero', 1680, 840, true );
$labels = StyleFields::sizeLabels();
$expect( ! empty( $labels['thumb'] ) && ! empty( $labels['full'] ) && $labels['editor_hero'] === 'Editor Hero (1680x840)', 'Readable native and additional image sizes' );
ob_start();
$fields->render_style_field( array( 'type' => 'image_size' ), 'editor_hero', 'background_image_size', array() );
$form = ob_get_clean();
$expect( strpos( $form, 'value="editor_hero" selected=' ) !== false, 'Old style form selects the stored image size' );
remove_image_size( 'editor_hero' );

$inject   = static function ( $layout ) {
	$layout['grids'][0]['style']                  = null;
	$layout['grid_cells'][0]['style']             = false;
	$layout['widgets'][0]['panels_info']['style'] = 3;
	return $layout;
};
$id       = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Styles regression',
	)
);
$template = static function ( $data, $post_id ) use ( $id, $doc ) {
	return (int) $post_id === $id && ! $data ? $doc : $data;
};
try {
	add_filter( 'siteorigin_panels_data', $template, 55, 2 );
	$expect( Editor::document( $id ) === $doc && ! metadata_exists( 'post', $id, 'panels_data' ), 'A template provider can supply an unsaved page in the editor' );
	remove_filter( 'siteorigin_panels_data', $template, 55 );
	add_filter( 'siteorigin_panels_data_pre_save', $inject, 80 );
	Admin::single()->save( $id, $doc );
	$stored = get_post_meta( $id, 'panels_data', true );
	$expect( ! array_key_exists( 'style', $stored['grids'][0] ) && ! array_key_exists( 'style', $stored['grid_cells'][0] ) && ! array_key_exists( 'style', $stored['widgets'][0]['panels_info'] ), 'A late add-on cannot save invalid style containers' );
	remove_filter( 'siteorigin_panels_data_pre_save', $inject, 80 );
	$block = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
	$clean = parse_blocks( Blocks::sanitizeContent( $block ) )[0]['attrs']['panelsData'];
	$expect( $clean === $saved, 'The Layout block follows the same style migration' );
	$wrapper = new SiteOrigin_Panels_Widgets_Layout();
	$inner   = $wrapper->update( array( 'panels_data' => wp_json_encode( $doc ) ), array() );
	$expect( $inner['panels_data'] === $saved, 'Nested widget uses the same style migration' );
	$problems = static function ( $data ) {
		unset( $data['grids'] );
		return $data;
	};
	add_filter( 'siteorigin_panels_data_migration', $problems, 90 );
	try {
		Admin::single()->save( $id, $doc );
		$expect( false, 'Invalid migrations should be refused' );
	} catch ( InvalidArgumentException $exception ) {
		$expect( get_post_meta( $id, 'panels_data', true ) === $stored, 'An incomplete migration leaves saved metadata intact' );
	}
	remove_filter( 'siteorigin_panels_data_migration', $problems, 90 );
} finally {
	remove_filter( 'siteorigin_panels_data', $template, 55 );
	remove_filter( 'siteorigin_panels_data_pre_save', $inject, 80 );
	wp_delete_post( $id, true );
}
WP_CLI::success( "$count style and template checks passed." );
