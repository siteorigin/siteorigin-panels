<?php
/** Independent storage reads, with the filtered WordPress result alongside them. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! getenv( 'SITEORIGIN_CI_AUTH_KEY' ) || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run inside the disposable CI fixture.' );
}

$action = array_shift( $args );
if ( $action === 'create' ) {
	$layout = array(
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
					'grid'  => 0,
					'cell'  => 0,
					'class' => 'WP_Widget_Text',
				),
				'text'        => 'Pending tide report',
			),
		),
	);
	$body   = '';
	$ids    = array();
	foreach ( array( '', 'North', 'South' ) as $label ) {
		if ( $label ) {
			$layout['widgets'][0]['text'] = $label;
			$body                        .= '<!-- wp:paragraph --><p>Marker ' . $label . '</p><!-- /wp:paragraph -->';
			$body                        .= get_comment_delimited_block_content(
				'siteorigin-panels/layout-block',
				array(
					'builder_id' => $label,
					'panelsData' => $layout,
				),
				''
			);
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'Tide report ' . $label,
					'post_content' => $body,
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		if ( ! $label && strpos( siteorigin_panels_render( $id, false, $layout ), 'Pending tide report' ) === false ) {
			throw new RuntimeException( 'The preview control did not render.' );
		}
		$ids[] = $id;
	}
	echo wp_json_encode( $ids );
	return;
}

if ( $action !== 'read' || count( $args ) !== 3 ) {
	throw new RuntimeException( 'Specify all three fixture pages.' );
}
global $wpdb;
$records = array();
foreach ( $args as $target ) {
	$id   = (int) $target;
	$post = get_post( $id );
	if ( ! $post || ! in_array( trim( $post->post_title ), array( 'Tide report', 'Tide report North', 'Tide report South' ), true ) ) {
		throw new RuntimeException( 'Unexpected fixture page.' );
	}
	$blocks = array();
	foreach ( parse_blocks( $post->post_content ) as $block ) {
		if ( $block['blockName'] === 'siteorigin-panels/layout-block' ) {
			$blocks[] = $block['attrs']['panelsData'];
		}
	}
	$meta      = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM $wpdb->postmeta WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A );
	$versions  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_parent = %d AND post_type = 'revision' ORDER BY ID", $id ) );
	$records[] = array(
		'digest' => hash( 'sha256', serialize( array( $post->to_array(), $meta, $versions ) ) ),
		'body'   => $post->post_content,
		'meta'   => get_post_meta( $id, 'panels_data', true ),
		'blocks' => $blocks,
		'view'   => wp_get_ability( 'siteorigin-panels/layout-get' )->execute( array( 'post_id' => $id ) ),
	);
}
echo wp_json_encode( $records );
