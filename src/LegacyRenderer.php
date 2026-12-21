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
		return Grid::reverse( (array) ( $row['style'] ?? array() ) ) ? array_reverse( $cells, true ) : $cells;
	}
}
