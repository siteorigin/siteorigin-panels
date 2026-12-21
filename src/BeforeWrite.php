<?php
namespace SiteOrigin\Panels;

/** Notify observers with a detached value after the last change to the payload. */
final class BeforeWrite {
	public static function run( $panels_data, $post_id, $storage, $block_index ) {
		$copy     = self::detach( $panels_data );
		$decision = apply_filters( 'siteorigin_panels_layout_update_pre_write', true, $copy, (int) $post_id, $storage, $block_index );
		if ( $decision === false ) {
			$decision = new \WP_Error( 'siteorigin_panels_layout_update_aborted', __( 'A site extension stopped this layout update.', 'siteorigin-panels' ) );
		}
		if ( is_wp_error( $decision ) ) {
			throw new WriteAborted( $decision );
		}
	}

	public static function assert_supported_values( $panels_data ) {
		self::detach( $panels_data );
	}

	public static function detach( $value, int $depth = 0 ) {
		$object = is_object( $value );
		if ( $depth > 96 || is_resource( $value ) || ( $object && get_class( $value ) !== 'stdClass' ) ) {
			throw new WriteAborted(
				new \WP_Error(
					'siteorigin_panels_layout_update_unsupported_value',
					__( 'This layout contains a value that cannot be stored.', 'siteorigin-panels' )
				)
			);
		}
		if ( ! is_array( $value ) && ! $object ) {
			return $value;
		}
		$duplicate = array();
		foreach ( $value as $key => $member ) {
			$duplicate[ $key ] = self::detach( $member, $depth + 1 );
		}
		return $object ? (object) $duplicate : $duplicate;
	}
}
