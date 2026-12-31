<?php
namespace SiteOrigin\Panels;

/** WP Event Manager has separate hooks for its description helpers and listing template. */
final class EventListing {
	private $overviews = array();

	public function __construct() {
		add_filter( 'display_event_description', array( Plugin::single(), 'generate_post_content' ), 11 );
		add_filter( 'wpem_display_event_description', array( $this, 'description' ), 11 );
		add_filter( 'event_manager_get_event_description', array( $this, 'requested' ), 5, 2 );
		add_action( 'single_event_overview_start', array( $this, 'begin' ), PHP_INT_MAX );
		add_action( 'single_event_overview_end', array( $this, 'finish' ), 0 );
		add_filter( 'wpem_the_content', array( $this, 'overview' ), 7 );
	}

	/** This formatting hook has no ID. Never substitute a surrounding page. */
	public function description( $content ) {
		$post = $GLOBALS['post'] ?? null;
		return $post instanceof \WP_Post && 'event_listing' === $post->post_type
			? Plugin::single()->generate_post_content( $content ) : $content;
	}

	/** The helper and structured data API supply the requested listing here.
	 * Earlier formatting can still contain the surrounding loop's content. */
	public function requested( $content, $event = null ) {
		$current = $GLOBALS['post'] ?? null;
		if ( ! $event instanceof \WP_Post || 'event_listing' !== $event->post_type || $event->ID < 1 || ! is_string( $content ) ) {
			return $content;
		}
		// The helper does not parse blocks. A finished description for this
		// event should pass through without another widget render.
		if ( $current instanceof \WP_Post && $current->ID === $event->ID && ! Sources::hasLayout( $content ) ) {
			return $content;
		}
		$layout = Sources::owns( $event );
		if ( ! $layout && ! Sources::owns( $current ) ) {
			return $content;
		}
		if ( ! DocumentAccess::visible( $event, true ) ) {
			return '';
		}
		// Keep the shared description independent of the visitor and the outer loop.
		return $layout ? Seo::media( '', $event ) : get_the_content( null, false, $event );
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
