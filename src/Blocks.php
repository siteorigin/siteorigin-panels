<?php
namespace SiteOrigin\Panels;

class Blocks {
	const BLOCK_NAME           = Editor::BLOCK;
	private static $depth      = 0;
	private static $saving     = array();
	private static $prepared   = array();
	private static $restWrites = array();
	private $validatedTypes    = array();

	/** Recognize only the exact final document that already passed the ability filters. */
	public static function storePrepared( int $id, string $body, $review = null ) {
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'siteorigin_panels_cannot_update_layout', __( 'You cannot edit this post.', 'siteorigin-panels' ) );
		}
		$previous       = self::$prepared;
		self::$prepared = array( self::writer( $id ) => $body );
		try {
			return ReviewedContent::update( $id, $body, $review );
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

	public function __construct() {
		BlockStyles::register();
		LayoutImport::register();
		add_action( 'init', array( $this, 'register_layout_block' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_layout_block_editor_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_layout_block_editor_assets' ) );
		add_filter( 'siteorigin_panels_full_width_container', array( $this, 'override_container' ) );
		add_action( 'init', array( $this, 'registerWrites' ), 99 );
		add_filter( 'register_block_type_args', array( Audience::class, 'schema' ), 5 );
		add_filter( 'render_block_data', array( self::class, 'normalize' ), 5, 3 );
		// Core's block style callbacks can clear a previous short-circuit.
		add_filter( 'pre_render_block', array( Audience::class, 'preRenderPattern' ), PHP_INT_MAX, 3 );
		add_filter( 'render_block', array( Audience::class, 'beforeBlock' ), PHP_INT_MAX, 2 );
		add_filter( 'render_block_core/block', array( Audience::class, 'preRenderPattern' ), PHP_INT_MAX, 2 );
		add_filter( 'siteorigin_premium_document_visibility_content', array( self::class, 'visibility' ), 10, 3 );
		add_action( 'wp_head', array( $this, 'maybe_generate_layout_block_css' ) );
		add_filter( 'wp_insert_post_data', array( $this, 'validate_post_data' ), 97, 3 );
		add_filter( 'widget_customizer_setting_args', array( $this, 'customizer_widget_block_setting_args' ), 10, 2 );
		add_filter( 'pre_update_option_widget_block', array( $this, 'validate_widget_block_option' ), 30, 2 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
	}

	/** Never replace a block supplied by a host application or a prior registration. */
	public function register_layout_block() {
		$existing = \WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );
		if ( $existing ) {
			return $existing;
		}
		return register_block_type(
			dirname( SITEORIGIN_PANELS_BASE_FILE ),
			array( 'render_callback' => array( $this, 'render_layout_block' ) )
		);
	}

	public function enqueue_layout_block_editor_assets() {
		if ( doing_action( 'enqueue_block_editor_assets' ) || Editor::isBlock() || is_customize_preview() ) {
			Editor::enqueue();
		}
	}

	/** Retain the extension callback for enabled editors and cover late REST post types too. */
	public function registerWrites() {
		$types = array_merge( array( 'post', 'page', 'wp_block' ), Settings::single()->types(), get_post_types( array( 'show_in_rest' => true ) ) );
		foreach ( $types as $type ) {
			if ( ! isset( $this->validatedTypes[ $type ] ) ) {
				add_filter( 'rest_pre_insert_' . $type, array( $this, 'server_side_validation' ), 10, 2 );
				$this->validatedTypes[ $type ] = true;
			}
		}
	}

	public static function rest() {
		self::single()->registerWrites();
		add_filter( 'rest_dispatch_request', array( LayoutLocks::class, 'dispatch' ), 10, 4 );
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_prepare_' . $type, array( BlockSpans::class, 'editResponse' ), 90, 3 );
			add_filter( 'rest_prepare_' . $type, array( SharedDescriptions::class, 'response' ), PHP_INT_MAX, 3 );
		}
		add_filter( 'rest_request_after_callbacks', array( SharedDescriptions::class, 'head' ), PHP_INT_MAX, 3 );
		// Templates can come from a theme file. Their controllers do not run
		// the ordinary post response filters, even for user overrides.
		add_filter( 'rest_request_after_callbacks', array( self::class, 'templateResponse' ), 90, 3 );
		register_rest_field(
			array( 'wp_template', 'wp_template_part' ),
			'siteoriginLayoutOrders',
			array(
				'get_callback' => array( self::class, 'templateOrders' ),
				'schema'       => array(
					'type'     => 'array',
					'items'    => array( 'type' => array( 'object', 'null' ) ),
					'context'  => array( 'edit' ),
					'readonly' => true,
				),
			)
		);
	}

	/** Core expands patterns and serializes the template after reading its post. */
	public static function templateResponse( $response, $handler, $request ) {
		$callback = $handler['callback'] ?? null;
		if ( ! ( $request instanceof \WP_REST_Request ) || ! is_array( $callback ) || ! ( ( $callback[0] ?? null ) instanceof \WP_REST_Templates_Controller ) ||
			! in_array( $callback[1] ?? null, array( 'get_item', 'get_items', 'create_item', 'update_item' ), true ) ||
			! ( $response instanceof \WP_REST_Response ) || $response->get_status() >= 300 || ! is_array( $response->data ) ||
			! preg_match( '#^/wp/v2/(templates|template-parts)(?:/|$)#', $request->get_route(), $route ) ||
			! current_user_can( 'edit_theme_options' ) ) {
			return $response;
		}
		$type = $route[1] === 'templates' ? 'wp_template' : 'wp_template_part';
		if ( $callback[1] === 'get_items' ) {
			foreach ( $response->data as $key => $item ) {
				$response->data[ $key ] = BlockSpans::templateItem( $item, $type );
			}
		} else {
			$response->data = BlockSpans::templateItem( $response->data, $type );
		}
		return $response;
	}

	public static function templateOrders( $object, $field, $request ): array {
		$body = $object['content']['raw'] ?? null;
		if ( ( $request['context'] ?? '' ) !== 'edit' || ! is_string( $body ) || ! current_user_can( 'edit_theme_options' ) ) {
			return array();
		}
		return Editor::layoutOrders( $body );
	}

	public static function check( $post, $request ) {
		if ( is_wp_error( $post ) || ! is_string( $post->post_content ?? null ) || ! Sources::hasLayout( $post->post_content ) ) {
			return $post;
		}
		$id        = (int) ( $post->ID ?? $request['id'] ?? 0 );
		$key       = self::writer( $id );
		$requested = $request['content'] ?? '';
		$requested = is_array( $requested ) ? ( $requested['raw'] ?? '' ) : $requested;
		if ( is_string( $requested ) ) {
			$post->post_content = BlockSpans::restoreMaps( $requested, $post->post_content );
		}
		if ( ( self::$restWrites[ $key ] ?? null ) === hash( 'sha256', $post->post_content ) ) {
			return $post;
		}
		$report = new BlockReport();
		try {
			$before             = $id ? (string) get_post_field( 'post_content', $id, 'raw' ) : '';
			$post->post_content = self::sanitizeContent( $post->post_content, $before, false, '', $report, Audience::document( $id ) );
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
	public static function normalize( $block, $source = null, $parent = null ) {
		if ( Audience::inherited( $parent ) ) {
			$block['_so_panels_conditional'] = true;
			if ( '' === Audience::beforeBlock( null, $block, $parent ) ) {
				$block['_so_panels_withheld'] = true;
			}
		}
		if ( ( $block['blockName'] ?? null ) === self::BLOCK_NAME && is_string( $block['attrs']['panelsData'] ?? null ) ) {
			$data = Layout::decode( $block['attrs']['panelsData'] );
			if ( $data !== null ) {
				$block['attrs']['panelsData'] = $data;
			}
		}
		return $block;
	}

	public static function render( $attributes, $content = '', $block = null ) {
		$static = doing_action( 'wpseo_head' );
		$source = (int) ( $block->context['postId'] ?? get_the_ID() );
		if ( ! DocumentAccess::layout( $source, $static ) || ! Audience::layoutAllowed( $attributes, $block ) ) {
			return '';
		}
		$data = Layout::forDisplay( $attributes['panelsData'] ?? null );
		if ( ! $data || ! $data['grids'] || self::$depth >= Layout::MAX_DEPTH ) {
			if ( Audience::contains( $attributes['panelsData'] ?? null ) ) {
				return '';
			}
			return Portable::safe( (string) $content );
		}
		if ( $static ) {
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

	public function render_layout_block( $attributes, $content = null ) {
		$block = func_get_args()[2] ?? null;
		return self::render( $attributes, $content, $block );
	}

	public function maybe_generate_layout_block_css() {
		if ( siteorigin_panels_setting( 'output-css-header' ) !== 'header' ) {
			return;
		}
		// During wp_head a theme may already have changed the global post to
		// the first item in a secondary loop. Use the actual requested page.
		$post = doing_action( 'wp_head' ) ? get_queried_object() : get_post();
		if ( $post instanceof \WP_Post && ! PostPreview::layout( $post->ID ) ) {
			BlockStyles::preload( $post );
		}
	}

	public function override_container( $container ) {
		return Admin::is_block_editor() ? '.editor-styles-wrapper' : $container;
	}

	public static function block( array $doc, array $attrs = array(), bool $conditional = false ): array {
		$portable                = $conditional || Audience::blockRestricted( $attrs ) ? '' : Portable::layout( $doc );
		$attrs['panelsData']     = $doc;
		$attrs['contentPreview'] = $portable;
		// WordPress uses this key order when copying between open editors.
		// Only the stored layout itself determines the order on the server.
		unset( $attrs['soFallback'], $attrs['soLayoutOrder'] );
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
		if ( ! Sources::hasLayout( $content ) && ! Sources::hasLayout( $original ) ) {
			return $data;
		}
		$repaired = BlockSpans::restoreMaps( $original, $content );
		if ( $repaired !== $content ) {
			$content              = $repaired;
			$data['post_content'] = wp_slash( $content );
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
		$import                  = $id ? null : LayoutImport::context( $unfiltered, $original );
		$report                  = new BlockReport();
		self::$saving[ $active ] = true;
		try {
			$report->filtered( $original, $content );
			if ( ! Sources::hasLayout( $content ) || $content === $old || ( $validated && $submitted === $content ) ) {
				return $data;
			}
			$normalized = self::sanitizeContent( $content, $validated ? $submitted : $old, ! current_user_can( 'unfiltered_html' ), $original, $report, Audience::document( $id ), $import );
			Revisions::note( $id, $content, $normalized );
			$data['post_content'] = wp_slash( $normalized );
		} catch ( \InvalidArgumentException $error ) {
			if ( $import ) {
				$import->retain( $error->getMessage() );
			}
			$data['post_content'] = wp_slash( $old );
			Admin::notice( $error->getMessage() );
		} finally {
			if ( $import && $import->needsReview() ) {
				$data['post_status'] = 'draft';
			}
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
			if ( ! is_string( $content ) || ! Sources::hasLayout( $content ) ) {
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

	/** A Premium document rule can change independently of block and widget edits. */
	public static function visibility( $content, $id, $restricted ) {
		if ( ! is_string( $content ) || ! current_user_can( 'edit_post', $id ) ) {
			return $content;
		}
		if ( Sources::hasLayout( $content ) && Sources::blocks( $content ) ) {
			$blocks = parse_blocks( $content );
			$next   = self::map( $blocks, new BlockHistory( $blocks, $blocks, ! $restricted ), false, array(), null, false, (bool) $restricted );
			return BlockSpans::rewrite( $content, $blocks, $next );
		}
		if ( ! siteorigin_panels_setting( 'copy-content' ) || ( $content !== '' && ! preg_match( '/^\s*<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\b(?:so-content|panel-layout)\b/i', $content ) ) ) {
			return $content;
		}
		$data = Layout::validate( Layout::decode( Sources::classic( $id ) ), true );
		return $data ? ( $restricted ? '' : Portable::layout( $data ) ) : $content;
	}

	public static function sanitizeContent( string $content, string $before = '', bool $repair = false, string $original = '', $report = null, bool $conditional = false, $import = null ): string {
		$previous = $before && Sources::hasLayout( $before ) ? parse_blocks( $before ) : array();
		$blocks   = parse_blocks( $content );
		$input    = $repair && $original ? ( $content === $original ? $blocks : parse_blocks( $original ) ) : array();
		$history  = $previous ? new BlockHistory( $previous, $blocks, $conditional ) : null;
		$next     = self::map( $blocks, $history, $repair, $input, $report, false, $conditional, $import );
		return BlockSpans::rewrite( $content, $blocks, $next );
	}

	private static function map( array $blocks, $history = null, bool $repair = false, array $submitted = array(), $report = null, bool $untrusted = false, bool $hidden = false, $import = null ): array {
		foreach ( $blocks as $index => $node ) {
			if ( ( $node['blockName'] ?? '' ) === self::BLOCK_NAME ) {
				list( $old, $priorHidden, $orderSource ) = $history ? $history->next() : array( array(), false, null );
				// Discard editor transport data before comparing unchanged blocks.
				unset( $node['attrs']['soLayoutOrder'], $blocks[ $index ]['attrs']['soLayoutOrder'] );
				if ( $report ) {
					$report->next();
				}
				$attrs = (array) $node['attrs'];
				if ( ! isset( $attrs['panelsData'] ) || $attrs['panelsData'] === array() ) {
					continue;
				}
				if ( $node === $old && $hidden === $priorHidden ) {
					continue;
				}
				$prior = ( $old['blockName'] ?? '' ) === self::BLOCK_NAME ? Layout::decode( $old['attrs']['panelsData'] ?? null ) : null;
				if ( $node === $old && ! $untrusted ) {
					// Parent-only change. Refresh the mirror without migrating the
					// stored layout or calling any widget's update method.
					if ( Layout::validate( $prior, true ) ) {
						$blocks[ $index ]                        = self::block( $prior, $attrs, $hidden );
						$blocks[ $index ]['attrs']['panelsData'] = $attrs['panelsData'];
					}
					continue;
				}
				try {
					$blocks[ $index ] = self::prepareLayout( $attrs, $prior, $orderSource, $repair, $submitted[ $index ] ?? array(), $report, $untrusted, $hidden, $import );
				} catch ( \InvalidArgumentException $error ) {
					if ( ! $import ) {
						throw $error;
					}
					$blocks[ $index ] = $import->retain( $error->getMessage() );
				}
			} elseif ( ! empty( $node['innerBlocks'] ) ) {
				$nextHidden                      = $hidden || Audience::blockRestricted( $node['attrs'] ?? null );
				$blocks[ $index ]['innerBlocks'] = self::map( $node['innerBlocks'], $history, $repair, $submitted[ $index ]['innerBlocks'] ?? array(), $report, $untrusted, $nextHidden, $import );
			}
		}
		return $blocks;
	}

	private static function prepareLayout( array $attrs, $prior, $orderSource, bool $repair, array $submitted, $report, bool $untrusted, bool $hidden, $import ): array {
		$decoded = Layout::decode( $attrs['panelsData'] );
		if ( $import ) {
			// Preserve all original keys. Every widget must still run its own update.
			$orderSource = $decoded;
		}
		$input = Layout::forWrite( $decoded, $prior ?? $orderSource );
		if ( ! $input ) {
			throw new \InvalidArgumentException( __( 'The SiteOrigin layout has missing rows or columns. Please restore the previous version.', 'siteorigin-panels' ) );
		}
		if ( $repair ) {
			$input = BlockInputs::repair( $input, Layout::decode( $submitted['attrs']['panelsData'] ?? null ) );
		}
		unset( $input['sanitize_signature'] );
		if ( $prior === $input && ! $untrusted ) {
			return self::block( $input, $attrs, $hidden );
		}
		$filtered = apply_filters( 'siteorigin_panels_ai_block_layout_pre_save', $input );
		if ( ! is_array( $filtered ) ) {
			// No layout supplied. Keep the author's input and the original
			// trust level, including for callers that require filtering.
			$filtered = $input;
		}
		$limit = $untrusted || $filtered !== $input;
		if ( $report ) {
			$report->start( $filtered );
		}
		$next = Widgets::prepare( $filtered, $prior, $limit, 0, array(), $report, $orderSource );
		return self::block( StyleFields::forSave( $next, $limit, $report ), $attrs, $hidden );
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
		if ( ! is_array( $value ) || ! is_string( $value['content'] ?? null ) || ! Sources::hasLayout( $value['content'] ) ||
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
		// Keep single-argument callers while using core's actual pre-update value.
		$old = func_num_args() > 1 ? func_get_arg( 1 ) : get_option( 'widget_block', array() );
		return self::widgetAreas( $value, $old );
	}

	public function server_side_validation( $prepared_post, $request ) {
		return self::check( $prepared_post, $request );
	}

	public function sanitize_blocks( $block ) {
		return self::map( array( $block ) )[0];
	}

	public function sanitize_block_untrusted( $block ) {
		return self::map( array( $block ), null, false, array(), null, true )[0];
	}

	public static function prepareAbility( array $next, array $old, $post, int $index, array &$kept, array $objects = array() ): array {
		$report = new BlockReport();
		try {
			$data = LayoutChanges::prepare( $next, $old, $post, 'block', $kept, $report, $objects );
			$data = AbilityBlock::stored( $data, $old, $post->ID, $kept );
			$report->snapshot( $data );
			return $data;
		} finally {
			$report->finish( $post->ID, 'ability', $index );
		}
	}

	public function sanitize_block_for_layout_update( $block, $post_id, $block_index, $stored = null, $object_keys = array() ) {
		$attrs = $block['attrs'] ?? array();
		$input = Layout::decode( $attrs['panelsData'] ?? null );
		if ( ! $input ) {
			if ( $input === array() && $this->find_layout_block( $block ) ) {
				BeforeWrite::run( array(), $post_id, 'block', $block_index );
			}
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
