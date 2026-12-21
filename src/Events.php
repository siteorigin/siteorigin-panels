<?php
namespace SiteOrigin\Panels;

/** Events Manager owns the event loop, publishing and duplication lifecycle. */
class Events {
	private $queries = array();
	private $copies  = 0;

	public static function single() {
		static $events;
		if ( ! $events ) {
			$events = new self();
		}
		return $events;
	}

	public function __construct() {
		add_action( 'loop_start', array( $this, 'loop_start' ) );
		add_action( 'loop_end', array( $this, 'loop_end' ) );
		add_filter( 'siteorigin_panels_filter_content_enabled', array( $this, 'enabled' ), 10, 2 );
		add_filter( 'siteorigin_panels_copy_content_update_method', array( $this, 'copy_content_update_method' ), 10, 4 );
		add_action( 'em_event_duplicate_pre', array( $this, 'duplicate_pre' ) );
		add_filter( 'em_event_get_event_meta', array( $this, 'filter_duplicate_meta' ) );
		add_filter( 'em_event_duplicate', array( $this, 'duplicate_copy_panels_data' ), 10, 2 );
		add_filter( 'em_widget_calendar_get_args', array( $this, 'calendar_args' ), 90 );
	}

	/** Events Manager flattens each argument into calendar navigation data.
	 * The widget has already received the layout metadata at this point.
	 */
	public function calendar_args( $args ) {
		if ( is_array( $args ) && is_array( $args['panels_info'] ?? null ) && ( $args['panels_info']['class'] ?? '' ) === 'EM_Widget_Calendar' ) {
			unset( $args['panels_info'] );
		}
		return $args;
	}

	private static function event( $type ): bool {
		return in_array( $type, array( 'event', 'event-recurring' ), true );
	}

	public function copy_content_update_method( $method, $post, $post_id, $panels_data ) {
		return self::event( get_post_type( $post_id ) ) ? 'direct_db' : $method;
	}

	public function loop_start() {
		$query = func_get_args()[0] ?? null;
		// At loop_start, WordPress can still have the previous post in $GLOBALS.
		$post = $query->post ?? null;
		$type = get_post_type( $post );
		if ( self::event( $type ) && in_array( $type, (array) siteorigin_panels_setting( 'post-types' ), true ) ) {
			$this->queries[ is_object( $query ) ? spl_object_hash( $query ) : 'main' ] = true;
		}
	}

	public function loop_end() {
		$query = func_get_args()[0] ?? null;
		unset( $this->queries[ is_object( $query ) ? spl_object_hash( $query ) : 'main' ] );
	}

	public function enabled( $enabled, $post = null ) {
		return $this->queries && self::event( get_post_type( $post ) ) ? false : $enabled;
	}

	public function duplicate_pre() {
		++$this->copies;
	}

	public function filter_duplicate_meta( $event_meta ) {
		if ( $this->copies && is_array( $event_meta ) ) {
			// The bulk event copier cannot round-trip widget arrays. Conversion
			// snapshots and revision history belong to the source page alone.
			unset( $event_meta['panels_data'], $event_meta[ Documents::BACKUP ], $event_meta[ Sources::ARCHIVED ], $event_meta[ ClassicMaps::KEY ] );
		}
		return $event_meta;
	}

	public function duplicate_copy_panels_data( $duplicated_event, $source_event ) {
		$this->copies = max( 0, $this->copies - 1 );
		$from         = (int) ( $source_event->post_id ?? 0 );
		$to           = (int) ( $duplicated_event->post_id ?? 0 );
		Sources::duplicate( $from, $to );
		return $duplicated_event;
	}
}
