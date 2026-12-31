<?php
namespace SiteOrigin\Panels;

/**
 * Follow the order WordPress presents to the theme, including literal HTML
 * on both sides of a nested block. Only freshly generated copies can change.
 */
final class UnwindLinks {
	private $fresh = array();
	private $index = 0;
	private $first = true;

	public function layout( bool $generated ) {
		$this->fresh[] = $generated;
	}

	/** An ability can also replace a single top-level block in a mixed post. */
	public function apply( array $blocks, $selected = null ): array {
		foreach ( $blocks as $key => $block ) {
			if ( $key === $selected && Editor::BLOCK === ( $block['blockName'] ?? '' ) ) {
				$this->fresh[ $this->index ] = true;
			}
			$blocks[ $key ] = $this->visit( $block );
		}
		return $blocks;
	}

	private function visit( array $block ): array {
		$name = $block['blockName'] ?? '';
		if ( Editor::BLOCK === $name ) {
			$replace = $this->fresh[ $this->index++ ] ?? false;
			$html    = $block['innerHTML'] ?? '';
			if ( $this->first && false !== stripos( $html, '<img' ) ) {
				$this->first = false;
				if ( $replace ) {
					$html                             = Unwind::label( $html );
					$block['innerHTML']               = $html;
					$block['innerContent']            = array( $html );
					$block['attrs']['contentPreview'] = $html;
				}
			}
			return $block;
		}

		// The Bundle can still be active when Page Builder is disabled.
		// Its own rendered widgets may defer their images in this template.
		if ( 0 === strpos( $name, 'sowb/' ) && empty( $block['innerBlocks'] ) ) {
			return $block;
		}
		$child = 0;
		foreach ( $block['innerContent'] ?? array() as $piece ) {
			if ( null === $piece ) {
				if ( isset( $block['innerBlocks'][ $child ] ) ) {
					$block['innerBlocks'][ $child ] = $this->visit( $block['innerBlocks'][ $child ] );
				}
				++$child;
				continue;
			}
			$break = strrpos( $piece, '<!--nextpage-->' );
			if ( false !== $break ) {
				$this->first = true;
				$piece       = substr( $piece, $break + strlen( '<!--nextpage-->' ) );
			}
			if ( $this->first && false !== stripos( $piece, '<img' ) ) {
				$this->first = false;
			}
		}
		return $block;
	}
}
