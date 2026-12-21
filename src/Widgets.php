<?php
namespace SiteOrigin\Panels;

/** Isolate mutable WP_Widget state between editor requests and sibling instances. */
final class Widgets {
	/** WordPress has used three identity formats for registrations by object. */
	public static function catalogKey( $key, $widget ) {
		if ( $key === spl_object_hash( $widget ) ) {
			return get_class( $widget );
		}
		if ( function_exists( 'spl_object_id' ) ) {
			$id = spl_object_id( $widget ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.spl_object_idFound -- The function_exists guard handles PHP 7.0 and 7.1.
			if ( $key === $id || $key === 'spl_object_id:' . $id ) {
				return get_class( $widget );
			}
		}
		return $key;
	}

	public static function registered( $key ) {
		global $wp_widget_factory;
		if ( ( ! is_string( $key ) && ! is_int( $key ) ) || $key === '' ) {
			return null;
		}
		$instances = $wp_widget_factory->widgets ?? array();
		if ( isset( $instances[ $key ] ) && $instances[ $key ] instanceof \WP_Widget ) {
			return $instances[ $key ];
		}
		foreach ( $instances as $instance ) {
			if ( $instance instanceof \WP_Widget && strcasecmp( $key, get_class( $instance ) ) === 0 ) {
				return $instance;
			}
		}
		// A dormant historic widget can still render stored instances without
		// making it a choice in the picker on a new site.
		return Historic::instance( $key );
	}

	public static function resolve( $name, array $input = array() ) {
		$class = apply_filters( 'siteorigin_panels_widget_class', Layout::widgetClass( $name ) );
		if ( ! is_string( $class ) || $class === '' ) {
			return null;
		}
		$widget = apply_filters( 'siteorigin_panels_widget_object', self::registered( $class ), $class, $input );
		return $widget instanceof \WP_Widget ? $widget : null;
	}

	public static function values( array $widget ): array {
		if ( ! isset( $widget['panels_info'] ) && isset( $widget['info']['class'], $widget['info']['grid'], $widget['info']['cell'] ) ) {
			unset( $widget['info'] );
		}
		unset( $widget['panels_info'] );
		return $widget;
	}

	public static function form( $name, array $values ): array {
		$widget = self::resolve( $name, $values );
		if ( ! $widget ) {
			return array(
				'html'   => apply_filters( 'siteorigin_panels_missing_widget_form', '', $name, $values ),
				'prefix' => '',
			);
		}
		$previous = $widget->number;
		$number   = wp_rand( 10000, 9999999 );
		$widget->_set( $number );
		$prefix = 'widget-' . $widget->id_base . '[' . $number . ']';
		$level  = ob_get_level();
		ob_start();
		try {
			$values = apply_filters( 'widget_form_callback', $values, $widget );
			if ( $values !== false ) {
				$status = $widget->form( $values );
				do_action_ref_array( 'in_widget_form', array( &$widget, &$status, &$values ) );
			}
			$html = ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$widget->_set( $previous );
		}
		$html = apply_filters( 'siteorigin_panels_widget_form', $html, $name, $values );
		return array(
			'html'   => $html,
			'prefix' => $prefix,
		);
	}

	/** Recurse through structured input without converting scalar flags to strings. */
	public static function clean( $value, int $level = 0 ) {
		if ( $level > 96 ) {
			throw new \InvalidArgumentException( 'Maximum field depth exceeded.' );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $field => $child ) {
				$value[ $field ] = self::clean( $child, $level + 1 );
			}
			return $value;
		}
		if ( is_string( $value ) ) {
			// A query string is structured data. Running a bare ampersand through
			// KSES here changes the name of the following argument.
			return preg_match( '/[<>]|&(?:[a-z][a-z0-9]*|#(?:[0-9]+|x[0-9a-f]+));/i', $value )
				? wp_kses_post( $value ) : wp_kses_no_null( $value );
		}
		return is_scalar( $value ) ? $value : null;
	}

