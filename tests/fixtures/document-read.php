<?php
/** Read only the disposable draft associated with the current browser test. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local test administrator.' );
}

$draft = get_post( (int) ( $args[0] ?? 0 ) );
if ( ! $draft || 'draft' !== $draft->post_status || 'page' !== $draft->post_type
	|| $draft->post_title !== ( $args[1] ?? '' ) || strpos( $draft->post_title, 'Coastal walks ' ) !== 0
	|| (int) $draft->post_author !== get_current_user_id() ) {
	throw new RuntimeException( 'The browser test draft was changed or is missing.' );
}

$content = parse_blocks( $draft->post_content );
$layouts = array();
foreach ( $content as $block ) {
	if ( 'siteorigin-panels/layout-block' === $block['blockName'] ) {
		$layouts[] = $block;
	}
}
WP_CLI::line(
	wp_json_encode(
		array(
			'settings' => get_post_meta( $draft->ID, 'siteorigin_premium_meta', true ),
			'layout'   => get_post_meta( $draft->ID, 'panels_data', true ),
			'blocks'   => $layouts,
			'html'     => $content[0]['innerHTML'] ?? '',
		)
	)
);
