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
		$id = Layout::info( $row )['widget_id'] ?? null;
		return is_string( $id ) || is_int( $id ) ? (string) $id : '';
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
