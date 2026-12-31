<?php
namespace SiteOrigin\Panels;

/** WP Event Manager has separate hooks for its description helpers and listing template. */
final class EventListing {
	private $overviews = array();

	public function __construct() {
		add_filter( 'display_event_description', array( Plugin::single(), 'generate_post_content' ), 11 );
		add_filter( 'wpem_display_event_description', array( Plugin::single(), 'generate_post_content' ), 11 );
		add_action( 'single_event_overview_start', array( $this, 'begin' ), PHP_INT_MAX );
		add_action( 'single_event_overview_end', array( $this, 'finish' ), 0 );
		add_filter( 'wpem_the_content', array( $this, 'overview' ), 7 );
	}

	public function begin() {
		$this->overviews[] = array( get_current_blog_id(), $GLOBALS['post'] ?? null );
	}

	public function finish() {
		array_pop( $this->overviews );
	}

	/** The filter also handles organizer and venue descriptions, including empty ones.
	 * Match the template's original body before auto-embedding or paragraph formatting. */
	public function overview( $content ) {
		$frame = end( $this->overviews );
		$post  = $GLOBALS['post'] ?? null;
		if ( ! $frame || ! $post instanceof \WP_Post || 'event_listing' !== $post->post_type ||
			$frame[0] !== get_current_blog_id() || $frame[1] !== $post || $post->post_content !== $content ) {
			return $content;
		}
		// Only the listing body belongs to this frame. Its widgets can start nested loops.
		$this->overviews[ count( $this->overviews ) - 1 ] = null;
		if ( ! Sources::owns( $post ) ) {
			return $content;
		}
		return DocumentAccess::visible( $post ) ? Plugin::single()->generate_post_content( $content ) : '';
	}
}
