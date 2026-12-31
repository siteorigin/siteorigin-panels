<?php
/** Integration checks for theme templates and secondary queries. */
use SiteOrigin\Panels\LoopTemplates;
use SiteOrigin\Panels\LoopQuery;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$count    = 0;
$expect   = static function ( $ok, $why ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
	++$count;
};
$widget   = new SiteOrigin_Panels_Widgets_PostLoop();
$render   = static function ( $instance ) use ( $widget ) {
	$depth = ob_get_level();
	ob_start();
	try {
		$widget->widget(
			array(
				'before_widget' => '<section>',
				'after_widget'  => '</section>',
				'before_title'  => '<h2>',
				'after_title'   => '</h2>',
			),
			$instance
		);
		return ob_get_contents();
	} finally {
		while ( ob_get_level() > $depth ) {
			ob_end_clean();
		}
	}
};
$initial  = array_intersect_key( $GLOBALS, array_flip( array( 'post', 'more', 'wp_query', 'siteorigin_panels_current_post' ) ) );
$pin      = get_option( 'sticky_posts', array() );
$get      = $_GET;
$ids      = array();
$observed = array();
$watch    = static function ( $args ) use ( &$observed, $expect, $widget ) {
	$expect(
		$widget::$rendering_loop && $widget::$current_loop_instance === $widget::get_current_loop_instance() &&
		$widget::$current_loop_template === $widget::get_current_loop_template() && $widget::$current_pagination_id === $widget::get_current_pagination_id(),
		'Theme fields and the active Post Loop disagree.'
	);
	$observed[] = array( $args, SiteOrigin_Panels_Widgets_PostLoop::get_current_pagination_id(), SiteOrigin_Panels_Widgets_PostLoop::get_current_loop_template() );
	return $args;
};
$names    = array( 'Cedar valley', 'Sea cliff', 'Summit path' );
$labels   = LoopTemplates::labels();
try {
	foreach ( $names as $title ) {
		$ids[] = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_title'   => $title,
				'post_content' => "More about $title",
				'post_status'  => 'publish',
			)
		);
	}
	$parent                                    = get_post( $ids[1] );
	$GLOBALS['post']                           = $parent;
	$GLOBALS['siteorigin_panels_current_post'] = $parent->ID;
	$GLOBALS['more']                           = 4;
	$mainQuery                                 = $GLOBALS['wp_query'];
	$legacy                                    = new SiteOrigin_Panels_Widget_List();
	$legacy->add_post_query_fields();
	$expect( count( array_intersect( array_keys( $legacy->form_args ), array( 'query_post_type', 'query_posts_per_page', 'query_orderby', 'query_order', 'query_sticky', 'query_additional' ) ) ) === 6, 'Theme widget query controls were lost.' );
	$criteria = array(
		'query_post_type'      => 'post',
		'query_posts_per_page' => -1,
		'query_additional'     => 'orderby=post__in&post__in=' . implode( '%2C', $ids ) . '&fields=ids',
		'query_sticky'         => 'ignore',
	);
	$cleaned  = $legacy->update( $criteria, array() );
	$expect( $cleaned['query_posts_per_page'] === -1 && $cleaned['query_additional'] === $criteria['query_additional'], 'Theme widget query settings changed on save.' );
	$found = SiteOrigin_Panels_Widget::get_query_posts( $cleaned );
	$expect( $found instanceof WP_Query && $found->posts === $ids && $GLOBALS['wp_query'] === $mainQuery, 'Legacy queries support fields=ids and can include the current post.' );
	update_option( 'sticky_posts', array( $ids[1] ) );
	$cleaned['query_sticky'] = 'only';
	$expect( SiteOrigin_Panels_Widget::get_query_posts( $cleaned )->posts === array( $ids[1] ), 'Theme widget sticky mode missed the requested post.' );
	update_option( 'sticky_posts', $pin );
	$instance = array(
		'title'          => 'Discover',
		'posts_per_page' => 3,
		'additional'     => 'orderby=post__in&post__in=' . implode( ',', $ids ),
		'pagination_id'  => 34,
		'template'       => '',
	);
	add_filter( 'siteorigin_panels_postloop_query_args', $watch );
	$titleMarkup = static function ( $value ) {
		return '<em>' . $value . '</em>';
	};
	add_filter( 'widget_title', $titleMarkup, 99 );
	try {
		$html = $render( $instance );
	} finally {
		remove_filter( 'widget_title', $titleMarkup, 99 );
	}
	$expect( strpos( $html, $names[0] ) !== false && strpos( $html, $names[1] ) === false && strpos( $html, $names[2] ) !== false, 'Explicit inclusions must respect the current page.' );
	$expect( strpos( $html, '<h2><em>Discover</em></h2>' ) !== false, 'Widget title formatting was lost.' );
	$expect( get_the_ID() === $parent->ID && $GLOBALS['wp_query'] === $mainQuery && $GLOBALS['more'] === 4, 'The loop changed the surrounding page.' );
	$expect( ! $widget::is_rendering_loop() && $widget::get_current_loop_instance() === null, 'The loop registry leaked after a query.' );
	$expect( $observed[0][0]['post__in'] === array( $ids[0], $ids[2] ), 'The historical query hook did not receive normalized IDs.' );
	add_filter( 'siteorigin_panels_postloop_exclude_current_post', '__return_false' );
	$expect( strpos( $render( $instance ), $names[1] ) !== false, 'The provider could not include the current post.' );
	remove_filter( 'siteorigin_panels_postloop_exclude_current_post', '__return_false' );

	$instance['posts_per_page'] = 1;
	add_filter( 'siteorigin_panels_post_loop_custom_pagination', '__return_true' );
	$_GET['page-34'] = '2';
	$html            = $render( $instance );
	$expect( strpos( $html, $names[2] ) !== false && strpos( $html, $names[0] ) === false && end( $observed )[1] === 34, 'A dedicated page parameter did not select its own page.' );
	$instance['pagination_id'] = 35;
	$html                      = $render( $instance );
	$expect( strpos( $html, $names[0] ) !== false && strpos( $html, $names[2] ) === false && end( $observed )[1] === 35, 'Two widgets consumed the same page number.' );
	$expect( $widget::get_current_pagination_id() === null, 'The current pagination ID leaked.' );
	remove_filter( 'siteorigin_panels_post_loop_custom_pagination', '__return_true' );
	$window  = array(
		'post__in'            => $ids,
		'post_type'           => 'post',
		'orderby'             => 'post__in',
		'posts_per_page'      => 1,
		'offset'              => 1,
		'paged'               => 2,
		'posts_limit'         => 2,
		'ignore_sticky_posts' => true,
	);
	$limited = LoopQuery::run( $window );
	$expect( $limited->posts[0]->ID === $ids[2] && $limited->max_num_pages === 2, 'An offset repeated the first page of results.' );
	$window['paged'] = 3;
	$expect( ! LoopQuery::run( $window )->have_posts(), 'A page beyond the limit repeated earlier posts.' );
	$window['posts_per_page'] = 2;
	$window['paged']          = 1;
	$window['posts_limit']    = 1;
	$limited                  = LoopQuery::run( $window );
	$expect( $limited->post_count === 1 && $limited->posts[0]->ID === $ids[1] && $limited->found_posts === 1, 'A short result limit was ignored.' );
	$instance['posts_per_page'] = 3;
	update_option( 'sticky_posts', array( $ids[0] ) );
	$instance['sticky'] = 'only';
	$html               = $render( $instance );
	$expect( strpos( $html, $names[0] ) !== false && strpos( $html, $names[2] ) === false, 'Sticky-only filter returned another post.' );
	$instance['sticky'] = 'exclude';
	$html               = $render( $instance );
	$expect( strpos( $html, $names[0] ) === false && strpos( $html, $names[2] ) !== false, 'A sticky post was included.' );
	update_option( 'sticky_posts', array() );
	$instance['sticky'] = 'only';
	$expect( $render( $instance ) === '', 'No sticky posts must not become an unbounded query.' );
	unset( $instance['sticky'] );

	$structured = array(
		'posts' => array(
			'post_type'      => 'post',
			'post__in'       => array_reverse( $ids ),
			'orderby'        => 'post__in',
			'posts_per_page' => 3,
			'order'          => 'ASC',
		),
	);
	$serialized = array( 'posts' => http_build_query( $structured['posts'] ) );
	$normal     = $render( $structured );
	$bare       = SiteOrigin\Panels\Html::capture(
		static function () use ( $widget, $structured ) {
			$widget->widget( array(), array( 'title' => 'Morning walk' ) + $structured );
		}
	);
	$expect( 0 === strpos( $bare, 'Morning walk' ) && false !== strpos( $bare, $names[2] ), 'A Legacy Widget reference needs no sidebar or title wrappers.' );
	$expect( $normal === $render( array( 'posts' => wp_json_encode( $structured['posts'] ) ) ), 'An older JSON query selected a different post list.' );
	$expect( $normal === $render( $serialized ) && strpos( $normal, $names[2] ) < strpos( $normal, $names[0] ), 'Structured and encoded selectors differed.' );
	$expect( strpos( $normal, $names[1] ) === false, 'The selector included its own builder page.' );
	// WordPress filters post content, including query strings in block attributes.
	$filtered = wp_kses_post( $serialized['posts'] );
	$expect( $filtered !== $serialized['posts'] && $normal === $render( array( 'posts' => $filtered ) ), 'An HTML-filtered selector lost the selected order.' );
	$reopened = $widget->update( array( 'title' => '' ), array( 'posts' => $filtered ) );
	$expect( $filtered === $reopened['posts'] && $normal === $render( $reopened ), 'An unrelated edit must preserve the filtered query.' );
	$expect( $normal === $render( array( 'posts' => array( 'additional' => $filtered ) ) ), 'Nested additional arguments lost their order.' );
	$expect( $normal === $render( array( 'additional' => $filtered ) ), 'Classic additional arguments lost their order.' );
	$parts = LoopQuery::settings( '?post_type=page&amp;s=Rock%20%26amp%3B%20Pop&amp;meta_query%5B0%5D%5Bvalue%5D=4%265&amp;amp=7' );
	$expect( 'page' === $parts['post_type'] && 'Rock &amp; Pop' === $parts['s'], 'Recognize an optional question mark without changing search terms.' );
	$expect( '4&5' === $parts['meta_query'][0]['value'] && '7' === $parts['amp'], 'Keep bracketed clauses and literal argument names.' );
	$expect( array( 's' => 'Rock &amp; Pop' ) === LoopQuery::settings( '{"s":"Rock &amp; Pop"}' ), 'JSON search text stays as entered.' );
	$instance['additional'] .= '&fields=ids';
	$expect( substr_count( $render( $instance ), '<article>' ) === 2, 'IDs-only rows were not restored to full posts.' );
	$instance['additional'] .= '&fields=id%3D%3Eparent';
	$expect( substr_count( $render( $instance ), '<article>' ) === 2, 'Partial rows were not restored to full posts.' );

	if ( isset( $labels['loops/loop-grid.php'] ) ) {
		$instance['template'] = 'loops/loop-grid.php';
		$grid                 = $render( $instance );
		$expect( $labels['loops/loop-grid.php'] === 'Grid' && strpos( $grid, 'vantage-grid-loop' ) !== false && substr_count( $grid, '<article' ) === 2, 'Vantage Grid failed.' );
		$expect( $widget::locate_template( array( 'absent.php', 'loops/loop-grid.php' ) ) === realpath( get_template_directory() . '/loops/loop-grid.php' ), 'Template resolution ignored the first available choice.' );
		$expect( end( $observed )[2] === 'loops/loop-grid.php' && get_the_ID() === $parent->ID, 'The template identity escaped its context.' );
	}
	$expect( ! $widget->validate_template_file( 'functions.php' ) && ! $widget->validate_template_file( 'old-theme/loop-old.php' ), 'An unavailable loop was offered.' );
	$imported = $widget->update( array( 'template' => 'old-theme/loop-old.php' ), $instance );
	$expect( $imported['template'] === 'old-theme/loop-old.php' && $imported['pagination_id'] === 35, 'Changing themes should preserve the selection and paging ID.' );
	if ( class_exists( 'SiteOrigin_Panels_Widgets_PostLoop_Helper' ) ) {
		$helper = new SiteOrigin_Panels_Widgets_PostLoop_Helper( array_keys( $labels ) );
		$legacy = array(
			'post_type' => 'post',
			'order'     => 'ASC',
			'other'     => 'Retained',
		);
		$next   = $helper->modify_instance( $legacy );
		$expect( $next['posts']['post_type'] === 'post' && $next['posts']['order'] === 'ASC' && $next['other'] === 'Retained' && ! isset( $next['post_type'] ), 'Legacy selection was not migrated.' );
		$expect( $helper->modify_instance( $next ) === $next, 'A second migration changed the selector.' );
	}
	$stop = static function () {
		throw new RuntimeException( 'Cancel loop' );
	};
	add_filter( 'siteorigin_panels_postloop_query_args', $stop, 100 );
	try {
		$render( $instance );
		throw new RuntimeException( 'Listener did not fire' );
	} catch ( RuntimeException $error ) {
		$expect( $error->getMessage() === 'Cancel loop' && ! $widget::is_rendering_loop() && $widget::get_current_pagination_id() === null, 'An interrupted query changed the next loop.' );
	} finally {
		remove_filter( 'siteorigin_panels_postloop_query_args', $stop, 100 );
	}
	$presets = LoopQuery::presets();
	$expect( ! $widget::$rendering_loop && $widget::$current_pagination_id === null && $widget::$current_loop_instance === null && $widget::$current_loop_template === null, 'Theme fields survived an interrupted query.' );
	$expect( isset( $presets['types']->post ) && $presets['taxonomies']->category['restBase'] === 'categories', 'Missing editor post type or taxonomy.' );
	WP_CLI::success( "$count Post Loop checks passed on " . get_template() . '.' );
} finally {
	remove_filter( 'siteorigin_panels_postloop_query_args', $watch );
	remove_filter( 'siteorigin_panels_postloop_exclude_current_post', '__return_false' );
	remove_filter( 'siteorigin_panels_post_loop_custom_pagination', '__return_true' );
	foreach ( array( 'post', 'more', 'wp_query', 'siteorigin_panels_current_post' ) as $key ) {
		if ( array_key_exists( $key, $initial ) ) {
			$GLOBALS[ $key ] = $initial[ $key ];
		} else {
			unset( $GLOBALS[ $key ] );
		}
	}
	$_GET = $get;
	update_option( 'sticky_posts', $pin );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
