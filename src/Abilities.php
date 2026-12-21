<?php
namespace SiteOrigin\Panels;

final class Abilities {
	const CATEGORY = 'siteorigin-panels';

	public static function single(): self {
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
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$selector = array(
			'panels_data' => array( 'type' => 'object' ),
			'block_index' => array(
				'type'    => array( 'integer', 'null' ),
				'minimum' => 0,
			),
		);
		$read     = array(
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
		$write    = array(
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
						__( 'Replace one layout. Use the block index from layout-get when there is more than one layout.', 'siteorigin-panels' ),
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

	private function may( $input, string $verb ) {
		$id = (int) ( $input['post_id'] ?? 0 );
		return $id > 0 && current_user_can( 'edit_post', $id ) ? true :
			new \WP_Error( "siteorigin_panels_cannot_{$verb}_layout", __( 'You need editing access to this post.', 'siteorigin-panels' ), array( 'status' => 403 ) );
	}

	public function layout_get_permission( $input ) {
		return $this->may( $input, 'read' );
	}

	public function layout_update_permission( $input ) {
		return $this->may( $input, 'update' );
	}

	public function layout_get( $input ) {
		$allowed = $this->layout_get_permission( $input );
		return is_wp_error( $allowed ) ? $allowed : Layouts::single()->read_layouts( $input['post_id'] );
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
		$allowed = $this->layout_update_permission( $input );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$id   = (int) $input['post_id'];
		$post = get_post( $id );
		$doc  = $input['panels_data'] ?? null;
		if ( ! $post || ! is_array( $doc ) ) {
			return $this->decline( $id, __( 'Provide a post and a layout object.', 'siteorigin-panels' ) );
		}
		$index    = $input['block_index'] ?? null;
		$previous = get_post_meta( $id, 'panels_data', true );
		try {
			if ( $index === null && $previous ) {
				return $this->meta( $post, $doc, (array) $previous );
			}
			$entries = Layouts::single()->get_qualifying_block_layouts( $post );
			if ( $entries ) {
				if ( $index === null && count( $entries ) === 1 ) {
					$index = 0;
				}
				if ( ! is_int( $index ) || ! isset( $entries[ $index ] ) ) {
					return $this->decline(
						$id,
						__( 'Choose a valid block_index from layout-get.', 'siteorigin-panels' ),
						count( $entries ) === 1 ? 'block' : 'block-ambiguous'
					);
				}
				return $this->block( $post, $doc, $entries[ $index ] );
			}
			if ( $index !== null || has_block( Editor::BLOCK, $post->post_content ) ) {
				return $this->decline( $id, __( 'Select an existing top-level layout.', 'siteorigin-panels' ) );
			}
			return $this->meta( $post, $doc, array() );
		} catch ( WriteAborted $error ) {
			return $error->get_error();
		} catch ( \InvalidArgumentException $error ) {
			return $this->decline( $id, $error->getMessage() );
		}
	}

	private function meta( $post, array $next, array $before ) {
		$id   = (int) $post->ID;
		$kept = array();
		$next = LayoutChanges::prepare( $next, $before, $post, 'meta', $kept );
		BeforeWrite::run( $next, $id, 'meta', null );
		$empty = ! $next['widgets'] && ! $next['grids'];
		// A targeted metadata edit on a mixed post must preserve the live block document.
		$copy  = ! $empty && ! Sources::secondary( $post, $before ) && siteorigin_panels_setting( 'copy-content' ) ? new Mirror( $next ) : null;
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

	private function block( $post, array $next, array $entry ) {
		$id             = $post->ID;
		$index          = $entry['block_index'];
		$key            = $entry['block_key'];
		$blocks         = parse_blocks( $post->post_content );
		$before         = $blocks;
		$attrs          = $blocks[ $key ]['attrs'];
		$kept           = array();
		$data           = Blocks::prepareAbility( $next, Layout::decode( $attrs['panelsData'] ) ?: array(), $post, $index, $kept );
		$blocks[ $key ] = Blocks::block( $data, $attrs, Audience::document( $id ) );
		$serialized     = BlockSpans::rewrite( $post->post_content, $before, $blocks );
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$guarded = parse_blocks( wp_kses_post( $serialized ) );
			foreach ( $kept as $i => $widget ) {
				if ( ( $guarded[ $key ]['attrs']['panelsData']['widgets'][ $i ] ?? null ) !== $widget ) {
					return new \WP_Error(
						'siteorigin_panels_layout_update_needs_unfiltered_html',
						__( 'This update would alter existing markup. Ask an administrator to save the layout.', 'siteorigin-panels' ),
						array( 'status' => 403 )
					);
				}
			}
		}
		BeforeWrite::run( $data, $id, 'block', $index );
		$result = Blocks::storePrepared( $id, $serialized );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'post_id'     => (int) $id,
			'updated'     => true,
			'source'      => 'block',
			'block_index' => $index,
		);
	}
}
