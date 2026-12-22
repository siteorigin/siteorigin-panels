<?php
namespace SiteOrigin\Panels;

/**
 * Core reserializes templates and registered patterns while applying block
 * hooks. Keep the source available only as hints for the response it produced.
 */
final class TemplateSource {
	private $patterns  = array();
	private $remaining = 256;

	/** Resolve the active theme's own entity. The request never supplies a file path. */
	public static function read( array $item, string $type ): string {
		if ( ! in_array( $type, array( 'wp_template', 'wp_template_part' ), true ) ) {
			return '';
		}
		$id     = $item['wp_id'] ?? null;
		$source = null;
		if ( in_array( $id, array( null, 0, '0' ), true ) ) {
			$key    = $item['id'] ?? null;
			$prefix = get_stylesheet() . '//';
			if ( ! is_string( $key ) || strpos( $key, $prefix ) !== 0 || ! current_user_can( 'edit_theme_options' ) ) {
				return '';
			}
			$slug = substr( $key, strlen( $prefix ) );
			if ( $slug === '' || validate_file( $slug ) || trim( $slug, '/' ) !== $slug ||
				strpos( $slug, '//' ) !== false || strpos( $slug, '\\' ) !== false || strpos( $slug, "\0" ) !== false ) {
				return '';
			}
			// Template parts are temporarily wrapped in a parent block by core.
			// The hook's context retains the original document before that pass.
			$capture = static function ( $types, $position, $anchor, $entity ) use ( $key, $type, &$source ) {
				if ( $source === null && $entity instanceof \WP_Block_Template && $entity->id === $key && $entity->type === $type && $entity->source === 'theme' ) {
					$source = $entity->content;
				}
				return $types;
			};
			add_filter( 'hooked_block_types', $capture, 0, 4 );
			try {
				// A projection of content.raw may omit wp_id for a saved entity.
				$template = $id === null ? get_block_template( $key, $type ) : get_block_file_template( $key, $type );
			} finally {
				remove_filter( 'hooked_block_types', $capture, 0 );
			}
			if ( ! $template instanceof \WP_Block_Template || $template->id !== $key || $template->type !== $type ) {
				return '';
			}
			$id = $template->wp_id ?? 0;
			if ( ! $id && $template->source === 'theme' && ( $item['source'] ?? 'theme' ) === 'theme' ) {
				$source = $source ?? $template->content;
				return is_string( $source ) ? $source : '';
			}
		}
		$id   = Layout::positiveInt( $id );
		$post = $id ? get_post( $id ) : null;
		return $post && $post->post_type === $type && current_user_can( 'edit_post', $id ) ? $post->post_content : '';
	}

	/**
	 * Registry entries have already been loaded by the REST controller. Read
	 * the registered markup before block hooks without including a theme file.
	 */
	private function pattern( string $slug ): string {
		if ( isset( $this->patterns[ $slug ] ) ) {
			return $this->patterns[ $slug ];
		}
		$raw     = null;
		$capture = static function ( $types, $position, $anchor, $context ) use ( &$raw, $slug ) {
			if ( $raw === null && is_array( $context ) && ( $context['name'] ?? null ) === $slug && is_string( $context['content'] ?? null ) ) {
				$raw = $context['content'];
			}
			return $types;
		};
		add_filter( 'hooked_block_types', $capture, 0, 4 );
		try {
			$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
		} finally {
			remove_filter( 'hooked_block_types', $capture, 0 );
		}
		$raw                     = $raw ?? ( $pattern['content'] ?? '' );
		$this->patterns[ $slug ] = is_string( $raw ) ? $raw : '';
		return $this->patterns[ $slug ];
	}

	/** Bound extra work by the size of the core response. Never give partial hints. */
	public function expand( string $source, int $bytes ): string {
		$output = '';
		$limit  = max( 1048576, 2 * $bytes );
		return $this->collect( $source, array(), $output, $limit ) ? $output : '';
	}

	/** Match the order of expanded pattern references without normalizing any JSON. */
	private function collect( string $source, array $ancestors, string &$output, int $limit ): bool {
		$parser           = new \WP_Block_Parser();
		$parser->document = $source;
		$parser->offset   = 0;
		$cursor           = 0;
		while ( $parser->offset < strlen( $source ) ) {
			list( $token, $name, $attributes, $offset, $length ) = $parser->next_token();
			if ( $token === 'no-more-tokens' || $length <= 0 ) {
				break;
			}
			$parser->offset = $offset + $length;
			if ( $name !== 'core/pattern' || $token !== 'void-block' || ! is_string( $attributes['slug'] ?? null ) ) {
				continue;
			}
			$slug = $attributes['slug'];
			if ( $slug === '' || isset( $ancestors[ $slug ] ) || count( $ancestors ) >= Layout::MAX_DEPTH || --$this->remaining < 0 || strlen( $output ) + $offset - $cursor > $limit ) {
				return false;
			}
			$output .= substr( $source, $cursor, $offset - $cursor );
			if ( ! $this->collect( $this->pattern( $slug ), $ancestors + array( $slug => true ), $output, $limit ) ) {
				return false;
			}
			$cursor = $parser->offset;
		}
		if ( strlen( $output ) + strlen( $source ) - $cursor > $limit ) {
			return false;
		}
		$output .= substr( $source, $cursor );
		return true;
	}
}
