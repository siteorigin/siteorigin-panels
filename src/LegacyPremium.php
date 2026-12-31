<?php
namespace SiteOrigin\Panels;

/**
 * Premium 1 rebuilds its whole document from the controls installed today.
 * Protect data belonging to absent add-ons when Page Builder is updated first.
 * Leave the original handler in charge of validation, clear values and events.
 */
final class LegacyPremium {
	const META = 'siteorigin_premium_meta';
	private $frame;
	private $fields;
	private $id;
	private $target;
	private $secondary;
	private $site;
	private $user;

	public static function attach( $widget ) {
		if ( ! is_object( $widget ) || 'SiteOrigin_Premium_Metabox' !== get_class( $widget )
			|| ! defined( 'SITEORIGIN_PREMIUM_VERSION' ) || version_compare( SITEORIGIN_PREMIUM_VERSION, '2.0.0-dev', '>=' ) ) {
			return;
		}
		add_action(
			'save_post',
			static function ( $id ) use ( $widget ) {
				if ( ! empty( $_POST['widget-siteorigin-premium'][1] ) && 10 === has_action( 'save_post', array( $widget, 'metabox_save' ) ) ) {
					new self( $id );
				}
			},
			9
		);
	}

	private function __construct( $id ) {
		$submitted = $_POST['post_ID'] ?? '';
		if ( ! $id || ( ! is_int( $submitted ) && ! is_string( $submitted ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $submitted )
			|| ! is_array( $_POST['widget-siteorigin-premium'][1] ) ) {
			return;
		}
		$nonce = $_POST['_siteorigin_premium_metabox_save_nonce'] ?? null;
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), 'siteorigin_premium_metabox_save' )
			|| ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		// Core routes a revision's update_post_meta() to the parent. The
		// second save can run after the original save_post has finished.
		$parent          = wp_is_post_revision( $id );
		$this->id        = (int) $id;
		$this->target    = $parent ? (int) $parent : $this->id;
		$this->secondary = $parent || (string) $id !== (string) $submitted || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE );
		$this->site      = get_current_blog_id();
		$this->user      = get_current_user_id();
		$this->frame     = $GLOBALS['wp_current_filter'];
		add_filter( 'siteorigin_premium_metabox_form_options', array( $this, 'schema' ), PHP_INT_MAX );
		add_filter( 'update_post_metadata', array( $this, 'preserve' ), PHP_INT_MAX, 5 );
		add_action( 'save_post', array( $this, 'finish' ), 11 );
	}

	/** Ignore writes from nested callbacks, including another save on the same site. */
	private function direct(): bool {
		return $this->frame && array_merge( $this->frame, array( current_filter() ) ) === $GLOBALS['wp_current_filter'];
	}

	private function active(): bool {
		return $this->site === get_current_blog_id() && $this->user === get_current_user_id();
	}

	public function schema( $fields ) {
		if ( $this->direct() && is_array( $fields ) ) {
			$this->fields = $fields;
			// An empty General section is a placeholder omitted from the final form.
			if ( empty( $fields['general']['fields'] ) ) {
				unset( $this->fields['general'] );
			}
		}
		return $fields;
	}

	public function finish( $id ) {
		if ( $this->id === (int) $id && $this->frame === $GLOBALS['wp_current_filter'] ) {
			$this->frame  = null;
			$this->fields = null;
			remove_filter( 'siteorigin_premium_metabox_form_options', array( $this, 'schema' ), PHP_INT_MAX );
			remove_filter( 'update_post_metadata', array( $this, 'preserve' ), PHP_INT_MAX );
			remove_action( 'save_post', array( $this, 'finish' ), 11 );
		}
	}

	public function preserve( $result, $id, $key, $value, $previous ) {
		if ( self::META !== $key || $this->target !== (int) $id || ! is_array( $this->fields ) || ! $this->direct() ) {
			return $result;
		}
		$fields       = $this->fields;
		$this->fields = null;
		if ( null !== $result || '' !== $previous || ! is_array( $value ) ) {
			return $result;
		}
		if ( $this->secondary || ! $this->active() ) {
			return false;
		}
		// Respect short circuits and conditional updates. A custom metadata
		// sanitizer must never receive a second pass over the same document.
		if ( has_filter( 'sanitize_post_meta_' . self::META )
			|| has_filter( 'sanitize_post_meta_' . self::META . '_for_' . get_post_type( $id ) ) ) {
			return $result;
		}
		$rows = get_post_meta( $id, self::META );
		if ( ! $this->active() || ! current_user_can( 'edit_post', $id ) || ! $this->active() ) {
			return false;
		}
		if ( ! is_array( $rows ) || count( $rows ) !== 1 || ! is_array( $rows[0] ?? null ) || ! $rows[0] ) {
			return $result;
		}
		$next = self::restore( $value, $rows[0], $fields );
		if ( $next === $value ) {
			return $result;
		}
		$escaped = LayoutValues::forMetadata( $next );
		if ( ! is_array( $escaped ) ) {
			Admin::notice( __( 'Premium settings could not be saved safely. The existing settings were kept.', 'siteorigin-panels' ) );
			return false;
		}
		// One write, conditional on the exact record we just read. No later
		// repair pass can overwrite a newer value saved by another callback.
		return update_post_meta( $id, self::META, $escaped, $rows[0] );
	}

	private static function restore( array $next, array $stored, array $fields, $section = '', $depth = 0 ): array {
		if ( $depth >= 24 ) {
			return $next;
		}
		foreach ( $stored as $key => $value ) {
			if ( ! is_string( $key ) || in_array( $key, array( 'so_field_container_state', '_sow_form_id', '_sow_form_timestamp' ), true ) ) {
				continue;
			}
			if ( 'toggle_visibility' === $section && isset( $fields['action'] )
				&& in_array( $key, array( 'status', 'toggle_user_roles_data', 'toggle_scheduling_data' ), true ) ) {
				continue;
			}
			if ( substr( $key, -5 ) === '_unit' && 'measurement' === ( $fields[ substr( $key, 0, -5 ) ]['type'] ?? '' ) ) {
				continue;
			}
			if ( ! array_key_exists( $key, $fields ) ) {
				if ( ! array_key_exists( $key, $next ) ) {
					$next[ $key ] = $value;
				}
				continue;
			}
			$field = $fields[ $key ];
			if ( 'section' === ( $field['type'] ?? '' ) && is_array( $field['fields'] ?? null )
				&& is_array( $value ) && is_array( $next[ $key ] ?? null ) ) {
				$next[ $key ] = self::restore( $next[ $key ], $value, $field['fields'], $key, $depth + 1 );
			}
		}
		return $next;
	}
}
