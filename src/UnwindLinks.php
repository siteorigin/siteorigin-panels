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
	private $format;

	public function __construct( string $format = 'image' ) {
		$this->format = $format;
	}

	public function layout( bool $generated ) {
		$this->fresh[] = $generated;
	}

	public static function single( array $block, int $id ): array {
		$format = Unwind::copyFormat( $id );
		return $format ? ( new self( $format ) )->apply( array( $block ), 0 )[0] : $block;
	}

	public static function serialize( array $block, int $id ): string {
		$body = ThemeGalleries::protect( serialize_block( self::single( $block, $id ) ) );
		return 'video' === Unwind::copyFormat( $id ) ? ThemeVideo::settings( $body ) : $body;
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
			if ( 'video' === $this->format || ( $this->first && false !== stripos( $html, '<img' ) ) ) {
				$this->first = false;
				if ( $replace ) {
					$html                             = Unwind::copy( $html, $this->format );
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
			if ( 'video' === $this->format ) {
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
