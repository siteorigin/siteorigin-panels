<?php
/**
 * Plugin Name: Panels E2E CSS Container
 * Description: Test-only must-use plugin. Declares a theme content container for the CSS container breaker while ?panels_e2e_css_container=1 is present. Never shipped (the release build excludes tests/).
 */
if ( isset( $_GET['panels_e2e_css_container'] ) ) {
	add_filter( 'siteorigin_panels_theme_container_selector', function () {
		return '.e2e-wrap > .e2e-container';
	} );
	add_filter( 'siteorigin_panels_theme_container_width', function () {
		return '600px';
	} );
}

/*
 * Search results show the full post, so the layout renders there. The breaker test needs a search
 * page that renders a layout, and a block theme's search template may print only the excerpt
 * (WordPress 7.2's default theme does).
 */
if ( isset( $_GET['panels_e2e_css_container'] ) ) {
	add_filter(
		'render_block_core/post-excerpt',
		function ( $content ) {
			return is_search() && get_post() ? apply_filters( 'the_content', get_the_content() ) : $content;
		}
	);
}

/*
 * An in-content widget area: with ?panels_e2e_sidebar_in_content=1, the e2e widget area prints
 * once, at the end of the first post content rendered on a search or archive page, after Page
 * Builder's own the_content filter. panels-e2e-builder.php then leaves it out of the footer.
 */
if ( isset( $_GET['panels_e2e_css_container'], $_GET['panels_e2e_sidebar_in_content'] ) ) {
	add_filter(
		'the_content',
		function ( $content ) {
			static $printed = false;

			// An excerpt runs the_content too, and keeps only its text.
			if ( $printed || is_admin() || is_singular() || doing_filter( 'get_the_excerpt' ) || ! is_active_sidebar( 'panels-e2e-sidebar' ) ) {
				return $content;
			}
			$printed = true;

			// A list, because a widget area prints its widgets as list items.
			ob_start();
			echo '<ul id="panels-e2e-sidebar-in-content">';
			dynamic_sidebar( 'panels-e2e-sidebar' );
			echo '</ul>';

			return $content . ob_get_clean();
		},
		20
	);
}

/*
 * A theme that renders a result post's layout itself: with ?panels_e2e_render_result=ID, that
 * post's layout prints at the top of the body on a search or archive page, outside any widget
 * area and outside the_content.
 */
if ( isset( $_GET['panels_e2e_css_container'], $_GET['panels_e2e_render_result'] ) ) {
	add_action(
		'wp_body_open',
		function () {
			if ( ! is_singular() ) {
				echo siteorigin_panels_render( absint( $_GET['panels_e2e_render_result'] ) );
			}
		}
	);
}
