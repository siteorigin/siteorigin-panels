<?php
namespace SiteOrigin\Panels;

/** WordPress integration and compatibility methods for existing admin extensions. */
class Admin {
	use EditorRequests;
	use EditorScreen;
	use PostList;

	private static $lock = 0;
	private $observer;
	private $reverted        = array();
	private $passwordChanges = array();

	public static function single() {
		static $controller;
		if ( ! isset( $controller ) ) {
			$controller = new self();
		}
		return $controller;
	}

	public function __construct() {
		WidgetDialog::single();
		BundleInstaller::single();
		Dashboard::single();
		$this->registerEditorRequests();
		$this->registerEditorScreen();
		$this->registerPostList();
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ), 10, 2 );
		add_action( 'rest_api_init', array( Routes::class, 'register' ) );
		add_action( 'check_admin_referer', array( $this, 'checkClassicSave' ), 10, 2 );
		// Indexing callbacks at 11 must see the saved layout and its public copy.
		add_action( 'save_post', array( $this, 'save_post' ) );
		add_action( 'after_switch_theme', array( $this, 'update_home_on_theme_change' ) );
		add_action( 'post_updated', array( Sources::class, 'updated' ), 5, 3 );
		add_action( 'wp_loaded', array( Sources::class, 'preserveBundleLayouts' ), 100 );
		add_action( 'rest_api_init', array( Sources::class, 'preserveBundleLayouts' ), 100 );
		add_action( 'deleted_post_meta', array( Sources::class, 'removed' ), 10, 3 );
		Revisions::single();
		add_filter( 'wp_insert_post_data', array( $this, 'preserveSource' ), 96, 2 );
		add_filter( 'preview_post_link', array( PostPreview::class, 'link' ), 10, 2 );
		add_filter( 'is_protected_meta', array( self::class, 'protectedMeta' ), 10, 3 );
	}

	public function add_meta_boxes() {
		// Keep the zero-argument extension point while accepting the core action's context.
		$args = func_get_args();
		$type = $args[0] ?? null;
		$post = $args[1] ?? null;
		foreach ( $type === null ? Settings::single()->types() : array( $type ) as $target ) {
			Editor::boxes( $target, $post );
		}
	}

	public function render_meta_boxes( $post ) {
		Editor::box( $post );
	}

	private static function layoutKeys(): array {
		return array( 'panels_data', Documents::BACKUP, Sources::ARCHIVED, Rollback::BACKUP, LayoutImport::BACKUP, ClassicMaps::KEY, '_so_layout_revision' );
	}

	private static function reserved( $name ): bool {
		if ( ! is_string( $name ) ) {
			return false;
		}
		$normalized = strtolower( trim( remove_accents( wp_unslash( $name ) ) ) );
		$keys       = self::layoutKeys();
		return in_array( $normalized, $keys, true ) || in_array( sanitize_key( $normalized ), $keys, true );
	}

	public static function protectedMeta( $protected, $key, $type ) {
		return $protected || ( $type === 'post' && self::reserved( $key ) );
	}

	public static function protect( $caps, $cap, $user, $args ) {
		if ( ! in_array( $cap, array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ), true ) ||
			! is_string( $args[1] ?? null ) || $args[1] === '' || in_array( 'do_not_allow', $caps, true ) || user_can( $user, 'unfiltered_html' ) ) {
			return $caps;
		}
		if ( self::reserved( $args[1] ) || self::matchesStoredKey( $args[1] ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * Metadata writes compare names with the column's collation. Ask that
	 * column about both WordPress forms of a field in one indexed lookup.
	 * A layout can be added between checks, including on another site after
	 * switch_to_blog(), so a negative result is never memoized.
	 */
	private static function matchesStoredKey( string $name ): bool {
		global $wpdb;
		$keys  = self::layoutKeys();
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)
				AND meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') LIMIT 1',
				array_merge( array( $name, wp_unslash( $name ) ), $keys )
			)
		);
		// An inconclusive lookup cannot authorize a raw metadata change.
		return $found !== null || (bool) $wpdb->last_error;
	}

	public static function notice( $reason ) {
		if ( get_current_user_id() ) {
			set_transient( 'so_panels_message_' . get_current_user_id(), (string) $reason, 90 );
		}
	}

	public static function notices() {
		$key     = 'so_panels_message_' . get_current_user_id();
		$message = get_transient( $key );
		if ( $message ) {
			delete_transient( $key );
			echo '<div role="alert" class="notice notice-error"><p>', esc_html( $message ), '</p></div>';
		}
	}

	public static function writing(): bool {
		return self::$lock > 0;
	}

	public function with_save_guard( $callback ) {
		++self::$lock;
		try {
			return $callback();
		} finally {
			--self::$lock;
		}
	}

	public static function decode_panels_data( $json ) {
		if ( ! is_string( $json ) ) {
			return null;
		}
		if ( trim( $json ) === 'false' ) {
			// Old Revert to Editor forms used a literal JSON boolean.
			return array( 'widgets' => array() ) + Layout::emptyLayout();
		}
		return Layout::validate( json_decode( $json, true, 256, JSON_BIGINT_AS_STRING ) );
	}

	public static function validate_layout_structure( $layout ) {
		return Layout::validate( $layout );
	}

	public static function kses_deep( $value ) {
		return Widgets::clean( $value );
	}

	public static function double_slash_string( $value ) {
		return is_string( $value ) ? wp_slash( $value ) : $value;
	}

	public static function is_admin() {
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$builder = $screen && ( ( $screen->base === 'post' && in_array( $screen->post_type, Settings::single()->types(), true ) ) ||
			in_array( $screen->base, array( 'widgets', 'customize', 'appearance_page_so_panels_home_page' ), true ) || self::is_block_editor() );
		return (bool) apply_filters( 'siteorigin_panels_is_admin_page', $builder );
	}

	public function is_core_js_widget( $widget ) {
		$classes = array( 'WP_Widget_Text', 'WP_Widget_Custom_HTML' );
		foreach ( array( 'Audio', 'Gallery', 'Image', 'Video' ) as $kind ) {
			$classes[] = 'WP_Widget_Media_' . $kind;
		}
		$classes = apply_filters( 'siteorigin_panels_core_js_widgets', $classes );
		return is_object( $widget ) && method_exists( $widget, 'render_control_template_scripts' ) && in_array( get_class( $widget ), (array) $classes, true );
	}

	public static function is_block_editor() {
		return Editor::isBlock();
	}

	public function enqueue_admin_scripts( $prefix = '', $force = false ) {
		if ( $force || self::is_admin() ) {
			Editor::scripts();
		}
	}

	public function enqueue_admin_styles( $prefix = '', $force = false ) {
		if ( $force || self::is_admin() ) {
			Editor::styles();
		}
	}

	public function get_widgets() {
		return Editor::widgets( true );
	}

	public function widgets_sorter( $a, $b ) {
		return strcasecmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
	}

	public static function get_row_colors() {
		return Editor::colors();
	}

	public function get_current_admin_panels_data() {
		$id = get_the_ID();
		return $id ? Editor::document( $id ) : array();
	}

	public function home_page_saved() {
		return Home::single()->saved();
	}

	public function save_home_page() {
		Home::single()->save();
	}

	public function update_home_on_theme_change() {
		Home::single()->template();
	}

	public function render_form( $widget_class, $instance = array(), $raw = false, $widget_number = '{$id}' ) {
		$instance = Widgets::clean( (array) $instance );
		if ( $raw ) {
			$instance = Compatibility::validation(
				static function () use ( $widget_class, $instance ) {
					return Widgets::update( $widget_class, $instance, $instance, true );
				}
			);
		}
		$form = Widgets::form( $widget_class, $instance );
		if ( $form['prefix'] === '' ) {
			return $form['html'];
		}
		$number = is_scalar( $widget_number ) && preg_match( '/^(?:[a-z0-9_-]+|\{\$id\})\z/i', (string) $widget_number )
			? (string) $widget_number : '{$id}';
		$prefix = 'widgets[' . $number . ']';
		$html   = preg_replace_callback(
			'~(\bname\s*=\s*["\'])(?:' . preg_quote( $form['prefix'], '~' ) . '|widgets\[\d+\])(?=\[)~',
			static function ( $match ) use ( $prefix ) {
				return $match[1] . $prefix;
			},
			$form['html']
		);
		$widget = Widgets::resolve( $widget_class );
		if ( $this->is_core_js_widget( $widget ) ) {
			$html = '<div class="widget-content">' . $html . '</div><input type="hidden" class="id_base" name="id_base" value="' . esc_attr( $widget->id_base ) . '">';
		}
		return $html;
	}

	public function generate_panels_preview( $post_id, $panels_data ) {
		$previous                                    = $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] ?? null;
		$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = true;
		try {
			return self::render_and_restore_post_globals( $post_id, false, $panels_data, $tree, true );
		} finally {
			if ( $previous === null ) {
				unset( $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] );
			} else {
				$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = $previous;
			}
		}
	}

	public static function render_and_restore_post_globals( $post_id = false, $enqueue_css = true, $panels_data = false, &$layout_data = array(), $is_preview = false ) {
		return Html::capture(
			function () use ( $post_id, $enqueue_css, $panels_data, &$layout_data, $is_preview ) {
				echo Plugin::renderer()->render( $post_id, $enqueue_css, $panels_data, $layout_data, $is_preview );
			}
		);
	}

	public function observe_next_process_raw_widgets( $observer ) {
		$this->observer = $observer;
	}

	public function process_raw_widgets( $widgets, $old_widgets = array(), $escape_classes = false, $force = false, $structural_only = false ) {
		$callback       = $this->observer;
		$this->observer = null;
		$out            = array();
		$history        = new WidgetHistory( (array) $old_widgets );
		foreach ( (array) $widgets as $i => $widget ) {
			if ( ! is_array( $widget ) ) {
				continue;
			}
			$meta = Layout::info( $widget );
			$name = Layout::widgetClass( $meta['class'] ?? '' );
			if ( ! $name ) {
				continue;
			}
			$values = Widgets::values( $widget );
			if ( $structural_only ) {
				$resolved = apply_filters( 'siteorigin_panels_widget_class', $name );
			} else {
				// Only the server's explicit read path may skip widget validation.
				$prior    = Widgets::values( $history->previous( $i, $widget ) );
				$resolved = $name;
				$values   = Widgets::update( $name, $values, $prior, ! current_user_can( 'unfiltered_html' ), $resolved, empty( $meta['raw'] ) );
			}
			$name          = Layout::widgetClass( $resolved ) ?: $name;
			$meta['class'] = $escape_classes ? str_replace( '\\', '\\\\', $name ) : $name;
			unset( $meta['raw'] );
			$values['panels_info'] = $meta;
			if ( is_callable( $callback ) ) {
				$callback( $i, $widget, $values );
			}
			$out[ $i ] = $values;
		}
		return $out;
	}

	public static function snapshot( $revision, $post = null ) {
		$context = new EditContext();
		$context->metadata(
			static function () use ( $context, $revision ) {
				self::recordRevision( $context, $revision );
			}
		);
	}

	private static function recordRevision( EditContext $context, int $revision ) {
		$parent = wp_is_post_revision( $revision );
		if ( ! $parent || wp_is_post_autosave( $revision ) || ! empty( $GLOBALS['wp_query']->is_preview ) ||
			metadata_exists( 'post', $revision, '_so_layout_revision' ) ) {
			return;
		}
		// An absent value can mean either a plain page or a lost snapshot.
		// Mark which one to expect before a write can fail. Imported and native
		// revision data takes precedence over today's parent layout.
		$present   = metadata_exists( 'post', $revision, 'panels_data' );
		$hasLayout = $present || metadata_exists( 'post', $parent, 'panels_data' );
		if ( ! $context->current() ) {
			return;
		}
		update_metadata( 'post', $revision, '_so_layout_revision', $hasLayout ? 2 : 1 );
		if ( ! $hasLayout || ! $context->current() ) {
			return;
		}
		if ( ! $present ) {
			$data = get_post_meta( $parent, 'panels_data', true );
			if ( ! is_array( $data ) && ! is_string( $data ) ) {
				return;
			}
			if ( ! $context->current() || ! Documents::snapshot( $revision, $data ) || ! $context->current() ) {
				return;
			}
		}
		if ( ! metadata_exists( 'post', $revision, Sources::ARCHIVED ) && get_post_meta( $parent, Sources::ARCHIVED, true ) && $context->current() ) {
			update_metadata( 'post', $revision, Sources::ARCHIVED, 1 );
		}
		if ( ! $context->current() ) {
			return;
		}
		if ( metadata_exists( 'post', $revision, ClassicMaps::KEY ) && $context->current() ) {
			update_metadata( 'post', $revision, '_so_layout_revision', 3 );
		} else {
			$layout = get_post_meta( $revision, 'panels_data', true );
			$maps   = ClassicMaps::read( $parent, $layout );
			if ( $maps && $context->current() ) {
				// A layout with ambiguous JSON containers requires both fields.
				update_metadata( 'post', $revision, '_so_layout_revision', 3 );
				if ( $context->current() ) {
					ClassicMaps::store( $revision, $layout, $maps );
				}
			}
		}
	}

	public static function restore( $id, $revision ) {
		$context = new EditContext();
		$result  = Documents::restoreRevision( (int) $id, (int) $revision );
		if ( is_wp_error( $result ) && $context->current() ) {
			self::notice( $result->get_error_message() );
		}
		return $result;
	}

	public static function submitted( int $id ): bool {
		return self::editorForm( $id ) && ! Sources::secondary( $id );
	}

	private static function editorForm( int $id ): bool {
		if ( self::$lock || ! $id || ! isset( $_POST['panels_data'] ) || ! is_string( $_POST['_sopanels_nonce'] ?? null ) ||
			( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $id ) ||
			wp_is_post_autosave( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		$nonce = wp_unslash( $_POST['_sopanels_nonce'] );
		return wp_verify_nonce( $nonce, 'so-panels-' . $id ) ||
			( (string) $id === ( $_POST['post_ID'] ?? null ) && wp_verify_nonce( $nonce, 'save' ) );
	}

	private static function formConflict( int $id, array $change = array() ): string {
		$lock = EditContext::lockError( $id );
		if ( $lock ) {
			return $lock->get_error_message();
		}
		if ( isset( $_POST['so_panels_document_version'] ) ) {
			$before = $_POST['so_panels_document_version'];
			$now    = Drafts::version( $id );
			if ( $before !== $now && $change !== array( get_current_user_id(), $before, $now ) ) {
				return __( 'This layout changed in another editor. The newer layout was kept.', 'siteorigin-panels' );
			}
		}
		return '';
	}

	/** Stop before core updates the title, applies metadata and takes the lock back. */
	public function checkClassicSave( $action, $valid ) {
		if ( ! $valid || ( $_POST['action'] ?? null ) !== 'editpost' || ! isset( $_POST['panels_data'] ) ) {
			return;
		}
		$id = Layout::positiveInt( $_POST['post_ID'] ?? null );
		if ( ! $id || $action !== 'update-post_' . $id || PostPreview::requested( $id ) || ! self::editorForm( $id ) ) {
			return;
		}
		unset( $this->passwordChanges[ $id ] );
		$reason = self::formConflict( $id );
		if ( $reason ) {
			wp_die(
				esc_html( $reason ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}
		// Core writes the post before save_post runs. Recognize just the transition
		// this form requested, keeping the layout and Premium rules in both versions.
		if ( isset( $_POST['so_panels_document_version'] ) && is_string( $_POST['post_password'] ?? null ) ) {
			$clear = in_array( $_POST['visibility'] ?? '', array( 'public', 'private' ), true );
			$next  = $clear ? '' : wp_unslash( $_POST['post_password'] );
			if ( $next !== get_post_field( 'post_password', $id, 'raw' ) ) {
				$this->passwordChanges[ $id ] = array( get_current_user_id(), $_POST['so_panels_document_version'], Drafts::version( $id, $next ) );
			}
		}
	}

	/** The classic editor also submits a hidden, possibly stale, content field. */
	public function preserveSource( $data, $postarr ) {
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! self::submitted( $id ) ) {
			return $data;
		}
		if ( is_string( $_POST['panels_data'] ) && trim( wp_unslash( $_POST['panels_data'] ) ) === 'false' ) {
			// Retain core's already filtered editor content until the previous layout is backed up.
			$this->reverted[ $id ] = wp_unslash( $data['post_content'] );
		}
		$data['post_content'] = wp_slash( get_post_field( 'post_content', $id, 'raw' ) );
		return $data;
	}

	public function save_post( $post_id ) {
		if ( ! self::submitted( $post_id ) || ! is_string( $_POST['panels_data'] ) || PostPreview::requested( $post_id ) ) {
			return;
		}
		$raw    = wp_unslash( $_POST['panels_data'] );
		$intent = is_string( $_POST['so_panels_intent'] ?? null ) ? sanitize_key( wp_unslash( $_POST['so_panels_intent'] ) ) : '';
		try {
			$change = $this->passwordChanges[ $post_id ] ?? array();
			unset( $this->passwordChanges[ $post_id ] );
			$reason = self::formConflict( $post_id, $change );
			if ( $reason ) {
				self::notice( $reason );
				return;
			}
			if ( trim( $raw ) === 'false' ) {
				$result = Documents::write( $post_id, null, $this->reverted[ $post_id ] ?? null, true );
			} else {
				$result = $this->save( $post_id, json_decode( $raw, true, 256, JSON_BIGINT_AS_STRING ), $intent, $raw );
			}
			if ( is_wp_error( $result ) ) {
				self::notice( $result->get_error_message() );
				return;
			}
			if ( ! empty( $_POST['so_panels_autosave_token'] ) ) {
				Drafts::clear( $post_id, $_POST['so_panels_autosave_token'] );
			}
			if ( ( $_POST['so_live_editor'] ?? '' ) === '1' && siteorigin_panels_setting( 'live-editor-quick-link-close-after' ) ) {
				$this->returnFromEditor( $post_id );
			}
		} catch ( \InvalidArgumentException $error ) {
			self::notice( $error->getMessage() );
		} finally {
			unset( $this->reverted[ $post_id ] );
		}
	}

	public function save( $id, $input, string $intent = '', $source = null ) {
		$post = get_post( $id );
		if ( ! $post || ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'cannot_edit', __( 'You cannot edit this post.', 'siteorigin-panels' ) );
		}
		$lock = EditContext::lockError( $post->ID );
		if ( $lock ) {
			return $lock;
		}
		$stored = get_post_meta( $id, 'panels_data', true );
		if ( Sources::secondary( $post, $stored ) ) {
			return new \WP_Error( 'so_block_document', __( 'This page is edited with blocks. Recover its older layout as a draft from Page Builder tools.', 'siteorigin-panels' ) );
		}
		if ( ! Layout::forWrite( $input, $stored ) ) {
			throw new \InvalidArgumentException( __( 'The saved layout was kept because the submitted layout was incomplete.', 'siteorigin-panels' ) );
		}
		$context   = new EditContext();
		$version   = Documents::reviewVersion( $id );
		$prepared  = Widgets::prepare( $input, $stored );
		$filtered  = apply_filters( 'siteorigin_panels_ai_layout_pre_save', $prepared, $post, $id );
		$generated = $filtered !== $prepared;
		if ( $generated ) {
			$prepared = Widgets::fromFilter( $filtered, $prepared );
		}
		if ( $intent !== 'block' && siteorigin_panels_setting( 'sidebars-emulator' ) ) {
			$prepared['widgets'] = Sidebars::single()->generate_sidebar_widget_ids( $prepared['widgets'], $id );
		}
		$prepared = StyleFields::forSave( $prepared, $generated );
		$data     = apply_filters( 'siteorigin_panels_data_pre_save', $prepared, $post, $id );
		if ( $prepared !== $data ) {
			$data = StyleFields::single()->remove_invalid_styles( $data );
			$data = $generated ? Widgets::fromFilter( $data, $prepared ) : Widgets::prepare( $data, $prepared );
		}
		do_action( 'siteorigin_panels_ai_layout_saved_pre', $data, $post, $id );
		$convert = in_array( $intent, array( 'block', 'classic' ), true );
		$content = null;
		if ( $source === null ) {
			$source = ClassicMaps::source( $stored, ClassicMaps::read( $id, $stored ) );
		}
		$maps = ClassicMaps::capture( $data, $source );
		if ( $intent === 'block' ) {
			$block                        = Blocks::block( $data, array(), Audience::document( $id ) );
			$block['attrs']['panelsData'] = ClassicMaps::apply( $data, $maps );
			$content                      = UnwindLinks::serialize( $block, $id );
		} elseif ( $intent === 'classic' ) {
			if ( Audience::document( $id ) || Audience::contains( $data ) ) {
				throw new \InvalidArgumentException( __( 'Keep this layout in Page Builder or in a Layout block to preserve its visibility rules.', 'siteorigin-panels' ) );
			}
			if ( PortableBlocks::contains( $data ) ) {
				throw new \InvalidArgumentException( PortableBlocks::notice() );
			}
			$content = ( new Mirror( $data ) )->html( $id );
		} elseif ( siteorigin_panels_setting( 'copy-content' ) ) {
			$content = new Mirror( $data );
		}
		if ( ! $context->current() || $version !== Documents::reviewVersion( $id ) ) {
			return new \WP_Error( 'so_write_stale', __( 'This layout changed in another editor. The newer layout was kept.', 'siteorigin-panels' ) );
		}
		$saved = Documents::write( $id, $convert ? null : $data, $content, $convert || ( ! $stored && $post->post_content !== '' ), $intent === 'block', false, $maps );
		if ( is_wp_error( $saved ) ) {
			throw new \InvalidArgumentException( $saved->get_error_message() );
		}
		do_action( 'siteorigin_panels_save_post', $id, $data );
		return $data;
	}

	public function copy_content_to_post( $post, $post_id, $panels_data ) {
		if ( ! siteorigin_panels_setting( 'copy-content' ) || Sources::secondary( $post_id ) || ! Layout::validate( $panels_data, true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		return $this->with_save_guard(
			function () use ( $post, $post_id, $panels_data ) {
				$copy = new Mirror( $panels_data );
				if ( $post instanceof \WP_Post && $post->ID === (int) $post_id ) {
					$post->post_content = $copy->html( $post_id );
				}
				return $copy->store( $post_id );
			}
		);
	}
}
