<?php
namespace SiteOrigin\Panels;

/**
 * WP_Widget::update needs the instance previously saved for this widget.
 * Its index can change when a row moves. An ambiguous ID cannot identify it.
 */
final class WidgetHistory {
	private $rows;
	private $ids = array();

	public function __construct( array $rows ) {
		$this->rows = $rows;
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = self::key( $row );
			if ( $key !== '' ) {
				$this->ids[ $key ] = array_key_exists( $key, $this->ids ) ? null : $i;
			}
		}
	}

	private static function key( array $row ): string {
		$info = Layout::info( $row );
		$id   = $info['widget_id'] ?? null;
		if ( is_int( $id ) || ( is_string( $id ) && $id !== '' ) ) {
			return 'widget:' . $id;
		}
		// Some early nested builders only have a builder ID. They can move
		// when a structural edit converts the outer map into a list.
		$builder = $row['builder_id'] ?? null;
		if ( ( $info['class'] ?? '' ) === 'SiteOrigin_Panels_Widgets_Layout' && is_string( $builder ) && $builder !== '' ) {
			return 'layout:' . $builder;
		}
		return '';
	}

	public function previous( $index, array $current ): array {
		$key   = self::key( $current );
		$found = $key === '' ? $index : ( $this->ids[ $key ] ?? null );
		if ( $found === null || ! is_array( $this->rows[ $found ] ?? null ) ) {
			return array();
		}
		$previous = $this->rows[ $found ];
		if ( $key === '' && self::key( $previous ) !== '' ) {
			return array();
		}
		$before = Layout::widgetClass( Layout::info( $previous )['class'] ?? null );
		$after  = Layout::widgetClass( Layout::info( $current )['class'] ?? null );
		return $before !== '' && $before === $after ? $previous : array();
	}
}
