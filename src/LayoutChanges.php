<?php
namespace SiteOrigin\Panels;

/**
 * Apply the layout-update ability to one document. Keep a detached baseline
 * through provider callbacks, then check which widgets survived unchanged.
 */
final class LayoutChanges {
	public static function preserve( array $next, array $old, array &$kept, array $objects = array() ): array {
		$matched = WidgetSnapshots::match( $next, $old, $objects );
		$kept    = WidgetSnapshots::restore( $next, $old, $matched );
		return array_replace( $next, BeforeWrite::detach( $kept ) );
	}

	public static function prepare( array $input, array $old, $post, string $storage, array &$kept, $report = null, array $objects = array() ): array {
		$input = BeforeWrite::detach( $input );
		WidgetSnapshots::assert_walkable( $old );
		unset( $input['sanitize_signature'] );
		if ( is_array( $input['widgets'] ?? null ) ) {
			foreach ( $input['widgets'] as $i => $widget ) {
				if ( $widget instanceof \stdClass ) {
					$objects[]              = $i;
					$input['widgets'][ $i ] = (array) $widget;
				}
			}
		}
		if ( ! $input || $input === array( 'widgets' => array() ) ) {
			$input = Layout::emptyLayout();
		}
		$baseline = (array) ( $old['widgets'] ?? array() );
		if ( $storage === 'block' ) {
			$filtered = apply_filters( 'siteorigin_panels_ai_block_layout_pre_save', BeforeWrite::detach( $input ) );
			if ( is_array( $filtered ) ) {
				if ( ! WidgetSnapshots::same( $input, $filtered ) ) {
					// A replacement has no trustworthy correspondence to the original input.
					$baseline = array();
				}
				$input = BeforeWrite::detach( $filtered );
			}
		}
		$data = $storage === 'block' ? AbilityBlock::validate( $input, $old ) : Layout::forWrite( $input, $old );
		if ( ! $data ) {
			throw new \InvalidArgumentException( __( 'A layout requires grids and grid_cells with a valid row and cell for each widget.', 'siteorigin-panels' ) );
		}
		$data['widgets'] = self::preserve( $data['widgets'], $baseline, $kept, $objects );
		if ( $report ) {
			$report->next();
			$report->start( $data );
		}
		$data      = Widgets::prepare( $data, $old, true, 0, $kept, $report );
		$generated = array();
		if ( $storage === 'meta' && siteorigin_panels_setting( 'sidebars-emulator' ) ) {
			$data['widgets'] = Sidebars::single()->generate_sidebar_widget_ids( $data['widgets'], $post->ID );
			foreach ( $kept as $key => $value ) {
				$generated[ $key ] = WidgetSnapshots::emulator_values( $data['widgets'][ $key ] );
			}
		}
		$data = StyleFields::forSave( $data, true, $report );
		if ( $storage === 'meta' ) {
			$filtered = apply_filters( 'siteorigin_panels_data_pre_save', BeforeWrite::detach( $data ), $post, $post->ID );
			$data     = StyleFields::single()->remove_invalid_styles( BeforeWrite::detach( $filtered ) );
		}
		if ( ! Layout::forWrite( $data, $old ) ) {
			throw new \InvalidArgumentException( __( 'The updated layout cannot be loaded.', 'siteorigin-panels' ) );
		}
		$data['widgets'] = WidgetSnapshots::floor( $data['widgets'] ?? array(), $kept, $generated, $retained );
		$kept            = array_intersect_key( $data['widgets'], array_flip( $retained ) );
		if ( $report ) {
			$report->snapshot( $data );
		}
		return BeforeWrite::detach( $data );
	}
}
