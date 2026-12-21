<?php
namespace SiteOrigin\Panels;

/**
 * A Page Builder widget is part of a document. It has no persistent widget
 * number and its ACF values must never overwrite a normal sidebar option.
 */
class AdvancedFields {
	private $forms = array();

	public static function available(): bool {
		return function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) &&
			( ! defined( 'ACF_VERSION' ) || version_compare( ACF_VERSION, '5.7.10', '>=' ) );
	}

	public static function single() {
		static $fields;
		if ( ! $fields ) {
			$fields = new self();
		}
		return $fields;
	}

	public function __construct() {
		add_action( 'siteorigin_panels_before_widget_form', array( $this, 'store_acf_widget_fields_instance' ), 1, 2 );
		add_action( 'siteorigin_panels_after_widget_form', array( $this, 'close' ), 99 );
		add_filter( 'acf/pre_load_value', array( $this, 'load_panels_widget_field_data' ), 10, 3 );
		add_action( 'siteorigin_panel_enqueue_admin_styles', array( $this, 'enqueue_assets' ) );
	}

	public function enqueue_assets() {
		if ( function_exists( 'acf_enqueue_scripts' ) ) {
			acf_enqueue_scripts();
		}
	}

	public static function groups( $base ): array {
		return self::available() && $base ? (array) acf_get_field_groups( array( 'widget' => $base ) ) : array();
	}

	private static function definitions( $base ): array {
		$fields = array();
		foreach ( self::groups( $base ) as $group ) {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				if ( is_array( $field ) && ! empty( $field['key'] ) ) {
					$fields[ $field['key'] ] = $field;
				}
			}
		}
		return $fields;
	}

	public function store_acf_widget_fields_instance( $the_widget, $instance ) {
		$this->forms[] = array(
			'id'     => 'widget_' . $the_widget->id,
			'values' => is_array( $instance['acf'] ?? null ) ? array_intersect_key( $instance['acf'], self::definitions( $the_widget->id_base ) ) : array(),
		);
	}

	public function close() {
		array_pop( $this->forms );
	}

	public function load_panels_widget_field_data( $value, $post_id, $widget_field ) {
		$active = end( $this->forms );
		if ( ! $active || $active['id'] !== $post_id || ! isset( $widget_field['key'] ) ) {
			return $value;
		}
		return $active['values'][ $widget_field['key'] ] ?? $value;
	}

	/** A repeater has a hidden template. Its index, unlike numeric zero, is never author data. */
	private static function values( $value, int $depth = 0 ) {
		if ( $depth > 64 ) {
			throw new \InvalidArgumentException( __( 'The custom fields are nested too deeply.', 'siteorigin-panels' ) );
		}
		if ( ! is_array( $value ) ) {
			return Widgets::clean( $value );
		}
		unset( $value['acfcloneindex'] );
		foreach ( $value as $key => $child ) {
			$value[ $key ] = self::values( $child, $depth + 1 );
		}
		return $value;
	}

	/**
	 * Detach the ACF envelope before the normal widget callbacks. In particular,
	 * ACF's JSON widget handler persists to an option even during a preview.
	 */
	public static function take( $widget, array &$input, array $old ): array {
		unset( $input['_acf_fields'] );
		if ( array_key_exists( 'acf', $input ) && ! is_array( $input['acf'] ) && self::available() ) {
			if ( ! empty( $input['acf'] ) ) {
				throw new \InvalidArgumentException( __( 'Expected a collection of custom fields.', 'siteorigin-panels' ) );
			}
			unset( $input['acf'] );
		}
		if ( ! is_array( $input['acf'] ?? null ) && ! is_array( $old['acf'] ?? null ) ) {
			return array();
		}
		$previous = is_array( $old['acf'] ?? null ) ? $old['acf'] : array();
		$values   = is_array( $input['acf'] ?? null ) ? $input['acf'] : array();
		unset( $input['acf'] );
		if ( $widget && self::available() ) {
			$fields = self::definitions( $widget->id_base );
			$values = array_intersect_key( $values, $fields );
			foreach ( $values as $key => $value ) {
				if ( function_exists( 'acf_validate_value' ) && ! acf_validate_value( $value, $fields[ $key ], "acf[$key]" ) ) {
					/* translators: %s is an Advanced Custom Fields label. */
					throw new \InvalidArgumentException( sprintf( __( 'Check the custom field “%s”.', 'siteorigin-panels' ), wp_strip_all_tags( $fields[ $key ]['label'] ?? $key ) ) );
				}
			}
		}
		return array( 'acf' => self::values( $values + $previous ) );
	}

	public function acf_override_instance( $instance, $widget, $old_widget, $the_widget ) {
		if ( ! is_array( $instance ) || ! is_array( $widget ) || ! isset( $widget['panels_info'] ) ) {
			return $instance;
		}
		unset( $instance['_acf_fields'] );
		return self::take( $the_widget, $widget, (array) $old_widget ) + $instance;
	}
}
