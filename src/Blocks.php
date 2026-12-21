<?php
namespace SiteOrigin\Panels;

final class Blocks {
	const BLOCK_NAME           = Editor::BLOCK;
	private static $depth      = 0;
	private static $saving     = array();
	private static $prepared   = array();
	private static $restWrites = array();

	/** Recognize only the exact final document that already passed the ability filters. */
	public static function storePrepared( int $id, string $body ) {
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'siteorigin_panels_cannot_update_layout', __( 'You cannot edit this post.', 'siteorigin-panels' ) );
		}
		$previous       = self::$prepared;
		self::$prepared = array( self::writer( $id ) => $body );
		try {
			return wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_content' => $body,
					)
				),
				true
			);
		} finally {
			self::$prepared = $previous;
		}
	}

	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public static function register() {
		BlockStyles::register();
		add_filter( 'render_block_data', array( self::class, 'normalize' ), 5 );
		add_filter( 'wp_insert_post_data', array( self::class, 'post' ), 97, 3 );
		add_filter( 'widget_customizer_setting_args', array( self::single(), 'customizer_widget_block_setting_args' ), 10, 2 );
		add_filter( 'pre_update_option_widget_block', array( self::class, 'widgetAreas' ), 30, 2 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
	}

	public static function rest() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_pre_insert_' . $type, array( self::class, 'check' ), 50, 2 );
		}
	}

	public static function check( $post, $request ) {
		if ( is_wp_error( $post ) || ! is_string( $post->post_content ?? null ) || ! has_block( self::BLOCK_NAME, $post->post_content ) ) {
			return $post;
		}
		$id  = (int) ( $post->ID ?? $request['id'] ?? 0 );
		$key = self::writer( $id );
		if ( ( self::$restWrites[ $key ] ?? null ) === hash( 'sha256', $post->post_content ) ) {
			return $post;
		}
		$report = new BlockReport();
		try {
			$before             = $id ? (string) get_post_field( 'post_content', $id, 'raw' ) : '';
			$post->post_content = self::sanitizeContent( $post->post_content, $before, false, '', $report );
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'invalid_panels_layout', $error->getMessage(), array( 'status' => 400 ) );
		} finally {
			$report->finish( $id, 'rest_pre_insert' );
		}
		self::$restWrites[ $key ] = hash( 'sha256', $post->post_content );
		return $post;
	}

	private static function writer( int $id ): string {
		return get_current_blog_id() . ':' . $id . ':' . get_current_user_id() . ':' . (int) current_user_can( 'unfiltered_html' );
	}

	/** Decode imported attributes before core applies the block.json object schema. */
	public static function normalize( $block ) {
		if ( ( $block['blockName'] ?? null ) === self::BLOCK_NAME && is_string( $block['attrs']['panelsData'] ?? null ) ) {
			$data = Layout::decode( $block['attrs']['panelsData'] );
			if ( $data !== null ) {
				$block['attrs']['panelsData'] = $data;
			}
		}
		return $block;
	}

	public static function render( $attributes, $content = '', $block = null ) {
		$data = Layout::validate( Layout::decode( $attributes['panelsData'] ?? null ), true );
		if ( ! $data || ! $data['grids'] || self::$depth >= Layout::MAX_DEPTH ) {
			return Portable::safe( (string) $content );
		}
		if ( doing_action( 'wpseo_head' ) ) {
			return Portable::layout( $data );
		}
		++self::$depth;
		try {
			$id   = BlockStyles::forRender( $attributes, $data, $block );
			$html = Plugin::renderer()->render( $id, true, $data );
			if ( ! $html ) {
				return Portable::safe( (string) $content );
			}
			$attrs   = array();
			$classes = is_string( $attributes['className'] ?? null ) ? $attributes['className'] : '';
			if ( in_array( $attributes['align'] ?? '', array( 'wide', 'full' ), true ) ) {
				$classes .= ' align' . $attributes['align'];
			}
			if ( trim( $classes ) !== '' ) {
				$attrs['class'] = trim( $classes );
			}
			if ( ! empty( $attributes['anchor'] ) ) {
				$attrs['id'] = Layout::identifier( $attributes['anchor'] );
			}
			return $attrs ? Html::div( $attrs ) . $html . '</div>' : $html;
		} finally {
			--self::$depth;
		}
	}

	public function render_layout_block( $attributes, $content = '', $block = null ) {
		return self::render( $attributes, $content, $block );
	}

	public function maybe_generate_layout_block_css() {
		$post = get_post();
		if ( $post && siteorigin_panels_setting( 'output-css-header' ) === 'header' ) {
			BlockStyles::preload( $post );
		}
	}

	public function override_container( $container ) {
		return Admin::is_block_editor() ? '.editor-styles-wrapper' : $container;
	}

	public static function block( array $doc, array $attrs = array() ): array {
		$portable                = Portable::layout( $doc );
		$attrs['panelsData']     = $doc;
		$attrs['contentPreview'] = $portable;
		unset( $attrs['soFallback'] );
		return array(
			'blockName'    => self::BLOCK_NAME,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => $portable,
			'innerContent' => array( $portable ),
		);
	}

	public static function post( $data, $postarr, $unfiltered = array() ) {
		if ( ! is_string( $data['post_content'] ?? null ) || in_array( $data['post_type'] ?? '', array( 'revision', 'customize_changeset' ), true ) ) {
			return $data;
		}
		$content  = wp_unslash( $data['post_content'] );
		$original = is_string( $unfiltered['post_content'] ?? null ) ? wp_unslash( $unfiltered['post_content'] ) : '';
		if ( ! has_block( self::BLOCK_NAME, $content ) && ! has_block( self::BLOCK_NAME, $original ) ) {
			return $data;
		}
		$id     = (int) ( $postarr['ID'] ?? 0 );
		$key    = self::writer( $id );
		$old    = $id ? (string) get_post_field( 'post_content', $id, 'raw' ) : '';
		$active = $key . ':' . hash( 'sha256', $content );
		if ( isset( self::$saving[ $active ] ) || count( self::$saving ) > Layout::MAX_DEPTH ) {
			$data['post_content'] = wp_slash( $old );
			return $data;
		}
		$submitted = $original ?: $content;
		$validated = ( self::$prepared[ $key ] ?? null ) === $submitted || ( self::$restWrites[ $key ] ?? null ) === hash( 'sha256', $submitted );
		unset( self::$restWrites[ $key ] );
		$report                  = new BlockReport();
		self::$saving[ $active ] = true;
		try {
			$report->filtered( $original, $content );
			if ( ! has_block( self::BLOCK_NAME, $content ) || $content === $old || ( $validated && $submitted === $content ) ) {
				return $data;
			}
			$normalized = self::sanitizeContent( $content, $validated ? $submitted : $old, ! current_user_can( 'unfiltered_html' ), $original, $report );
			Revisions::note( $id, $content, $normalized );
			$data['post_content'] = wp_slash( $normalized );
		} catch ( \InvalidArgumentException $error ) {
			$data['post_content'] = wp_slash( $old );
			Admin::notice( $error->getMessage() );
		} finally {
			unset( self::$saving[ $active ] );
			$report->finish( $id, 'wp_insert_post_data' );
		}
		return $data;
	}

	public static function widgetAreas( $new, $old ) {
		if ( ! is_array( $new ) ) {
			return $old;
		}
		foreach ( $new as $id => $item ) {
			$content = $item['content'] ?? '';
			if ( ! is_string( $content ) || ! has_block( self::BLOCK_NAME, $content ) ) {
				continue;
			}
			$before = $old[ $id ]['content'] ?? '';
			if ( $content === $before ) {
				continue;
			}
			try {
				$new[ $id ]['content'] = self::sanitizeContent( $content, $before, ! current_user_can( 'unfiltered_html' ) );
			} catch ( \InvalidArgumentException $error ) {
				return $old;
			}
		}
		return $new;
	}

	public static function sanitizeContent( string $content, string $before = '', bool $repair = false, string $original = '', $report = null ): string {
		$previous = $before && has_block( self::BLOCK_NAME, $before ) ? parse_blocks( $before ) : array();
		$blocks   = parse_blocks( $content );
		$input    = $repair && $original ? ( $content === $original ? $blocks : parse_blocks( $original ) ) : array();
		$next     = self::map( $blocks, $previous, $repair, $input, $report );
		return BlockSpans::rewrite( $content, $blocks, $next );
	}

	private static function map( array $blocks, array $previous, bool $repair = false, array $submitted = array(), $report = null, bool $untrusted = false ): array {
		foreach ( $blocks as $index => $node ) {
			$old = $previous[ $index ] ?? array();
			if ( ( $node['blockName'] ?? '' ) === self::BLOCK_NAME ) {
				if ( $report ) {
					$report->next();
				}
				$attrs = (array) $node['attrs'];
				if ( ! isset( $attrs['panelsData'] ) || $attrs['panelsData'] === array() ) {
					continue;
				}
				if ( $node === $old ) {
					continue;
				}
				$prior = ( $old['blockName'] ?? '' ) === self::BLOCK_NAME ? Layout::decode( $old['attrs']['panelsData'] ?? null ) : null;
				$input = Layout::forWrite( Layout::decode( $attrs['panelsData'] ), $prior );
				if ( ! $input ) {
					throw new \InvalidArgumentException( __( 'The SiteOrigin layout has missing rows or columns. Please restore the previous version.', 'siteorigin-panels' ) );
				}
				if ( $repair ) {
					$input = BlockInputs::repair( $input, Layout::decode( $submitted[ $index ]['attrs']['panelsData'] ?? null ) );
				}
				unset( $input['sanitize_signature'] );
				if ( $prior === $input && ! $untrusted ) {
					$blocks[ $index ] = self::block( $input, $attrs );
					continue;
				}
				$filtered = apply_filters( 'siteorigin_panels_ai_block_layout_pre_save', $input );
				$limit    = $untrusted || $filtered !== $input;
				if ( $report ) {
					$report->start( $filtered );
				}
				$next             = Widgets::prepare( $filtered, $prior, $limit, 0, array(), $report );
				$blocks[ $index ] = self::block( StyleFields::forSave( $next, $limit, $report ), $attrs );
			} elseif ( ! empty( $node['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::map( $node['innerBlocks'], $old['innerBlocks'] ?? array(), $repair, $submitted[ $index ]['innerBlocks'] ?? array(), $report, $untrusted );
			}
		}
		return $blocks;
	}

	public function customizer_widget_block_setting_args( $args, $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^widget_block\[[0-9]+\]\z/', $id ) || ! is_callable( $args['sanitize_callback'] ?? null ) ) {
			return $args;
		}
		$core                      = $args['sanitize_callback'];
		$args['sanitize_callback'] = function ( $incoming, $setting = null ) use ( $core ) {
			$clean = call_user_func( $core, $incoming, $setting );
			$kses  = is_array( $incoming ) && isset( $incoming['raw_instance'] ) && wp_use_widgets_block_editor() && ! current_user_can( 'unfiltered_html' );
			return $this->floor_customizer_widget_block( $clean, $setting, $kses );
		};
		return $args;
	}

	public function floor_customizer_widget_block( $value, $setting = null, $core_kses = false ) {
		if ( ! is_array( $value ) || ! is_string( $value['content'] ?? null ) || ! has_block( self::BLOCK_NAME, $value['content'] ) ||
			( current_user_can( 'unfiltered_html' ) && BlockInputs::author( $setting ) ) ) {
			return $value;
		}
		$nodes = parse_blocks( $value['content'] );
		try {
			$value['content'] = BlockSpans::rewrite( $value['content'], $nodes, BlockInputs::preview( $nodes, $core_kses ) );
		} catch ( \InvalidArgumentException $failure ) {
			return new \WP_Error( 'siteorigin_invalid_preview', $failure->getMessage() );
		}
		return $value;
	}

	public function validate_post_data( $data, $postarr = array(), $unsanitized_postarr = array() ) {
		return self::post( $data, $postarr, $unsanitized_postarr );
	}

	public function validate_widget_block_option( $value ) {
		return self::widgetAreas( $value, get_option( 'widget_block', array() ) );
	}

	public function server_side_validation( $prepared_post, $request ) {
		return self::check( $prepared_post, $request );
	}

	public function sanitize_blocks( $block ) {
		return self::map( array( $block ), array() )[0];
	}

	public function sanitize_block_untrusted( $block ) {
		return self::map( array( $block ), array(), false, array(), null, true )[0];
	}

	public static function prepareAbility( array $next, array $old, $post, int $index, array &$kept, array $objects = array() ): array {
		$report = new BlockReport();
		try {
			return LayoutChanges::prepare( $next, $old, $post, 'block', $kept, $report, $objects );
		} finally {
			$report->finish( $post->ID, 'ability', $index );
		}
	}

	public function sanitize_block_for_layout_update( $block, $post_id, $block_index, $stored = null, $object_keys = array() ) {
		$attrs = $block['attrs'] ?? array();
		$input = Layout::decode( $attrs['panelsData'] ?? null );
		if ( ! $input ) {
			return $block;
		}
		$kept = array();
		$post = get_post( $post_id ) ?: (object) array( 'ID' => (int) $post_id );
		$data = self::prepareAbility( $input, (array) $stored, $post, (int) $block_index, $kept, (array) $object_keys );
		BeforeWrite::run( $data, $post_id, 'block', $block_index );
		return self::block( $data, $attrs );
	}

	public function sanitize_block( $block ) {
		return $this->sanitize_blocks( $block );
	}

	public function find_layout_block( $block ) {
		return is_array( $block ) && ( $block['blockName'] ?? null ) === self::BLOCK_NAME;
	}
}
