<?php
namespace SiteOrigin\Panels;

/** Prepare a fresh library copy before the browser can reorder numeric object keys. */
final class EditorCopy {
	public static function layout( $source, int $depth = 0 ) {
		if ( $depth > Layout::MAX_DEPTH ) {
			return null;
		}
		$data = Layout::validate( $source, true );
		if ( ! $data ) {
			return null;
		}
		$data['grids'] = Layout::displayRows( $data['grids'] );
		$indexes       = array();
		foreach ( $data['grids'] as $key => $row ) {
			$indexes[ $key ] = count( $indexes );
		}
		$data['grids'] = array_values( $data['grids'] );
		$cells         = array();
		foreach ( $data['grid_cells'] as $cell ) {
			$cell['grid'] = $indexes[ $cell['grid'] ];
			$cells[]      = $cell;
		}
		$data['grid_cells'] = $cells;
		$widgets            = array();
		foreach ( $data['widgets'] as $widget ) {
			$info                    = Layout::info( $widget );
			$slot                    = isset( $widget['panels_info'] ) ? 'panels_info' : 'info';
			$widget[ $slot ]['grid'] = $indexes[ $info['grid'] ];
			if ( Layout::widgetClass( $info['class'] ) === 'SiteOrigin_Panels_Widgets_Layout' && array_key_exists( 'panels_data', $widget ) ) {
				$child = self::layout( Layout::nested( $widget['panels_data'] ), $depth + 1 );
				if ( ! $child ) {
					return null;
				}
				$widget['panels_data'] = $child;
			}
			$widgets[] = $widget;
		}
		$data['widgets'] = $widgets;
		return $data;
	}
}
