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
		$id     = (int) ( $post->ID ?? $request['id'] ?? 0 );
		$format = $request['format'] ?? null;
		if ( $post instanceof \stdClass && 'post' === ( $post->post_type ?? '' ) && is_string( $format ) && Unwind::theme() ) {
			$post->_siteorigin_unwind_format = sanitize_key( $format );
		}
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
			$save               = new BlockSave( $report, null, Unwind::copyFormat( $id, $format, $post->post_type ?? null ) );
			$post->post_content = $save->content( $post->post_content, $before, false, '', Audience::document( $id ), $id );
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

	public static function block( array $doc, array $attrs = array(), bool $conditional = false, bool $imagePost = false ): array {
		$portable = $conditional || Audience::blockRestricted( $attrs ) ? '' : Portable::layout( $doc );
		if ( $imagePost ) {
			$portable = Unwind::label( $portable );
		}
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
			if ( $import ) {
				$import->inspect();
			} elseif ( ! Sources::hasLayout( $content ) || $content === $old || ( $validated && $submitted === $content ) ) {
				return $data;
			}
			$format     = $postarr['_siteorigin_unwind_format'] ?? $postarr['post_format'] ?? null;
			$save       = new BlockSave( $report, $import, Unwind::copyFormat( $id, $format, $data['post_type'] ?? null ), $unfiltered );
			$restricted = $import ? $import->restricted() : Audience::document( $id );
			$normalized = $save->content( $content, $validated ? $submitted : $old, ! current_user_can( 'unfiltered_html' ), $original, $restricted, $id );
			if ( $import ) {
				$import->complete();
			}
			Revisions::note( $id, $content, $normalized );
			$data['post_content'] = wp_slash( $normalized );
		} catch ( \InvalidArgumentException $error ) {
			if ( $import ) {
				$import->retainDocument( $error->getMessage() );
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
			return BlockSave::visibility( $content, (bool) $restricted, (int) $id );
		}
		if ( ! siteorigin_panels_setting( 'copy-content' ) || ( $content !== '' && ! preg_match( '/^\s*<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\b(?:so-content|panel-layout)\b/i', $content ) ) ) {
			return $content;
		}
		$data = Layout::validate( Layout::decode( Sources::classic( $id ) ), true );
		if ( ! $data || $restricted ) {
			return $data ? '' : $content;
		}
		$copy = Portable::layout( $data );
		return Unwind::copy( $copy, Unwind::copyFormat( (int) $id ) );
	}

	public static function sanitizeContent( string $content, string $before = '', bool $repair = false, string $original = '', $report = null, bool $conditional = false, $import = null ): string {
		$save = new BlockSave( $report, $import );
		return $save->content( $content, $before, $repair, $original, $conditional );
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
		return BlockSave::single( $block, false );
	}

	public function sanitize_block_untrusted( $block ) {
		return BlockSave::single( $block, true );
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
		return UnwindLinks::single( self::block( $data, $attrs ), (int) $post_id );
	}

	public function sanitize_block( $block ) {
		return $this->sanitize_blocks( $block );
	}

	public function find_layout_block( $block ) {
		return is_array( $block ) && ( $block['blockName'] ?? null ) === self::BLOCK_NAME;
	}
}
