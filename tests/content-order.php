<?php
/** Run the real WordPress content pipeline with a deliberately out-of-date copy. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress site with an administrator.' );
}

global $post, $wp_query;
$previous_post  = $post;
$previous_query = $wp_query;
$checks         = 0;
$expect         = static function ( $value, $why ) use ( &$checks ) {
	if ( ! $value ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$recorded       = array();
$render         = static function ( $attrs ) use ( &$recorded ) {
	$recorded[] = $attrs['origin'];
	return 'Tide chart ' . $attrs['origin'];
};
$append         = static function ( $content ) {
	return $content . ( strpos( $content, 'panel-layout' ) === false ? ' Plain copy' : ' From layout' );
};
$after          = static function ( $content ) {
	return $content . ' About the author';
};
$callback       = array( SiteOrigin_Panels::single(), 'generate_post_content' );
$copy           = 'Old map [so_tide_chart origin="copy"]';
$widget         = 'Cape Point [so_tide_chart origin="widget"]';
$ids            = array();
$priority       = has_filter( 'the_content', $callback );

try {
	add_shortcode( 'so_tide_chart', $render );
	add_filter( 'the_content', $append );
	add_filter( 'the_content', $after, 11 );
	foreach ( array( 'WP_Widget_Custom_HTML', 'WP_Widget_Text' ) as $type ) {
		$id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_title'   => 'Filtering a builder page',
				'post_content' => $copy,
				'post_status'  => 'draft',
			)
		);
		$expect( $id > 0, 'Temporary story was not saved.' );
		$ids[] = $id;
		$spec  = array(
			'panels_info' => array(
				'class'     => $type,
				'grid'      => 0,
				'cell'      => 0,
				'id'        => 0,
				'widget_id' => 'order-' . $id,
			),
			'title'       => '',
		);
		if ( 'WP_Widget_Text' === $type ) {
			$spec['text']   = $widget;
			$spec['visual'] = true;
			$spec['filter'] = true;
		} else {
			$spec['content'] = $widget;
		}
		$layout = array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array( $spec ),
		);
		update_post_meta( $id, 'panels_data', wp_slash( $layout ) );
		$post     = get_post( $id );
		$wp_query = new WP_Query();
		// Feeds use the loop globals. Related-post plugins can restore the
		// current story after running a secondary query in a content filter.
		$wp_query->post       = $post;
		$wp_query->posts      = array( $post );
		$wp_query->post_count = 1;
		$wp_query->setup_postdata( $post );
		foreach ( array( 'single', 'archive', 'feed' ) as $view ) {
			$wp_query->is_singular = $view === 'single';
			$wp_query->is_feed     = $view === 'feed';
			$recorded              = array();
			$html                  = is_feed() ? get_the_content_feed( 'rss2' ) : apply_filters( 'the_content', $copy );
			$label                 = $type . ' ' . $view;
			$expect( $recorded === array( 'widget' ), $label . ' ran shortcodes for the wrong document.' );
			$expect( strpos( $html, 'Tide chart widget' ) !== false && strpos( $html, 'Old map' ) === false, $label . ' rendered a stale fallback.' );
			$expect( strpos( $html, 'From layout' ) !== false && strpos( $html, 'About the author' ) !== false, $label . ' lost a third-party content filter.' );
			$expect( get_the_ID() === $id, $label . ' changed the current post.' );
		}
		$recorded = array();
		add_filter( 'siteorigin_panels_filter_content_enabled', '__return_false' );
		$plain = apply_filters( 'the_content', $copy );
		remove_filter( 'siteorigin_panels_filter_content_enabled', '__return_false' );
		$expect( $recorded === array( 'copy' ) && strpos( $plain, 'Plain copy' ) !== false, 'An extension cannot opt out of the replacement.' );
		$expect( get_post_meta( $id, 'panels_data', true ) === $layout && get_post_field( 'post_content', $id, 'raw' ) === $copy, 'Reading a page modified its saved data.' );
		$expect(
			wp_update_post(
				array(
					'ID'            => $id,
					'post_password' => wp_generate_password(),
				)
			) === $id,
			'Unable to set a password.'
		);
		$post           = get_post( $id );
		$wp_query->post = $post;
		$wp_query->setup_postdata( $post );
		$recorded = array();
		$locked   = apply_filters( 'the_content', 'Enter password' );
		$expect( $recorded === array() && strpos( $locked, 'Cape Point' ) === false, 'A protected story exposed live widget text.' );
	}
	$expect( 10 === $priority, 'Themes expect to remove the named content filter at the default priority.' );
	$expect( remove_filter( 'the_content', $callback ), 'The historical callback was not removable.' );
} finally {
	$post     = $previous_post;
	$wp_query = $previous_query;
	remove_filter( 'siteorigin_panels_filter_content_enabled', '__return_false' );
	remove_filter( 'the_content', $append );
	remove_filter( 'the_content', $after, 11 );
	if ( $priority !== false && has_filter( 'the_content', $callback ) === false ) {
		add_filter( 'the_content', $callback, $priority );
	}
	remove_shortcode( 'so_tide_chart' );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' content ordering and feed checks passed.' );
