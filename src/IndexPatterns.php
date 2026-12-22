<?php
namespace SiteOrigin\Panels;

/**
 * Read the published content of synced patterns for excerpts and indexers.
 * Keep the editor's actual document (and its references) out of this view.
 */
final class IndexPatterns {
	const MAX_REFERENCES = 256;
	const MAX_BYTES      = 16777216;

	private $remaining = self::MAX_BYTES;
	private $visits    = 0;
	private $found     = false;
	private $identify  = false;
	private $inspect   = false;
	private $withheld  = false;

	/** A hidden Group can contain the only reference to a Layout. Inspect
	 * published patterns for ownership without returning any of their text. */
	public static function hasLayout( string $body ): bool {
		if ( Sources::hasLayout( $body ) ) {
			return true;
		}
		if ( ! preg_match( '~<!--\s+wp:(?:core/)?block\s~', $body ) ) {
			return false;
		}
		$reader           = new self();
		$reader->identify = true;
		$reader->read( $body, array(), 0 );
		return $reader->found;
	}

	/** A social preview is shared. Do not let it run an automatic excerpt
	 * through a visitor-specific block or a protected pattern reference. */
	public static function conditional( string $body ): bool {
		if ( ! Sources::hasBlocks( $body ) ) {
			return Audience::text( $body ) !== $body;
		}
		$reader          = new self();
		$reader->inspect = true;
		$reader->read( $body, array(), 0 );
		return $reader->withheld;
	}

	/** A null result leaves a provider's own reading of an unrelated post intact. */
	public static function layouts( string $body ) {
		if ( ! Sources::hasLayout( $body ) && ! preg_match( '~<!--\s+wp:(?:core/)?block\s~', $body ) ) {
			return null;
		}
		$reader = new self();
		$blocks = $reader->read( $body, array(), 0 );
		return $reader->found ? $blocks : null;
	}

	private function read( string $source, array $path, int $depth ): array {
		if ( $this->inspect && Audience::text( $source ) !== $source ) {
			$this->withheld = true;
			return array();
		}
		$this->found = $this->found || Sources::hasLayout( $source );
		if ( $this->identify && $this->found ) {
			return array();
		}
		return $this->expand( parse_blocks( $source ), $path, $depth );
	}

	/** A parent block reserves one slot for each child, including omitted children. */
	private static function slot( array $children = array(), array $overrides = array() ): array {
		return array(
			'blockName'    => null,
			'attrs'        => array(),
			'innerHTML'    => '',
			'innerContent' => array_fill( 0, count( $children ), null ),
			'innerBlocks'  => $children,
			'soOverrides'  => $overrides,
		);
	}

	private function expand( array $blocks, array $path, int $depth ): array {
		foreach ( $blocks as $index => $block ) {
			if ( $this->identify && $this->found ) {
				break;
			}
			$name       = $block['blockName'] ?? null;
			$restricted = Audience::blockRestricted( $block['attrs'] ?? null );
			if ( $this->inspect && ( $this->withheld || $depth >= Layout::MAX_DEPTH || $restricted || Audience::contains( $block['attrs'] ?? array() ) ) ) {
				$this->withheld = true;
				break;
			}
			// A group rule covers every descendant, including native text and media.
			if ( $depth >= Layout::MAX_DEPTH || ( ! $this->identify && $restricted ) ) {
				$blocks[ $index ] = self::slot();
			} elseif ( $name === 'core/block' ) {
				$blocks[ $index ] = $this->reference( (array) ( $block['attrs'] ?? array() ), $path, $depth );
			} elseif ( $name !== Editor::BLOCK && ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = $this->expand( $block['innerBlocks'], $path, $depth + 1 );
			}
		}
		return $blocks;
	}

	private function reference( array $attributes, array $path, int $depth ): array {
		$id = $attributes['ref'] ?? null;
		if ( ! is_int( $id ) || $id <= 0 || isset( $path[ $id ] ) || ++$this->visits > self::MAX_REFERENCES || $depth + 1 >= Layout::MAX_DEPTH ) {
			$this->withheld = true;
			return self::slot();
		}
		$pattern = get_post( $id );
		if ( ! $pattern || $pattern->post_type !== 'wp_block' || $pattern->post_status !== 'publish' ||
			$pattern->post_password !== '' || ( ! $this->identify && Audience::document( $id ) ) ) {
			$this->withheld = true;
			return self::slot();
		}
		$length = strlen( $pattern->post_content );
		if ( $length > $this->remaining ) {
			$this->withheld = true;
			return self::slot();
		}
		// A repeat in a different branch is an intentional second instance.
		$this->remaining -= $length;
		$path[ $id ]      = true;
		$values           = $attributes['content'] ?? $attributes['overrides'] ?? array();
		return self::slot( $this->read( $pattern->post_content, $path, $depth + 1 ), is_array( $values ) ? $values : array() );
	}

	/**
	 * Let core replace named text, links and images. Use only pattern bindings
	 * on a static leaf, never arbitrary data sources or dynamic siblings.
	 */
	public static function bind( array $block, array $overrides ): array {
		$metadata = $block['attrs']['metadata'] ?? array();
		$name     = $metadata['name'] ?? null;
		$type     = $block['blockName'] ?? '';
		if ( ! is_string( $name ) || $name === '' || ! is_array( $overrides[ $name ] ?? null ) ||
			! is_array( $metadata['bindings'] ?? null ) || ! empty( $block['innerBlocks'] ) ||
			! in_array( $type, array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/button', 'core/image' ), true ) ||
			! function_exists( 'get_block_bindings_source' ) || ! get_block_bindings_source( 'core/pattern-overrides' ) ) {
			return $block;
		}
		$fields   = $overrides[ $name ];
		$fields   = is_array( $fields['values'] ?? null ) ? $fields['values'] : $fields;
		$bindings = array();
		$values   = array();
		foreach ( $fields as $key => $value ) {
			$binding = $metadata['bindings'][ $key ] ?? $metadata['bindings']['__default'] ?? null;
			if ( ( $binding['source'] ?? '' ) === 'core/pattern-overrides' && is_string( $key ) && is_scalar( $value ) ) {
				$bindings[ $key ] = array( 'source' => 'core/pattern-overrides' );
				$values[ $key ]   = $value;
			}
		}
		if ( $bindings ) {
			$input                                  = $block;
			$input['attrs']['metadata']['bindings'] = $bindings;
			$leaf                                   = new \WP_Block( $input, array( 'pattern/overrides' => array( $name => $values ) ) );
			$html                                   = $leaf->render( array( 'dynamic' => false ) );
			$block['innerContent']                  = array( $html );
			$block['innerHTML']                     = $html;
		}
		return $block;
	}
}
