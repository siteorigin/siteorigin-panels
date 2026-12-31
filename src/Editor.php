<?php
namespace SiteOrigin\Panels;

/** The same client edits a post, a layout block and a nested widget. */
final class Editor {
	const SCRIPT               = 'so-panels-admin';
	const BLOCK                = 'siteorigin-panels/layout-block';
	private static $configured = false;
	private static $styled     = false;

	/** Bundle 1 defines the same base file constant but has no shared canvas CSS. */
	public static function bundleCss(): string {
		if ( ! defined( 'SOW_BUNDLE_BASE_FILE' ) || ! is_readable( dirname( SOW_BUNDLE_BASE_FILE ) . '/assets/front.css' ) ) {
			return '';
		}
		return plugins_url( 'assets/front.css', SOW_BUNDLE_BASE_FILE );
	}

	public static function register() {
		add_action( 'init', array( self::class, 'assets' ), 30 );
		add_action( 'init', array( Patterns::class, 'register' ), 32 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'admin' ) );
		add_action( 'customize_controls_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'blockAttributes' ), 0 );
		add_action( 'enqueue_block_assets', array( self::class, 'canvas' ) );
		add_filter( 'use_block_editor_for_post', array( self::class, 'choose' ), 20, 2 );
	}

	/** Run before core registers deprecated block versions. The first SiteOrigin host supplies this file. */
	public static function blockAttributes() {
		$handle = 'siteorigin-block-attributes-v1';
		$core   = wp_scripts()->registered['wp-blocks'] ?? null;
		if ( ! $core || in_array( $handle, $core->deps, true ) ) {
			return;
		}
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, siteorigin_panels_url( 'assets/block-attributes.js' ), array( 'wp-hooks' ), self::version( 'block-attributes.js' ) );
		}
		$core->deps[] = $handle;
	}

	public static function assets() {
		$deps = array(
			'wp-element',
			'wp-components',
			'wp-blocks',
			'wp-block-editor',
			'wp-rich-text',
			'wp-data',
			'wp-i18n',
			'wp-api-fetch',
			'wp-hooks',
			'wp-dom-ready',
			'wp-plugins',
			'wp-notices',
		);
		if ( wp_script_is( 'wp-block-serialization-default-parser', 'registered' ) ) {
			$deps[] = 'wp-block-serialization-default-parser';
		}
		if ( wp_script_is( 'sowb-editor', 'registered' ) ) {
			$deps[] = 'sowb-editor';
		}
		wp_register_script( self::SCRIPT, siteorigin_panels_url( 'assets/editor.js' ), $deps, self::version( 'editor.js' ), true );
		wp_register_script( 'so-panels-seo-compat', false, array( self::SCRIPT ), SITEORIGIN_PANELS_VERSION, true );
		wp_set_script_translations( self::SCRIPT, 'siteorigin-panels', dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/lang' );
		wp_register_style( self::SCRIPT, siteorigin_panels_url( 'assets/editor.css' ), array( 'wp-components', 'dashicons' ), self::version( 'editor.css' ) );
		wp_register_style( 'siteorigin-panels-front', siteorigin_panels_url( 'assets/front.css' ), array(), self::version( 'front.css' ) );
		Styles::register_scripts();
	}

	public static function version( string $file ): string {
		$path = dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/assets/' . $file;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && is_file( $path ) ) {
			return (string) filemtime( $path );
		}
		return SITEORIGIN_PANELS_VERSION;
	}

	public static function choose( $allowed, $post ) {
		if ( ! $allowed || ! $post || ! in_array( $post->post_type, Settings::single()->types(), true ) ) {
			return $allowed;
		}
		if ( Sources::secondary( $post ) ) {
			return $allowed;
		}
		if ( ( isset( $_GET['siteorigin_panels'] ) || isset( $_GET['siteorigin-page-builder'] ) ) && current_user_can( 'edit_post', $post->ID ) ) {
			return false;
		}
		if ( ( $GLOBALS['pagenow'] ?? '' ) === 'post-new.php' && ! isset( $_GET['block-editor'] ) &&
			siteorigin_panels_setting( 'use-classic' ) && ! Sources::hasBlocks( $post->post_content ) ) {
			return false;
		}
		// Existing classic content keeps its source of truth. Conversions require explicit intent.
		if ( get_post_meta( $post->ID, 'panels_data', true ) ) {
			return false;
		}
		return $allowed;
	}

	public static function boxes( $type, $post = null ) {
		if ( ! in_array( $type, Settings::single()->types(), true ) || self::isBlock() ) {
			return;
		}
		add_meta_box(
			'siteorigin-panels-metabox',
			__( 'Page Builder', 'siteorigin-panels' ),
			array( Admin::single(), 'render_meta_boxes' ),
			$type,
			'normal',
			'high',
			array( '__back_compat_meta_box' => true )
		);
	}

	/** A template provider may attach rows to a new instance before the first save. */
	public static function document( $id ) {
		$stored = get_post_meta( $id, 'panels_data', true );
		$doc    = $stored === '' ? array() : Layout::decode( $stored );
		if ( $doc === null ) {
			// Pass through unreadable source so the editor can offer recovery.
			return $stored;
		}
		$filtered = apply_filters( 'siteorigin_panels_data', $doc, $id );
		return $filtered ?: ( $doc ?: Layout::emptyLayout() );
	}

	public static function box( $post ) {
		if ( Sources::secondary( $post ) ) {
			echo '<p>', esc_html__( 'This post uses WordPress blocks. Its older Page Builder layout is still available.', 'siteorigin-panels' ),
				' <a href="', esc_url( Tools::link( $post->ID ) ), '">', esc_html__( 'Review recovery options', 'siteorigin-panels' ), '</a></p>';
			return;
		}
		$document = self::document( $post->ID );
		do_action( 'siteorigin_panels_before_interface' );
		wp_nonce_field( 'so-panels-' . $post->ID, '_sopanels_nonce', false );
		printf( '<input type="hidden" name="so_panels_document_version" value="%s">', esc_attr( Drafts::version( (int) $post->ID ) ) );
		self::mount( 'panels_data', ClassicMaps::editor( $post->ID, $document ), 'data-so-post' );
		do_action( 'siteorigin_panels_metabox_end' );
		// Keep classic analysis in sync with the editor without running forms or queries.
		if ( apply_filters( 'siteorigin_panels_add_preview_content', true ) && is_array( $document ) && ! empty( $document['grids'] ) && ! Audience::document( (int) $post->ID ) ) {
			$preview = Portable::layout( $document );
			if ( $preview !== '' ) {
				echo '<textarea class="siteorigin-panels-preview-content" hidden disabled>', esc_textarea( $preview ), '</textarea>';
			}
		}
	}

	public static function mount( string $name, $data, string $context = '', $supports = null ) {
		$encoded = is_string( $data ) ? $data : wp_json_encode( $data );
		if ( $encoded === false ) {
			$encoded = 'null';
		}
		$order = Layout::order( $data );
		printf(
			'<div data-so-builder %s%s%s><textarea hidden disabled name="%s">%s</textarea></div>',
			in_array( $context, array( 'data-so-post', 'data-so-home', 'data-so-nested' ), true ) ? $context : '',
			$order ? Html::attributes( array( 'data-so-order' => wp_json_encode( $order ) ) ) : '',
			$supports === null ? '' : Html::attributes( array( 'data-builder-supports' => wp_json_encode( $supports, JSON_HEX_AMP | JSON_HEX_TAG ) ) ),
			esc_attr( $name ),
			esc_textarea( $encoded )
		);
	}

	public static function isBlock(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && $screen->is_block_editor();
	}

	/** The shortcut is scoped to enabled post types. It does not control block availability. */
	public static function settings( $post ): array {
		$options                           = siteorigin_panels_setting();
		$screen                            = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$type                              = $screen->id ?? ( $post->post_type ?? '' );
		$enabled                           = in_array( $type, Settings::single()->types(), true ) && ! empty( $options['layout-block-quick-add'] );
		$options['layout-block-quick-add'] = (bool) apply_filters( 'siteorigin_layout_block_show_add_button', $enabled );
		return $options;
	}

	public static function admin( $hook ) {
		if ( ! is_string( $hook ) || ! get_current_screen() || self::isBlock() ) {
			return;
		}
		// Run during the normal enqueue phase so the conflict manager can
		// still remove assets. Respect removal of either legacy callback.
		$admin   = Admin::single();
		$scripts = has_action( 'admin_print_scripts-' . $hook, array( $admin, 'enqueue_admin_scripts' ) );
		$styles  = has_action( 'admin_print_styles-' . $hook, array( $admin, 'enqueue_admin_styles' ) );
		if ( ( $scripts === false && $styles === false ) || ! Admin::is_admin() ) {
			return;
		}
		if ( $scripts !== false ) {
			self::scripts();
		}
		if ( $styles !== false ) {
			self::styles();
		}
	}

	public static function canvas() {
		if ( is_admin() && self::isBlock() ) {
			wp_enqueue_style( self::SCRIPT );
			wp_enqueue_style( 'siteorigin-panels-front' );
		}
	}

	/** The sandbox inherits neither global theme rules nor the font faces printed by core in wp_head. */
	private static function themeCss(): string {
		$css = function_exists( 'wp_get_global_stylesheet' ) ? (string) wp_get_global_stylesheet() : '';
		if ( function_exists( 'wp_print_font_faces' ) ) {
			$markup = Html::capture( 'wp_print_font_faces' );
			if ( preg_match_all( '~<style\b[^>]*>([^<]*)</style>~i', $markup, $matches ) ) {
				$css .= "\n" . implode( "\n", $matches[1] );
			}
		}
		return $css;
	}

	public static function enqueue() {
		self::scripts();
		self::styles();
	}

	public static function styles() {
		if ( self::$styled || ! wp_style_is( self::SCRIPT, 'registered' ) ) {
			return;
		}
		self::$styled = true;
		if ( wp_style_is( 'sowb-editor', 'registered' ) ) {
			wp_enqueue_style( 'sowb-editor' );
		}
		wp_enqueue_style( self::SCRIPT );
		do_action( 'siteorigin_panel_enqueue_admin_styles' );
	}

	public static function styleContext( $post ): array {
		$id  = $post instanceof \WP_Post ? $post->ID : 0;
		$doc = $id ? self::document( $id ) : Layout::emptyLayout();
		return array(
			'builderType'     => $id ? apply_filters( 'siteorigin_panels_post_builder_type', 'editor_attached', $post, $doc ) : 'editor_attached',
			'builderSupports' => $id ? (object) apply_filters( 'siteorigin_panels_builder_supports', array(), $post, $doc ) : (object) array(),
		);
	}

	public static function scripts() {
		if ( self::$configured || ! wp_script_is( self::SCRIPT, 'registered' ) ) {
			return;
		}
		self::$configured = true;
		global $post;
		$id = $post instanceof \WP_Post ? $post->ID : 0;
		// Core requires upload_files even to query the media picker. Keep
		// URL and existing media settings usable for more limited roles.
		$media = current_user_can( 'upload_files' );
		if ( $media ) {
			wp_enqueue_media();
		}
		if ( wp_script_is( 'sowb-editor', 'registered' ) ) {
			wp_enqueue_script( 'sowb-editor' );
		}
		// The palette is optional. Older block editors and Classic use the
		// same bundle and must still load without a wp-commands registration.
		if ( self::isBlock() && in_array( get_current_screen()->base, array( 'post', 'site-editor' ), true ) && wp_script_is( 'wp-commands', 'registered' ) ) {
			$script = wp_scripts()->registered[ self::SCRIPT ];
			if ( ! in_array( 'wp-commands', $script->deps, true ) ) {
				$script->deps[] = 'wp-commands';
			}
		}
		wp_enqueue_script( self::SCRIPT );
		$styles  = array();
		$groups  = array();
		$layouts = array();
		$context = self::styleContext( $post );
		foreach ( array( 'row', 'cell', 'widget' ) as $scope ) {
			$styles[ $scope ] = StyleFields::fields( $scope, $id, $context );
			$groups[ $scope ] = StyleFields::groups( $scope, $id, $context );
		}
		foreach ( Library::catalog( '', (int) $id ) as $key => $layout ) {
			if ( is_array( $layout ) ) {
				$layouts[ $key ] = array(
					'name'        => $layout['name'] ?? $key,
					'description' => $layout['description'] ?? '',
				);
			}
		}
		$actions = apply_filters(
			'siteorigin_panels_contextual_menu_actions',
			array(
				'row'    => array(),
				'widget' => array(),
			)
		);
		$config  = $context + Library::single()->menu( $layouts ) + EditorDefaults::columnCount() + array(
			'postId'                => $id,
			'documentVersion'       => $id && current_user_can( 'edit_post', $id ) ? Drafts::version( (int) $id ) : '',
			'seo'                   => Compatibility::seo(),
			'widgets'               => self::widgets(),
			'canUpload'             => $media,
			'mediaWidgets'          => (object) EditorDefaults::mediaWidgets(),
			'postLoop'              => LoopQuery::presets(),
			'styles'                => $styles,
			'styleFormTypes'        => StyleFields::formTypes( $styles ),
			'styleGroups'           => $groups,
			'measurements'          => self::measurements(),
			'rowColors'             => self::colors(),
			'contextualActions'     => $actions,
			'settings'              => self::settings( $post ),
			'layoutBuilderSupports' => has_filter( 'siteorigin_panels_layout_builder_supports' ),
			'directoryEnabled'      => LayoutDirectory::enabled(),
			'ajaxUrl'               => admin_url( 'admin-ajax.php' ),
			'legacyOptions'         => EditorDefaults::options( $actions ) + array(
				'user'                      => get_current_user_id(),
				'ajaxurl'                   => add_query_arg( '_panelsnonce', wp_create_nonce( 'panels_action' ), admin_url( 'admin-ajax.php' ) ),
				'text_widget'               => apply_filters( 'siteorigin_panels_text_widget_class', Widgets::registered( 'SiteOrigin_Widget_Editor_Widget' ) ? 'SiteOrigin_Widget_Editor_Widget' : 'WP_Widget_Text' ),
				'widget_dialog_tabs'        => apply_filters( 'siteorigin_panels_widget_dialog_tabs', array() ),
				'row_layouts'               => apply_filters( 'siteorigin_panels_row_layouts', array() ),
				'directory_enabled'         => LayoutDirectory::enabled(),
				'copy_content'              => siteorigin_panels_setting( 'copy-content' ),
				'instant_open'              => siteorigin_panels_setting( 'instant-open-widgets' ),
				'live_editor_inline_styles' => (bool) siteorigin_panels_setting( 'inline-styles' ),
				'liveEditor'                => LiveEditor::url( $post ),
				'previewUrl'                => add_query_arg( '_panelsnonce', wp_create_nonce( 'layout-block-preview' ), admin_url( 'admin-ajax.php' ) ),
				'cache'                     => (object) array(),
			),
			'nonce'                 => wp_create_nonce( 'so-panels-admin' ),
			'previewThemeCss'       => self::themeCss(),
			'previewStyles'         => array_values(
				array_unique(
					array_filter(
						apply_filters(
							'siteorigin_panels_preview_styles',
							array( get_stylesheet_uri(), siteorigin_panels_url( 'assets/front.css' ), self::bundleCss() )
						)
					)
				)
			),
		);
		$slider  = StyleFields::sliderFields( $styles, $id, $context );
		if ( $slider ) {
			$config['styleOverrides']['layout_slider_builder'] = $slider;
		}
		// The legacy setting controls new insertions. Widgets::registered()
		// can still resolve saved instances without adding them to the picker.
		$dormant = array_diff_key( Historic::WIDGETS, $config['widgets'] );
		if ( $dormant && class_exists( 'SiteOrigin_Panels_Widget', false ) ) {
			$names = Historic::names();
			foreach ( $dormant as $class => $slug ) {
				if ( class_exists( $class, false ) ) {
					$config['historicWidgets'][ $class ] = $names[ $slug ];
				}
			}
		}
		if ( Compatibility::optionFields() ) {
			wp_enqueue_script( 'jquery-ui-tabs' );
			$config['widgetFormAjax'] = array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'siteorigin-widget-input' ),
			);
		} elseif ( self::additionalWidgetFields() ) {
			// An in_widget_form extension may be registered only in wp-admin.
			// Native editors request just the extra fields for the open instance.
			$config['widgetExtensionAjax'] = array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'siteorigin-widget-input' ),
			);
		}
		if ( $id && current_user_can( 'edit_post', $id ) && in_array( $post->post_type, Settings::single()->types(), true ) ) {
			if ( ! in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) && ! wp_is_post_revision( $id ) ) {
				$config['toolsUrl'] = Tools::link( $id );
			}
			if ( Sources::secondary( $post ) ) {
				$config['legacyLayout'] = array(
					'toolsUrl'  => Tools::link( $id ),
					'editorUrl' => get_edit_post_link( $id, 'raw' ),
				);
			}
		}
		if ( $id && current_user_can( 'edit_post', $id ) ) {
			if ( self::isBlock() && get_current_screen()->base === 'post' && $post->post_status !== 'auto-draft' ) {
				$config['postRoute'] = rest_get_route_for_post( $post );
				if ( ! Sources::hasLayout( $post->post_content ) ) {
					$config['firstLayout'] = true;
				}
			}
			$orders = self::layoutOrders( $post->post_content );
			if ( $orders ) {
				$config['layoutOrders'] = $orders;
			}
		}
		$config = apply_filters( 'siteorigin_panels_editor_config', $config );
		$json   = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( $json !== false ) {
			wp_add_inline_script(
				self::SCRIPT,
				'window.SiteOriginPanelsConfig=' . $json . ';' .
				'window.panelsOptions=Object.assign({widgets:window.SiteOriginPanelsConfig.widgets},window.SiteOriginPanelsConfig.legacyOptions,window.panelsOptions);',
				'before'
			);
		}
		if ( self::isBlock() && function_exists( 'aioseo' ) ) {
			$builders = aioseo()->standalone->pageBuilderIntegrations ?? null;
			$legacy   = is_array( $builders ) ? ( $builders['siteorigin'] ?? null ) : null;
			if ( is_object( $legacy ) ) {
				// The native Gutenberg analyzer already covers this document.
				remove_action( 'siteorigin_panel_enqueue_admin_scripts', array( $legacy, 'enqueue' ) );
			}
		}
		do_action( 'siteorigin_panel_enqueue_admin_scripts' );
		WidgetControls::setup();
	}

	/** Avoid running every provider against every registered widget at startup.
	 * ACF already advertises matching field groups. Polylang's administration
	 * callback explicitly limits its chooser to sidebars and the Customizer.
	 */
	private static function additionalWidgetFields(): bool {
		global $wp_filter;
		if ( ! has_action( 'in_widget_form' ) ) {
			return false;
		}
		foreach ( $wp_filter['in_widget_form']->callbacks as $handlers ) {
			foreach ( $handlers as $handler ) {
				$callback = $handler['function'];
				if ( 'widgetopts_in_widget_form' === $callback ) {
					continue;
				}
				if ( is_array( $callback ) && is_object( $callback[0] ) ) {
					$class = get_class( $callback[0] );
					if ( ( 'acf_form_widget' === $class && 'edit_widget' === $callback[1] ) ||
						( 'PLL_Admin_Filters_Widgets_Options' === $class && 'in_widget_form' === $callback[1] ) ) {
						continue;
					}
				}
				return true;
			}
		}
		return false;
	}

	/** Hints belong to the serialized entity, never to an expanded block tree. */
	public static function layoutOrders( string $body ): array {
		if ( ! Sources::hasLayout( $body ) ) {
			return array();
		}
		$orders = array();
		self::orders( parse_blocks( $body ), $orders );
		return array_filter( $orders ) ? $orders : array();
	}

	/** Match the client block traversal, including empty slots before any keyed layout. */
	private static function orders( array $blocks, array &$orders ) {
		foreach ( $blocks as $block ) {
			if ( ( $block['blockName'] ?? null ) === self::BLOCK ) {
				$attrs = $block['attrs'] ?? array();
				$order = Layout::order( $attrs['panelsData'] ?? null );
				$entry = $order ? array( 'order' => $order ) : null;
				if ( $entry && is_string( $attrs['builder_id'] ?? null ) ) {
					$entry['builderId'] = $attrs['builder_id'];
				}
				$orders[] = $entry;
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				self::orders( $block['innerBlocks'], $orders );
			}
		}
	}

	public static function widgets( bool $includeDescriptors = false ): array {
		global $wp_widget_factory;
		$catalog = array();
		$classes = array();
		foreach ( $wp_widget_factory->widgets as $key => $widget ) {
			// Older catalog integrations may supply name/options objects.
			// Only real widget instances are usable by the editor.
			$live = $widget instanceof \WP_Widget && ! empty( $widget->id_base );
			if ( ! $live && ( ! $includeDescriptors || ! is_object( $widget ) || ! is_string( $widget->name ?? null ) ) ) {
				continue;
			}
			$bundle = is_a( $widget, 'SiteOrigin_Widget' );
			$custom = strpos( get_class( $widget ), 'SiteOrigin_Panels_' ) === 0;
			$id     = Widgets::catalogKey( $key, $widget );
			if ( $live ) {
				$classes[ $id ] = get_class( $widget );
			}
			$title          = wp_strip_all_tags( (string) $widget->name ) ?: __( 'Untitled Widget', 'siteorigin-panels' );
			$catalog[ $id ] = array(
				'class'          => $id,
				'name'           => $title,
				'title'          => $title,
				'installed'      => true,
				'id_base'        => $live ? $widget->id_base : '',
				'description'    => wp_strip_all_tags( (string) ( $widget->widget_options['description'] ?? '' ) ),
				'groups'         => $widget->widget_options['panels_groups'] ?? array( $bundle || $custom ? 'siteorigin' : 'wordpress' ),
				'icon'           => $widget->widget_options['panels_icon'] ?? 'dashicons-screenoptions',
				'isBundle'       => $bundle,
				'acf'            => $live && AdvancedFields::groups( $widget->id_base ),
				'formExtensions' => Compatibility::optionFields(),
			);
			foreach ( array( 'panels_title', 'panels_title_check_sub_fields' ) as $option ) {
				if ( isset( $widget->widget_options[ $option ] ) ) {
					$catalog[ $id ][ $option ] = $widget->widget_options[ $option ];
				}
			}
		}
		$filtered = (array) apply_filters( 'siteorigin_panels_widgets', $catalog );
		foreach ( $filtered as $id => $entry ) {
			if ( ! is_array( $entry ) ) {
				unset( $filtered[ $id ] );
				continue;
			}
			// Older extensions rename a widget through title. Newer ones use name.
			$title = $entry['title'] ?? '';
			if ( ! $title || $title === ( $catalog[ $id ]['title'] ?? null ) ) {
				$title = $entry['name'] ?? $title;
			}
			$label                    = is_scalar( $title ) ? wp_strip_all_tags( (string) $title ) : '';
			$filtered[ $id ]['name']  = $label;
			$filtered[ $id ]['title'] = $label;
			// PHP compares the actual class case-insensitively, but factory
			// aliases and entries supplied by filters are exact names only.
			// Anonymous classes can contain paths and have no portable ID.
			if ( ( $classes[ $id ] ?? null ) !== $id ) {
				$class                              = Layout::widgetClass( $classes[ $id ] ?? null );
				$filtered[ $id ]['registeredClass'] = $class !== '' ? $class : false;
			}
		}
		uasort( $filtered, array( Admin::single(), 'widgets_sorter' ) );
		return $filtered;
	}

	/** Retain the order chosen by style filters, including the default unit. */
	private static function measurements(): array {
		$items = array();
		foreach ( StyleFields::single()->measurements_list() as $unit ) {
			if ( is_string( $unit ) && preg_match( '/^(?:[a-z]+|%)\z/i', $unit ) && ! in_array( $unit, $items, true ) ) {
				$items[] = $unit;
			}
		}
		return $items;
	}

	public static function colors(): array {
		$base = array(
			1 => array(
				'name'  => __( 'Blue', 'siteorigin-panels' ),
				'color' => '#2271b1',
			),
			2 => array(
				'name'  => __( 'Coral', 'siteorigin-panels' ),
				'color' => '#bc4b4b',
			),
			3 => array(
				'name'  => __( 'Violet', 'siteorigin-panels' ),
				'color' => '#7552ac',
			),
			4 => array(
				'name'  => __( 'Green', 'siteorigin-panels' ),
				'color' => '#168253',
			),
			5 => array(
				'name'  => __( 'Gold', 'siteorigin-panels' ),
				'color' => '#9b690c',
			),
		);
		foreach ( $base as &$item ) {
			$item += array(
				'active'   => $item['color'],
				'inactive' => $item['color'],
			);
		}
		unset( $item );
		return (array) apply_filters( 'siteorigin_panels_admin_row_colors', $base );
	}

	public static function state( $states, $post ) {
		if ( siteorigin_panels_setting( 'admin-post-state' ) &&
			( Sources::classic( $post->ID ) || Sources::hasLayout( $post->post_content ) ) ) {
			$states['siteorigin-panels'] = __( 'Page Builder', 'siteorigin-panels' );
		}
		return $states;
	}
}
