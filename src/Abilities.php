<?php
namespace SiteOrigin\Panels;

class Abilities {
	const CATEGORY = 'siteorigin-panels';
	private $review;

	public static function single() {
		static $api;
		if ( ! isset( $api ) ) {
			$api = new self();
		}
		return $api;
	}

	public function __construct() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_ability_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_ability_category() {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Page Builder by SiteOrigin', 'siteorigin-panels' ),
					'description' => __( 'Read and edit responsive page layouts.', 'siteorigin-panels' ),
				)
			);
		}
	}

	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$id       = array(
			'post_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'ID of the post or page containing the layout. You need permission to edit it.', 'siteorigin-panels' ),
			),
		);
		$selector = array(
			'panels_data' => array(
				'type'        => 'object',
				'description' => sprintf(
					/* translators: 1: read ability, 2: row list, 3: cell list, 4: cell row index, 5: widget list, 6: widget row index, 7: widget cell index. */
					__( 'Use the complete layout from %1$s. Keep the %2$s, %3$s and %5$s lists. Each cell needs a numeric %4$s pointing to a row. Each widget needs numeric %6$s and %7$s values pointing to that row and a cell in it.', 'siteorigin-panels' ),
					'layout-get',
					'grids',
					'grid_cells',
					'grid',
					'widgets',
					'panels_info.grid',
					'panels_info.cell'
				),
			),
			'block_index' => array(
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 0,
				'description' => sprintf(
					/* translators: 1: read ability, 2: JSON null value. */
					__( 'Use the zero-based block index from %1$s to select a top-level Layout block. Use %2$s for a classic layout, including on a page with both kinds of layout. A single block without a classic layout needs no index.', 'siteorigin-panels' ),
					'layout-get',
					'null'
				),
			),
		);
		$read  = array(
			'source'  => array(
				'type' => 'string',
				'enum' => array( 'meta', 'block', 'mixed', 'none' ),
			),
			'layouts' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => $selector + array(
						'storage' => array(
							'type' => 'string',
							'enum' => array( 'meta', 'block' ),
						),
					),
				),
			),
		);
		$write = array(
			'updated'     => array( 'type' => 'boolean' ),
			'source'      => array(
				'type' => 'string',
				'enum' => array( 'meta', 'block', 'unsupported', 'block-ambiguous' ),
			),
			'message'     => array( 'type' => 'string' ),
			'block_index' => array( 'type' => 'integer' ),
		);
		foreach ( array( 'get', 'update' ) as $verb ) {
			$reading  = $verb === 'get';
			$callback = 'layout_' . $verb;
			$meta     = array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
			);
			if ( $reading ) {
				$meta['annotations'] = array( 'readonly' => true );
			}
			wp_register_ability(
				self::CATEGORY . '/layout-' . $verb,
				array(
					'category'            => self::CATEGORY,
					'label'               => $reading ? __( 'Get a layout', 'siteorigin-panels' ) : __( 'Update a layout', 'siteorigin-panels' ),
					'description'         => $reading ?
						__( 'Read the post layout and each top-level SiteOrigin Layout Block in order.', 'siteorigin-panels' ) :
						__( 'Replace one complete layout. Read it with layout-get first, keep each widget in a valid row and cell, and return the matching block index.', 'siteorigin-panels' ),
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => $reading ? $id : $id + $selector,
						'required'             => $reading ? array( 'post_id' ) : array( 'post_id', 'panels_data' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => $id + ( $reading ? $read : $write ),
					),
					'permission_callback' => array( $this, $callback . '_permission' ),
					'execute_callback'    => array( $this, $callback ),
					'meta'                => $meta,
				)
			);
		}
	}

	private function may( int $id, string $verb ) {
		return $id > 0 && current_user_can( 'edit_post', $id ) ? true :
			new \WP_Error( "siteorigin_panels_cannot_{$verb}_layout", __( 'You need editing access to this post.', 'siteorigin-panels' ), array( 'status' => 403 ) );
	}

	public function layout_get_permission( $input ) {
		return $this->may( Layouts::requested_post( $input, 'post_id' ), 'read' );
	}

	public function layout_update_permission( $input ) {
		return $this->may( Layouts::requested_post( $input, 'post_id' ), 'update' );
	}

	public function layout_get( $input ) {
		$id      = Layouts::requested_post( $input, 'post_id' );
		$allowed = $this->may( $id, 'read' );
		return is_wp_error( $allowed ) ? $allowed : Layouts::single()->read_layouts( $id );
	}

	private function decline( int $id, string $reason, string $source = 'unsupported' ): array {
		return array(
			'post_id' => $id,
			'updated' => false,
			'source'  => $source,
			'message' => $reason,
		);
	}

	public function layout_update( $input ) {
		$id      = Layouts::requested_post( $input, 'post_id' );
		$allowed = $this->may( $id, 'update' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$post = get_post( $id );
		$doc  = $input['panels_data'] ?? null;
		if ( ! $post || ! is_array( $doc ) ) {
			return $this->decline( $id, __( 'Provide a post and a layout object.', 'siteorigin-panels' ) );
		}
		$index    = $input['block_index'] ?? null;
		$previous = get_post_meta( $id, 'panels_data', true );
		$outer    = $this->review;
		try {
			$this->review = array(
				'post'    => $post,
				'site'    => get_current_blog_id(),
				'user'    => get_current_user_id(),
				'version' => Documents::reviewVersion( $id ),
			);
			if ( $index === null && $previous ) {
				return $this->update_meta_layout( $id, $doc, $previous );
			}
			// layout-get indexes count only layouts visible to the filter. Use
			// one view of the post for both the count and the selected offset.
			$this->review['layouts'] = $this->qualifying_block_layouts( $post );
			$count                   = $this->count_layout_blocks( $post );
			if ( $count ) {
				return $this->update_block_layout( $post, $count, $index, $doc );
			}
			if ( $index !== null || Sources::hasLayout( $post->post_content ) ) {
				return $this->decline( $id, __( 'Select an existing top-level layout.', 'siteorigin-panels' ) );
			}
			return $this->update_meta_layout( $id, $doc, array() );
		} catch ( WriteAborted $error ) {
			return $error->get_error();
		} catch ( \InvalidArgumentException $error ) {
			return $this->decline( $id, $error->getMessage() );
		} finally {
			// A filter may itself call layout-update on another document.
			$this->review = $outer;
		}
	}

	private function targets( $post ) {
		return isset( $this->review['layouts'] ) && $this->review['post'] === $post ?
			$this->review['layouts'] : $this->qualifying_block_layouts( $post );
	}

	private function checkReview( int $id ) {
		if ( $this->review && ( $this->review['site'] !== get_current_blog_id() ||
			$this->review['user'] !== get_current_user_id() || $this->review['version'] !== Documents::reviewVersion( $id ) ) ) {
			throw new WriteAborted(
				new \WP_Error(
					'siteorigin_panels_layout_update_conflict',
					__( 'The page or editing context changed during this update. Read the layout again before saving.', 'siteorigin-panels' ),
					array( 'status' => 409 )
				)
			);
		}
	}

	private function approve( array $data, int $id, string $storage, $index ) {
		$this->checkReview( $id );
		BeforeWrite::run( $data, $id, $storage, $index );
		$this->checkReview( $id );
	}

	protected function qualifying_block_layouts( $post ) {
		return Layouts::single()->get_qualifying_block_layouts( $post );
	}

	protected function count_layout_blocks( $post ) {
		return count( $this->targets( $post ) );
	}

	protected function post_has_layout_block( $post ) {
		return (bool) $this->count_layout_blocks( $post );
	}

	/** Object entries have different identity rules when preserving an existing widget. */
	protected function normalize_widget_entries( $panels_data, &$object_keys = null ) {
		$object_keys = array();
		$input       = $panels_data['widgets'] ?? null;
		if ( ! is_array( $input ) ) {
			return $panels_data;
		}
		$keys = array_keys( $input );
		$list = $keys === array_keys( $keys );
		$out  = array();
		foreach ( $input as $source => $value ) {
			$key = $list ? count( $out ) : $source;
			if ( $value instanceof \stdClass ) {
				$object_keys[] = $key;
				$value         = (array) $value;
			}
			if ( is_array( $value ) ) {
				$out[ $key ] = $value;
			}
		}
		$panels_data['widgets'] = $out;
		return $panels_data;
	}

	private function input( $document, array &$objects, array $before ) {
		$document   = BeforeWrite::detach( $document );
		$normalized = $this->normalize_widget_entries( $document, $objects );
		$requested  = $document['widgets'] ?? array();
		$readable   = $normalized['widgets'] ?? array();
		// A malformed entry in a replacement may stand for an existing widget.
		// Only ignore stray scalars in a new document with other valid entries.
		if ( ! is_array( $normalized ) || ! is_array( $requested ) || ! is_array( $readable ) ||
			( count( $requested ) !== count( $readable ) && ( ! $readable || ! empty( $before['widgets'] ) ) ) ) {
			throw new \InvalidArgumentException( __( 'The submitted widgets could not be read. Your layout was kept.', 'siteorigin-panels' ) );
		}
		return $normalized;
	}

	protected function update_meta_layout( $post_id, $panels_data, $old_panels_data ) {
		$id      = (int) $post_id;
		$allowed = $this->layout_update_permission( array( 'post_id' => $id ) );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return $this->decline( $id, __( 'Choose an existing post.', 'siteorigin-panels' ) );
		}
		$before = Layout::decode( $old_panels_data );
		if ( ! $before && $old_panels_data ) {
			return $this->decline( $id, __( 'Recover the unreadable layout before updating it.', 'siteorigin-panels' ), 'meta' );
		}
		$before  = $before ?: array();
		$kept    = array();
		$objects = array();
		$next    = $this->input( $panels_data, $objects, $before );
		$next    = LayoutChanges::prepare( $next, $before, $post, 'meta', $kept, null, $objects );
		$this->approve( $next, $id, 'meta', null );
		$empty = ! $next['widgets'] && ! $next['grids'];
		// A targeted metadata edit on a mixed post must preserve the live block document.
		$copy = ! $empty && ! Sources::secondary( $post, $before ) && siteorigin_panels_setting( 'copy-content' ) ? new Mirror( $next ) : null;
		if ( $copy ) {
			// Mirror caches the result. Check any portable-widget callbacks
			// before Documents starts updating the metadata.
			$copy->html( $id );
			$this->checkReview( $id );
		}
		$saved = Documents::write( $id, $empty ? null : $next, $copy, ! $before && $post->post_content !== '' );
		if ( is_wp_error( $saved ) ) {
			return $this->decline( $id, $saved->get_error_message(), 'meta' );
		}
		return array(
			'post_id' => $id,
			'updated' => true,
			'source'  => 'meta',
		);
	}

	protected function update_block_layout( $post, $block_count, $block_index, $panels_data ) {
		$id    = (int) $post->ID;
		$one   = 1 === $block_count;
		$index = $one && $block_index === null ? 0 : $block_index;
		// Older PHP callers submit decimal form values, including zero.
		// A failed conversion must never select the first block.
		if ( is_string( $index ) && $index !== '' ) {
			$digits = ltrim( $index, '0' );
			$index  = $digits === '' ? 0 : Routes::readNumber( $digits, 1 );
		}
		if ( ! is_int( $index ) || $index < 0 || $index >= $block_count ) {
			return $this->decline( $id, __( 'Choose a valid block_index from layout-get.', 'siteorigin-panels' ), $one ? 'block' : 'block-ambiguous' );
		}
		$result = $this->write_block_layout( $post, $index, $panels_data );
		if ( is_wp_error( $result ) ) {
			if ( $result->get_error_code() === 'block_index_not_found' ) {
				return $this->decline( $id, $result->get_error_message(), 'block-ambiguous' );
			}
			if ( $result->get_error_code() === 'block_write_failed' ) {
				return $this->decline( $id, $result->get_error_message(), 'block' );
			}
			return $result;
		}
		return array(
			'post_id'     => $id,
			'updated'     => true,
			'source'      => 'block',
			'block_index' => $result,
		);
	}

	protected function write_block_layout( $post, $block_index, $panels_data ) {
		$id      = $post->ID;
		$allowed = $this->layout_update_permission( array( 'post_id' => $id ) );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$index   = $block_index;
		$entries = $this->targets( $post );
		$key     = is_int( $index ) ? ( $entries[ $index ]['block_key'] ?? null ) : null;
		$blocks  = parse_blocks( $post->post_content );
		if ( ! is_int( $key ) || ( $blocks[ $key ]['blockName'] ?? null ) !== Editor::BLOCK ) {
			return new \WP_Error( 'block_index_not_found', __( 'The selected layout is no longer present.', 'siteorigin-panels' ) );
		}
		$before  = $blocks;
		$attrs   = $blocks[ $key ]['attrs'];
		$kept    = array();
		$objects = array();
		$stored  = Layout::decode( $attrs['panelsData'] ) ?: array();
		$next    = $this->input( $panels_data, $objects, $stored );
		$data    = Blocks::prepareAbility( $next, $stored, $post, $index, $kept, $objects );
		$this->approve( $data, $id, 'block', $index );
		$blocks[ $key ] = Blocks::block( $data, $attrs, Audience::document( $id ) );
		$format         = Unwind::copyFormat( $id );
		if ( $format ) {
			$blocks = ( new UnwindLinks( $format ) )->apply( $blocks, $key );
		}
		$serialized = BlockSpans::rewrite( $post->post_content, $before, $blocks );
		if ( 'video' === $format ) {
			$serialized = ThemeVideo::settings( $serialized, $post->post_content );
		}
		$this->checkReview( $id );
		$result = Blocks::storePrepared( $id, $serialized );
		if ( is_wp_error( $result ) || $result !== $id ) {
			return new \WP_Error( 'block_write_failed', __( 'WordPress could not save the Layout block.', 'siteorigin-panels' ) );
		}
		$stored = get_post_field( 'post_content', $id, 'raw' );
		if ( $stored !== $serialized && ! self::savedBlock( $blocks, $key, $serialized, $stored ) ) {
			return new \WP_Error( 'block_write_failed', __( 'The saved Layout block differs from your update. Reload the page before editing it again.', 'siteorigin-panels' ) );
		}
		return $index;
	}

	/**
	 * WordPress can return the post ID even when a filter kept the old body.
	 * A theme may also add a paragraph or adjust the portable HTML. Compare
	 * the selected layout at its structural position without rerunning filters.
	 */
	private static function savedBlock( array $blocks, int $key, string $expected, string $actual ): bool {
		$ordinal = 0;
		foreach ( $blocks as $offset => $block ) {
			if ( $offset === $key ) {
				break;
			}
			if ( ( $block['blockName'] ?? '' ) === Editor::BLOCK ) {
				++$ordinal;
			}
		}
		foreach ( parse_blocks( $actual ) as $block ) {
			if ( ( $block['blockName'] ?? '' ) !== Editor::BLOCK ) {
				continue;
			}
			if ( $ordinal > 0 ) {
				--$ordinal;
				continue;
			}
			// Compare decoded attributes on both sides. JSON round trips can
			// turn object values into arrays or whole-number floats into ints.
			$value = parse_blocks( $expected )[ $key ]['attrs']['panelsData'] ?? null;
			return is_array( $value ) && $value === ( $block['attrs']['panelsData'] ?? null );
		}
		return false;
	}
}
