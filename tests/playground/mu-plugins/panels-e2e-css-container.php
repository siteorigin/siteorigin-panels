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
