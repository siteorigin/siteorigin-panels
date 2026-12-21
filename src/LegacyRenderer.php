<?php
namespace SiteOrigin\Panels;

/** Float layouts keep the same element identifiers, including when the source order is reversed. */
class LegacyRenderer extends Renderer {
	public static function single() {
		static $legacy;
		if ( ! $legacy ) {
			$legacy = new self();
			$legacy->shareOutput( Renderer::single() );
		}
		return $legacy;
	}

	protected function modify_row_cells( $cells, $row ) {
		$style   = (array) ( $row['style'] ?? array() );
		$reverse = CssMode::current() === 'legacy' ? ( $style['collapse_order'] ?? '' ) === 'right-top' : Grid::reverse( $style );
		return $reverse ? array_reverse( $cells, true ) : $cells;
	}
}
