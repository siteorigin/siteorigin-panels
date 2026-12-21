<?php
namespace SiteOrigin\Panels;

/** Project the current page's registered widgets into the sidebar API at read time. */
class Sidebars {
	private $groups  = array();
	private $options = array();
	private $sites   = array();

	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_action( 'widgets_init', array( $this, 'early' ), 90 );
		add_action( 'wp', array( $this, 'register_widgets' ), 1 );
		add_action( 'switch_blog', array( $this, 'switchSite' ), 10, 3 );
		add_filter( 'sidebars_widgets', array( $this, 'add_widgets_to_sidebars' ) );
	}

	public function reset() {
		$this->groups  = array();
		$this->options = array();
	}

	public function switchSite( $next, $previous, $context ) {
		if ( (int) $next === (int) $previous ) {
			return;
		}
		if ( $context === 'restore' && $this->sites ) {
			list( $this->groups, $this->options ) = array_pop( $this->sites );
		} else {
			if ( $context === 'switch' ) {
				$this->sites[] = array( $this->groups, $this->options );
			}
			$this->reset();
		}
	}

	/** WP_Widget_Factory enumerates widget options before the main query runs. */
	public function early() {
		if ( empty( $_SERVER['REQUEST_URI'] ) || is_admin() || wp_doing_cron() ||
			! siteorigin_panels_setting( 'sidebars-emulator' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
		if ( ! is_string( $path ) || strpos( $path, '/wp-json/' ) !== false ) {
			return;
		}
		$page = $this->lookup( $path );
		if ( $page && is_post_publicly_viewable( $page ) && empty( $page->post_password ) ) {
			$this->project( (int) $page->ID, Sources::classic( $page->ID ) );
		}
	}

	public function lookup( string $path ) {
		$base = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $base !== '' && strpos( $path . '/', '/' . $base . '/' ) === 0 ) {
			$path = substr( $path, strlen( $base ) + 1 ) ?: '/';
		} else {
			$base = '';
		}
		$local = Translations::path( $path, $base );
		if ( trim( $local, '/' ) === '' ) {
			$home = (int) get_option( 'page_on_front' );
			$page = $home ? get_post( $home ) : null;
		} else {
			$page = get_page_by_path( $local, OBJECT, Settings::single()->types() );
		}
		if ( $page && has_filter( 'wpml_object_id' ) ) {
			$translation = apply_filters( 'wpml_object_id', $page->ID, $page->post_type, true );
			return $translation ? get_post( $translation ) : null;
		}
		return $page;
	}

	public function generate_sidebar_widget_ids( $widgets, $post_id, $start = 1 ) {
		$counter = (int) $start;
		return $this->assign( (array) $widgets, (int) $post_id, $counter, 0 );
	}

	private function assign( array $items, int $id, int &$sequence, int $depth ): array {
		if ( $depth >= Layout::MAX_DEPTH ) {
			return $items;
		}
		// Preserve the original numeric IDs, including gaps. Keep enough room
		// for this level before assigning its children a new range.
		$base      = 10000 * $sequence;
		$segments  = max( 1, intdiv( count( $items ) + 9999, 10000 ) );
		$sequence += $segments;
		$next      = 0;
		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) || ( $depth > 0 && NestedPlacement::hidden( $item ) ) ) {
				continue;
			}
			$name   = Layout::info( $item )['class'] ?? '';
			$widget = Widgets::resolve( $name );
			if ( $widget ) {
				$offset = $i;
				if ( ! is_int( $i ) || $i < 0 || $i >= $segments * 10000 ) {
					while ( array_key_exists( $next, $items ) ) {
						++$next;
					}
					$offset = $next++;
				}
				$items[ $i ]['so_sidebar_emulator_id'] = $widget->id_base . '-' . $id . ( $base + $offset );
				$items[ $i ]['option_name']            = $widget->option_name;
			}
			if ( $name === 'SiteOrigin_Panels_Widgets_Layout' && is_array( $item['panels_data']['widgets'] ?? null ) ) {
				$items[ $i ]['panels_data']['widgets'] = $this->assign( $item['panels_data']['widgets'], $id, $sequence, $depth + 1 );
			}
		}
		return $items;
	}

	public function register_widgets() {
		// The main query corrects early guesses for rewritten, translated or archived URLs.
		$this->reset();
		if ( is_admin() || ! is_singular() || ! siteorigin_panels_setting( 'sidebars-emulator' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || post_password_required( $post ) ||
			( ! is_post_publicly_viewable( $post ) && ! current_user_can( 'read_post', $post->ID ) ) ) {
			return;
		}
		$this->project( (int) $post->ID, PostPreview::layout( $post->ID ) );
	}

	private function project( int $id, $input ) {
		$this->reset();
		$doc = Layout::decode( $input );
		if ( ! empty( $doc['widgets'] ) ) {
			$this->collect( (array) $doc['widgets'], $id, 0 );
		}
		foreach ( array_keys( $this->options ) as $key ) {
			add_filter( 'option_' . $key, array( $this, 'filter_option_' . $key ) );
			add_filter( 'default_option_' . $key, array( $this, 'filter_option_' . $key ) );
		}
	}

	public function __call( $name, $args ) {
		$registered = $args[0] ?? null;
		$prefix     = 'filter_option_';
		if ( strpos( $name, $prefix ) === 0 ) {
			$items = $this->options[ substr( $name, strlen( $prefix ) ) ] ?? array();
			if ( $items && $registered === false ) {
				// Avoid asking WP_Widget to create an option for a simulated instance.
				return array( '_multiwidget' => 1 ) + $items;
			}
			if ( is_array( $registered ) ) {
				return $registered + $items;
			}
		}
		return $registered;
	}

	private function collect( array $widgets, int $post, int $depth ) {
		if ( $depth >= Layout::MAX_DEPTH ) {
			return;
		}
		foreach ( $widgets as $item ) {
			if ( ! is_array( $item ) || ( $depth > 0 && NestedPlacement::hidden( $item ) ) ) {
				continue;
			}
			$class  = Layout::info( $item )['class'] ?? '';
			$widget = Widgets::registered( Layout::widgetClass( $class ) );
			$ref    = $item['so_sidebar_emulator_id'] ?? $item['id'] ?? null;
			if ( $widget && is_string( $ref ) && preg_match( '/^' . preg_quote( $widget->id_base, '/' ) . '-(\d+)\z/', $ref, $match ) ) {
				$this->groups[ 'sidebar-siteorigin_panels-post-' . $post ][] = $ref;
				$this->options[ $widget->option_name ][ $match[1] ]          = $item;
			}
			if ( $class === 'SiteOrigin_Panels_Widgets_Layout' && isset( $item['panels_data']['widgets'] ) ) {
				$this->collect( (array) $item['panels_data']['widgets'], $post, $depth + 1 );
			}
		}
	}

	public function add_widgets_to_sidebars( $sidebars_widgets ) {
		return is_array( $sidebars_widgets ) ? $sidebars_widgets + $this->groups : $sidebars_widgets;
	}
}
