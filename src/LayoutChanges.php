<?php
namespace SiteOrigin\Panels;

/**
 * Compare widget descriptors independently of their cell positions. A match
 * consumes its original once. Preserve the actual stored values for untouched
 * widgets, including extension metadata that is invisible to a client.
 */
final class LayoutChanges {
	const PLACEMENT = array( 'grid', 'cell', 'id', 'cell_index' );
	const EMULATOR  = array( 'so_sidebar_emulator_id', 'option_name' );

	private static function ordered( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			ksort( $value );
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::ordered( $child );
			}
		}
		return $value;
	}

	private static function fingerprint( array $widget ): string {
		$body                = array_diff_key( Widgets::values( $widget ), array_flip( self::EMULATOR ) );
		$meta                = array_diff_key( Layout::info( $widget ), array_flip( self::PLACEMENT ) );
		$body['panels_info'] = $meta;
		return hash( 'sha256', serialize( self::ordered( $body ) ) );
	}

	public static function preserve( array $next, array $old, array &$kept ): array {
		$pool = array();
		foreach ( $old as $index => $member ) {
			if ( is_array( $member ) && Layout::info( $member ) ) {
				$pool[ self::fingerprint( $member ) ][] = $index;
			}
		}
		$kept = array();
		foreach ( $next as $key => $candidate ) {
			$hash = self::fingerprint( $candidate );
			if ( empty( $pool[ $hash ] ) ) {
				continue;
			}
			$picked = array_shift( $pool[ $hash ] );
			$saved  = $old[ $picked ];
			$meta   = Layout::info( $candidate );
			$target = isset( $saved['panels_info'] ) ? 'panels_info' : 'info';
			foreach ( array( 'grid', 'cell', 'id' ) as $part ) {
				if ( isset( $meta[ $part ] ) && is_scalar( $meta[ $part ] ) ) {
					$saved[ $target ][ $part ] = is_string( $meta[ $part ] ) ? wp_kses_post( $meta[ $part ] ) : $meta[ $part ];
				}
			}
			$next[ $key ] = $saved;
			$kept[ $key ] = $saved;
		}
		return $next;
	}

	public static function prepare( array $input, array $old, $post, string $storage, array &$kept, $report = null ): array {
		$input = BeforeWrite::detach( $input );
		unset( $input['sanitize_signature'] );
		if ( is_array( $input['widgets'] ?? null ) ) {
			foreach ( $input['widgets'] as $i => $widget ) {
				if ( $widget instanceof \stdClass ) {
					$input['widgets'][ $i ] = (array) $widget;
				}
			}
		}
		if ( ! $input || $input === array( 'widgets' => array() ) ) {
			$input = Layout::emptyLayout();
		}
		if ( $storage === 'block' ) {
			$input = apply_filters( 'siteorigin_panels_ai_block_layout_pre_save', $input );
		}
		$data = Layout::forWrite( $input, $old );
		if ( ! $data ) {
			throw new \InvalidArgumentException( __( 'A layout requires grids and grid_cells with a valid row and cell for each widget.', 'siteorigin-panels' ) );
		}
		$data['widgets'] = self::preserve( $data['widgets'], (array) ( $old['widgets'] ?? array() ), $kept );
		if ( $report ) {
			$report->next();
			$report->start( $data );
		}
		$data = Widgets::prepare( $data, $old, true, 0, $kept, $report );
		if ( $storage === 'meta' ) {
			if ( siteorigin_panels_setting( 'sidebars-emulator' ) ) {
				$data['widgets'] = Sidebars::single()->generate_sidebar_widget_ids( $data['widgets'], $post->ID );
				foreach ( $kept as $key => $value ) {
					$kept[ $key ] = $data['widgets'][ $key ];
				}
			}
		}
		$data = StyleFields::forSave( $data, true, $report );
		if ( $storage === 'meta' ) {
			$filtered = BeforeWrite::detach( apply_filters( 'siteorigin_panels_data_pre_save', $data, $post, $post->ID ) );
			if ( $filtered !== $data ) {
				$filtered = StyleFields::single()->remove_invalid_styles( $filtered );
				$data     = Widgets::prepare( $filtered, $data, true, 0, $kept );
			}
		}
		if ( ! Layout::validate( $data, true ) ) {
			throw new \InvalidArgumentException( __( 'The updated layout cannot be loaded.', 'siteorigin-panels' ) );
		}
		return BeforeWrite::detach( $data );
	}
}
