<?php
namespace SiteOrigin\Panels;

/** Keep the same columns on full loads and WordPress Quick Edit responses. */
trait PostList {
	private $listEnqueued = false;

	private function registerPostList() {
		add_action( 'admin_init', array( $this, 'admin_init_widget_count' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'listAssets' ) );
		add_action( 'admin_print_scripts-edit.php', array( $this, 'footer_column_css' ) );
		add_action( 'admin_print_scripts-edit.php', array( $this, 'add_panels_add_new_button' ) );
		add_filter( 'display_post_states', array( $this, 'add_panels_post_state' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( SITEORIGIN_PANELS_BASE_FILE ), array( $this, 'plugin_action_links' ) );
	}

	public function admin_init_widget_count() {
		if ( ! siteorigin_panels_setting( 'admin-widget-count' ) ) {
			return;
		}
		foreach ( Settings::single()->types() as $type ) {
			add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'add_custom_column' ) );
			add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'display_custom_column' ), 10, 2 );
		}
	}

	public function add_custom_column( $columns ) {
		if ( ! is_array( $columns ) || isset( $columns['panels'] ) ) {
			return $columns;
		}
		$label  = __( 'Page Builder', 'siteorigin-panels' );
		$output = array();
		foreach ( $columns as $key => $value ) {
			if ( $key === 'comments' ) {
				$output['panels'] = $label;
			}
			$output[ $key ] = $value;
		}
		return $output + array( 'panels' => $label );
	}

	private static function total( $data ): int {
		$doc = Layout::validate( Layout::decode( $data ), true );
		return count( $doc['widgets'] ?? array() );
	}

	private static function blockTotal( array $items, int $depth = 0 ): int {
		$count = 0;
		foreach ( $items as $block ) {
			if ( ( $block['blockName'] ?? null ) === Editor::BLOCK ) {
				$count += self::total( $block['attrs']['panelsData'] ?? null );
			} elseif ( $depth < Layout::MAX_DEPTH && ! empty( $block['innerBlocks'] ) ) {
				$count += self::blockTotal( $block['innerBlocks'], $depth + 1 );
			}
		}
		return $count;
	}

	public function display_custom_column( $column, $post_id ) {
		if ( $column !== 'panels' ) {
			return;
		}
		$post  = get_post( $post_id );
		$count = 0;
		if ( $post && current_user_can( 'read_post', $post->ID ) ) {
			$data = Sources::classic( $post->ID );
			if ( $data ) {
				$count = self::total( $data );
			} elseif ( has_block( Editor::BLOCK, $post->post_content ) ) {
				$count = self::blockTotal( parse_blocks( $post->post_content ) );
			}
		}
		/* translators: %s is the localized number of widgets. */
		echo $count ? esc_html( sprintf( _n( '%s Widget', '%s Widgets', $count, 'siteorigin-panels' ), number_format_i18n( $count ) ) ) : '—';
	}

	public function listAssets( $hook ) {
		if ( $hook === 'edit.php' ) {
			if ( has_action( 'admin_print_scripts-edit.php', array( $this, 'footer_column_css' ) ) !== false ) {
				$this->footer_column_css();
			}
			if ( has_action( 'admin_print_scripts-edit.php', array( $this, 'add_panels_add_new_button' ) ) !== false ) {
				$this->add_panels_add_new_button();
			}
			$this->listEnqueued = true;
		}
	}

	public function footer_column_css() {
		if ( $this->listEnqueued && doing_action( 'admin_print_scripts-edit.php' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && $screen->base === 'edit' && siteorigin_panels_setting( 'admin-widget-count' ) &&
			in_array( $screen->post_type, Settings::single()->types(), true ) ) {
			wp_enqueue_style( 'so-panels-post-list', siteorigin_panels_url( 'assets/post-list.css' ), array(), SITEORIGIN_PANELS_VERSION );
		}
	}

	public function add_panels_add_new_button() {
		if ( $this->listEnqueued && doing_action( 'admin_print_scripts-edit.php' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || $screen->base !== 'edit' || ! $screen->post_type ) {
			return;
		}
		$name = $screen->post_type;
		$type = get_post_type_object( $name );
		if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) {
			return;
		}
		$show = in_array( $name, Settings::single()->types(), true ) && $name !== 'wp_block' &&
			! ( $name === 'product' && class_exists( 'WooCommerce' ) );
		if ( ! apply_filters( 'so_panels_show_add_new_dropdown_for_type', $show, $name ) ) {
			return;
		}
		$classic = siteorigin_panels_setting( 'use-classic' );
		if ( $classic && ! use_block_editor_for_post_type( $name ) ) {
			return;
		}
		$args = array(
			'post_type' => $name,
			( $classic ? 'block-editor' : 'siteorigin-page-builder' ) => 1,
		);
		wp_enqueue_script( 'so-panels-post-list', siteorigin_panels_url( 'assets/post-list.js' ), array(), SITEORIGIN_PANELS_VERSION, true );
		wp_localize_script(
			'so-panels-post-list',
			'soPanelsAddNew',
			array(
				'label' => $classic ? __( 'Add in block editor', 'siteorigin-panels' ) : __( 'Add in Page Builder', 'siteorigin-panels' ),
				'url'   => add_query_arg( $args, admin_url( 'post-new.php' ) ),
			)
		);
	}

	public function add_panels_post_state( $post_states, $post ) {
		return Editor::state( $post_states, $post );
	}

	public function plugin_action_links( $links ) {
		return Preferences::links( $links );
	}

	public function get_layout_directories() {
		return Library::single()->get_directories();
	}
}