	/**
	 * Call update only when the instance is new or changed. Older instances may
	 * contain data a plugin can display but no longer understands how to edit.
	 */
	public static function update( $class, array $input, array $previous, bool $limit ): array {
		// The Custom Post Type Builder tracks which instances have diverged from
		// a shared template. Core widgets discard options they do not own.
		$edited = self::templateState( $input );
		unset( $input['cpt_widget_edited'], $previous['cpt_widget_edited'] );
		$widget = self::resolve( $class, $input );
		if ( $limit ) {
			$input = self::clean( $input );
		}
		if ( ! $widget ) {
			return $edited + $input;
		}
		$changed = $widget->update( $input, $previous );
		$changed = apply_filters( 'widget_update_callback', $changed, $input, $previous, $widget );
		if ( $changed === false ) {
			throw new \InvalidArgumentException( __( 'The widget declined the update.', 'siteorigin-panels' ) );
		}
		if ( ! is_array( $changed ) ) {
			throw new \InvalidArgumentException( __( 'The widget did not return any settings.', 'siteorigin-panels' ) );
		}
		return $edited + ( $limit ? self::clean( $changed ) : $changed );
	}

	private static function templateState( array $settings ): array {
		if ( ! array_key_exists( 'cpt_widget_edited', $settings ) ) {
			return array();
		}
		return array( 'cpt_widget_edited' => in_array( $settings['cpt_widget_edited'], array( true, 1, '1', 'true' ), true ) );
	}

	/** An extension may supply a full replacement. Only update changed instances. */
	public static function fromFilter( $data, array $prior ): array {
		return self::clean( self::prepare( self::clean( $data ), $prior ) );
	}

	public static function prepare( $data, $old = null, bool $restrict = false, int $depth = 0, array $unchanged = array(), $report = null ): array {
		$doc = Layout::forWrite( $data, $old );
		if ( $doc === null || $depth > Layout::MAX_DEPTH ) {
			throw new \InvalidArgumentException( __( 'This layout is incomplete. The last saved layout has been kept.', 'siteorigin-panels' ) );
		}
		$limit  = $restrict || ! current_user_can( 'unfiltered_html' );
		$before = is_array( $old ) ? ( $old['widgets'] ?? array() ) : array();
		$byId   = array();
		foreach ( (array) $before as $previous ) {
			if ( ! is_array( $previous ) ) {
				continue;
			}
			$key = Layout::info( $previous )['widget_id'] ?? null;
			if ( is_string( $key ) && $key !== '' ) {
				$byId[ $key ] = $previous;
			}
		}
		if ( $limit ) {
			// Layout and style fields also belong to extensions.
			$structure = $doc;
			unset( $structure['widgets'] );
			$doc = self::clean( $structure ) + array( 'widgets' => $doc['widgets'] );
		}
		foreach ( $doc['widgets'] as $i => $widget ) {
			if ( isset( $unchanged[ $i ] ) && $unchanged[ $i ] === $widget ) {
				continue;
			}
			$meta  = Layout::info( $widget );
			$class = Layout::widgetClass( $meta['class'] );
			$ref   = $meta['widget_id'] ?? null;
			$prior = is_string( $ref ) && $ref !== '' ? ( $byId[ $ref ] ?? array() ) : ( $before[ $i ] ?? array() );
			if ( ! is_array( $prior ) || Layout::widgetClass( Layout::info( $prior )['class'] ?? null ) !== $class ) {
				$prior = array();
			}
			$values = self::values( $widget );
			$saved  = self::values( $prior );
			if ( $prior && $prior === $widget && ! $restrict ) {
				continue;
			}
			$state = self::templateState( $values );
			unset( $values['cpt_widget_edited'], $saved['cpt_widget_edited'] );
			if ( $class === 'SiteOrigin_Panels_Widgets_Layout' ) {
				$nested                = Layout::decode( $values['panels_data'] ?? null );
				$values['panels_data'] = StyleFields::forSave( self::prepare( $nested, $saved['panels_data'] ?? null, $limit, 1 + $depth ), $limit );
				if ( empty( $values['builder_id'] ) || ! is_string( $values['builder_id'] ) ) {
					$values['builder_id'] = wp_unique_id( 'layout-' ) . '-' . wp_rand();
				}
				if ( $limit ) {
					$values = self::clean( $values );
				}
			} elseif ( ! $prior || $values !== $saved || $restrict ) {
				$values = self::update( $class, $values, $saved, $limit );
			}
			$values        = $state + $values;
			$meta['class'] = $class;
			unset( $meta['raw'] );
			$values['panels_info'] = $limit ? self::clean( $meta ) : $meta;
			// Preserve the original order of surviving options. An order change
			// alone can mark an imported block dirty every time it is opened.
			$doc['widgets'][ $i ] = array_replace( array_intersect_key( $widget, $values ), $values );
			if ( $report ) {
				$report->widget( $i, $doc['widgets'][ $i ] );
			}
		}
		return $doc;
	}
}
