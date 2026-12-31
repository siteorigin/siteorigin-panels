<?php
namespace SiteOrigin\Panels;

/** A single post whose selectors WordPress can resolve at the end of an import. */
final class ImportUpdate {
	private $context;
	private $original;
	private $body;
	private $targets;
	private $links;

	public function __construct( \WP_Post $post, $body, array $files, $links = null ) {
		$this->context  = new EditContext();
		$this->original = get_object_vars( $post );
		$this->body     = $body;
		$this->targets  = $files;
		$this->links    = $links;
	}

	/** A null body leaves a Classic page's independently authored copy intact. */
	public function content() {
		return $this->body;
	}

	/**
	 * Core can escape plain attribute values before wp_insert_post_data.
	 * BlockInputs::repair will compare them with the submission there. Permit
	 * exactly this form of the Layout fields, leaving adjacent bytes protected.
	 */
	public function matchesEscaped( string $filtered ): bool {
		if ( ! $this->body || false === strpos( $filtered, '\u0026amp;' ) ||
			! has_filter( 'content_save_pre', 'wp_filter_post_kses' ) || ! Sources::hasLayout( $this->body ) ) {
			return false;
		}
		try {
			$original = parse_blocks( $this->body );
			return $filtered === BlockSpans::rewrite( $this->body, $original, self::escaped( $original ) );
		} catch ( \InvalidArgumentException $error ) {
			return false;
		}
	}

	private static function escaped( array $blocks ): array {
		foreach ( $blocks as $index => $block ) {
			if ( Editor::BLOCK === ( $block['blockName'] ?? null ) && is_array( $block['attrs']['panelsData'] ?? null ) ) {
				array_walk_recursive(
					$blocks[ $index ]['attrs']['panelsData'],
					static function ( &$value ) {
						if ( is_string( $value ) && false !== strpos( $value, '&' ) && false === strpbrk( $value, '<>' ) ) {
							$value = preg_replace( '/&(?!(?:[a-z][a-z0-9]*|#(?:[0-9]+|x[0-9a-f]+));)/i', '&amp;', $value );
						}
					}
				);
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::escaped( $block['innerBlocks'] );
			}
		}
		return $blocks;
	}

	public function matches( int $id ): bool {
		if ( ! $this->context->current() || ! current_user_can( 'import' ) || ! current_user_can( 'edit_post', $id ) ||
			EditContext::lockError( $id ) || metadata_exists( 'post', $id, LayoutImport::BACKUP ) ) {
			return false;
		}
		$post = get_post( $id );
		return $post && $this->original === get_object_vars( $post ) && $this->context->current();
	}

	public static function attachment( int $id ) {
		$file = get_post( $id );
		return $file && 'attachment' === $file->post_type && ! in_array( $file->post_status, array( 'trash', 'auto-draft' ), true ) &&
			current_user_can( 'read_post', $id ) ? $file : null;
	}

	/** Run after save filters, while we can still decline the outer write. */
	public function readable(): bool {
		foreach ( $this->targets as $key => $id ) {
			if ( ! $this->context->current() ) {
				return false;
			}
			$readable = is_string( $key ) ? $this->links && $this->links->valid( $key, $id ) : self::attachment( $id );
			if ( ! $readable ) {
				return false;
			}
		}
		return $this->context->current();
	}
}
