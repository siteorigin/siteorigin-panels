<?php
namespace SiteOrigin\Panels;

/** Project the current page's registered widgets into the sidebar API at read time. */
final class Sidebars {
	private $groups  = array();
	private $options = array();

	public static function single(): self {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_action( 'wp', array( $this, 'register_widgets' ), 1 );
		add_filter( 'sidebars_widgets', array( $this, 'add_widgets_to_sidebars' ) );
	}

	public function generate_sidebar_widget_ids( $widgets, $post_id, $start = 1 ) {
		$counter = (int) $start;
		return $this->assign( (array) $widgets, (int) $post_id, $counter, 0 );
	}

	private function assign( array $items, int $id, int &$sequence, int $depth ): array {
		if ( $depth >= Layout::MAX_DEPTH ) {
			return $items;
		}
		$base = 10000 * $sequence++;
		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$name   = Layout::info( $item )['class'] ?? '';
			$widget = Widgets::resolve( $name );
			if ( $widget ) {
				$items[ $i ]['so_sidebar_emulator_id'] = $widget->id_base . '-' . $id . ( $base + (int) $i );
				$items[ $i ]['option_name']            = $widget->option_name;
			}
			if ( $name === 'SiteOrigin_Panels_Widgets_Layout' && is_array( $item['panels_data']['widgets'] ?? null ) ) {
				$items[ $i ]['panels_data']['widgets'] = $this->assign( $item['panels_data']['widgets'], $id, $sequence, $depth + 1 );
			}
		}
		return $items;
	}

	public function register_widgets() {
		if ( is_admin() || ! is_singular() || ! siteorigin_panels_setting( 'sidebars-emulator' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || post_password_required( $post ) ) {
			return;
		}
		$doc = Layout::decode( get_post_meta( $post->ID, 'panels_data', true ) );
		if ( ! empty( $doc['widgets'] ) ) {
			$this->collect( (array) $doc['widgets'], $post->ID, 0 );
		}
		foreach ( $this->options as $key => $items ) {
			add_filter(
				'option_' . $key,
				function ( $registered ) use ( $items ) {
					return is_array( $registered ) ? $registered + $items : $registered;
				}
			);
		}
	}

	private function collect( array $widgets, int $post, int $depth ) {
		if ( $depth >= Layout::MAX_DEPTH ) {
			return;
		}
		foreach ( $widgets as $item ) {
			if ( ! is_array( $item ) ) {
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
