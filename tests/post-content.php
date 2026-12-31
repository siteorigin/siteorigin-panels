<?php
/** Post Content widgets can run outside the page loop, including in a sidebar. */
use SiteOrigin\Panels\Sources;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site and administrator.' );
}

$count   = 0;
$check   = static function ( $pass, $message ) use ( &$count ) {
	if ( ! $pass ) {
		throw new RuntimeException( $message );
	}
	++$count;
};
$initial = $GLOBALS['post'] ?? null;
$prior   = $GLOBALS['siteorigin_panels_current_post'] ?? null;
$widget  = new SiteOrigin_Panels_Widgets_PostContent();
$widget->_set( 9 );
$arrivals = static function ( $types ) {
	return array(
		'Trips:bySeason' => 'North & South',
		'0'              => 'Midnight',
	) + $types;
};
$options  = array(
	'type'  => 'Trips:bySeason',
	'area'  => 'North',
	'times' => array( 'first' => '0' ),
);
$form     = static function ( $input ) use ( $widget ) {
	ob_start();
	try {
		$widget->form( $input );
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
};
$decorate = static function ( $body ) {
	return 'Theme addition ' . $body;
};
$id       = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Harbour walk',
		'post_content' => 'First itinerary',
	),
	true
);
$check( ! is_wp_error( $id ) && $id > 0, 'Create a temporary page.' );
try {
	$page            = get_post( $id );
	$GLOBALS['post'] = $page;
	// Translation providers can supply a formatted title on this WP_Post only.
	$page->post_title = 'North <em>Pier</em> &amp; <strong>Jetty</strong>';
	add_filter( 'the_title', $decorate, 90 );
	try {
		$heading = $widget->default_content( 'title' );
		$check( false !== strpos( $heading, $page->post_title ) && false === strpos( $heading, 'Theme addition' ), 'The original widget displays safe formatting from the current post title.' );
		$page->post_title = '<span onclick="alert(1)">North</span>';
		$heading          = $widget->default_content( 'title' );
		$check( false === strpos( $heading, 'onclick' ) && false !== strpos( $heading, 'North' ), 'KSES must still remove unsafe title attributes.' );
	} finally {
		remove_filter( 'the_title', $decorate, 90 );
	}
	foreach ( array( 'content', true, 0, array( 'title' ), null ) as $key ) {
		$check( '' === $widget->default_content( $key ), 'A dormant legacy value or non-string type cannot activate a built-in display mode.' );
	}
	add_filter( 'the_content', $decorate, 80 );
	$native = $widget->default_content( 'post_content' );
	$check( false !== strpos( $native, 'First itinerary' ) && false !== strpos( $native, 'Theme addition' ), 'Native page text passes through the content filters.' );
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
				'text'        => 'Harbour departure',
				'panels_info' => array(
					'class' => 'WP_Widget_Text',
					'grid'  => 0,
					'cell'  => 0,
				),
			),
		),
	);
	update_post_meta( $id, 'panels_data', $layout );
	$display = static function () use ( $widget, $check ) {
		$body = $widget->default_content( 'post_content' );
		$check( false !== strpos( $body, 'Harbour departure' ), 'The layout supplies the current text.' );
		$check( false === strpos( $body, 'First itinerary' ) && false === strpos( $body, 'Theme addition' ), 'Do not render an old copy or filter the outer page twice.' );
	};
	$display();
	add_filter( 'siteorigin_panels_filter_content_enabled', '__return_false', 999 );
	try {
		$display();
	} finally {
		remove_filter( 'siteorigin_panels_filter_content_enabled', '__return_false', 999 );
	}
	$GLOBALS['siteorigin_panels_current_post'] = $id;
	$blocked                                   = $widget->default_content( 'post_content' );
	$check( false === strpos( $blocked, 'First itinerary' ) && false === strpos( $blocked, 'Harbour departure' ), 'A recursive render must not fall back to stale text.' );
	$GLOBALS['siteorigin_panels_current_post'] = $prior;
	update_post_meta( $id, Sources::ARCHIVED, 1 );
	$check( $native === $widget->default_content( 'post_content' ), 'An archived layout does not replace the active native text.' );
	remove_filter( 'the_content', $decorate, 80 );

	add_filter( 'siteorigin_panels_widget_post_content_types', $arrivals );
	$check( $widget->update( $options, array() ) === $options, 'Keep extension keys and fields in their submitted form.' );
	$check( $widget->update( array( 'type' => '0' ), array() ) === array( 'type' => '0' ), 'The first numeric option is selectable.' );
	$check( $widget->update( array( 'type' => 'ti!tle' ), array() )['type'] === '', 'Do not normalize an unregistered choice into a built-in operation.' );
	$check( 'Trips:bySeason' === $widget->update( array( 'type' => array() ), $options )['type'], 'Invalid submissions retain the old selection.' );
	$check( strpos( $form( $options ), 'North &amp; South' ) !== false, 'Escape custom labels.' );
	$clean = Widgets::update( get_class( $widget ), $options + array( 'note' => '<em onclick="x()">Dawn</em>' ), array(), true );
	$check( $clean['type'] === $options['type'] && '<em>Dawn</em>' === $clean['note'], 'Keep registered settings while sanitizing new fields.' );
	remove_filter( 'siteorigin_panels_widget_post_content_types', $arrivals );
	$check( 1 === preg_match( '/value="Trips:bySeason"\s+selected=/', $form( $options ) ), 'Reopening a temporarily unavailable type must not select None.' );
	$check( $widget->update( array( 'type' => $options['type'] ), $options ) === $options, 'Keep the saved choice and extension data until the owner edits it.' );
	$check( $widget->update( array( 'type' => '' ), $options )['type'] === '', 'Choosing None explicitly still works.' );
	$check( $widget->update( array(), $options ) === $options, 'An omitted choice cannot reset the widget.' );
	$check( false === strpos( $form( array( 'type' => '"><img src="about:blank">' ) ), '<img' ), 'A saved value cannot introduce markup.' );
	$custom = static function ( $html, $saved ) use ( $options ) {
		return $options === $saved ? '<strong onclick="x()">North</strong>' : $html;
	};
	add_filter( 'siteorigin_panels_widget_post_content', $custom, 10, 2 );
	ob_start();
	try {
		$widget->widget(
			array(
				'before_widget' => '<aside>',
				'after_widget'  => '</aside>',
			),
			$options
		);
		$check( '<aside><strong>North</strong></aside>' === ob_get_contents(), 'Pass settings to the provider and sanitize its output.' );
		ob_clean();
		$widget->widget( array(), $options );
		$check( '<strong>North</strong>' === ob_get_contents(), 'A referenced widget may be rendered outside a theme sidebar.' );
	} finally {
		ob_end_clean();
		remove_filter( 'siteorigin_panels_widget_post_content', $custom, 10 );
	}
} finally {
	remove_filter( 'the_content', $decorate, 80 );
	remove_filter( 'siteorigin_panels_widget_post_content_types', $arrivals );
	$GLOBALS['siteorigin_panels_current_post'] = $prior;
	$GLOBALS['post']                           = $initial;
	wp_delete_post( $id, true );
}
WP_CLI::success( "$count Post Content checks passed." );
