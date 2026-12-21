<?php
namespace SiteOrigin\Panels;

/** Notify observers with a detached value after the last change to the payload. */
final class BeforeWrite {
	public static function run( $panels_data, $post_id, $storage, $block_index ) {
		$copy     = self::detach( $panels_data );
		$decision = apply_filters( 'siteorigin_panels_layout_update_pre_write', true, $copy, (int) $post_id, $storage, $block_index );
		if ( $decision === false ) {
			$decision = new \WP_Error( 'siteorigin_panels_layout_update_aborted', __( 'The layout update was stopped before it was saved.', 'siteorigin-panels' ) );
		}
		if ( is_wp_error( $decision ) ) {
			throw new WriteAborted( $decision );
		}
	}

	public static function assert_supported_values( $panels_data ) {
		self::detach( $panels_data );
	}

	public static function detach( $value ) {
		return LayoutValues::copy( $value, false );
	}
}
