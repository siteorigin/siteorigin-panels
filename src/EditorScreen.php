<?php
namespace SiteOrigin\Panels;

/** Hooks shared by classic post screens and the Customizer. */
trait EditorScreen {
	private $liveReturns = array();

	private function registerEditorScreen() {
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		foreach ( array( 'post.php', 'post-new.php', 'widgets.php', 'appearance_page_so_panels_home_page' ) as $hook ) {
			add_action( 'admin_print_scripts-' . $hook, array( $this, 'enqueue_admin_scripts' ) );
			add_action( 'admin_print_styles-' . $hook, array( $this, 'enqueue_admin_styles' ) );
		}
		add_filter( 'so_panels_show_classic_admin_notice', array( $this, 'maybe_hide_admin_notice' ), 9 );
		foreach ( array( 'gutenberg_can_edit_post_type', 'use_block_editor_for_post_type' ) as $hook ) {
			add_filter( $hook, array( $this, 'show_classic_editor_for_panels' ), 10, 2 );
		}
		foreach ( array( 'page.php', 'post.php', 'post-new.php', 'appearance_page_so_panels_home_page' ) as $screen ) {
			add_action( 'load-' . $screen, array( $this, 'add_help_tab' ), 12 );
		}
		add_action( 'customize_controls_print_scripts', array( $this, 'js_templates' ) );
	}

	private function returnFromEditor( int $id ) {
		$this->liveReturns[ $id ] = true;
		add_filter( 'redirect_post_location', array( $this, 'live_editor_redirect_after' ), 10, 2 );
	}

	public function live_editor_redirect_after( $location, $post_id ) {
		$id = (int) $post_id;
		if ( ! $id || ( $this->liveReturns && empty( $this->liveReturns[ $id ] ) ) || ! current_user_can( 'edit_post', $id ) ) {
			return $location;
		}
		if ( isset( $this->liveReturns[ $id ] ) ) {
			unset( $this->liveReturns[ $id ] );
			if ( ! $this->liveReturns ) {
				remove_filter( 'redirect_post_location', array( $this, 'live_editor_redirect_after' ) );
			}
		}
		$link = get_post_status( $id ) === 'publish' ? get_permalink( $id ) : get_preview_post_link( $id );
		return $link ?: $location;
	}

	public function add_help_tab( $prefix ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ( $screen->id !== 'appearance_page_so_panels_home_page' &&
			( $screen->base !== 'post' || ! in_array( $screen->post_type, Settings::single()->types(), true ) ) ) ) {
			return;
		}
		$screen->add_help_tab(
			array(
				'id'       => 'panels-help-tab',
				'title'    => __( 'Page Builder', 'siteorigin-panels' ),
				'callback' => array( $this, 'help_tab_content' ),
			)
		);
	}

	public function help_tab_content() {
		echo '<p>', esc_html__( 'In the block editor, insert a SiteOrigin Layout block. In the classic editor, open Page Builder. Add a row, choose its columns, then add widgets to each column.', 'siteorigin-panels' ), '</p>',
			'<p>', esc_html__( 'Preview the page before saving. To try another format without changing the published page, create a draft from Tools → Page Builder.', 'siteorigin-panels' ), '</p>',
			'<p><a href="https://siteorigin.com/page-builder/documentation/">', esc_html__( 'Page Builder documentation', 'siteorigin-panels' ), '</a></p>';
	}

	/** Templates and filtered row sizes now travel with the editor entry point. */
	public function js_templates() {
		Editor::enqueue();
	}

	public static function display_footer_premium_link() {
		if ( Plugin::display_premium_teaser() ) {
			echo '<a href="', esc_url( Plugin::premium_url() ), '">', esc_html__( 'Explore SiteOrigin Premium add-ons', 'siteorigin-panels' ), '</a>';
		}
	}

	public function maybe_hide_admin_notice( $status ) {
		return get_user_meta( get_current_user_id(), 'so_panels_hide_post_notice', true ) ? false : $status;
	}

	public function admin_notices() {
		self::notices();
		$type = $GLOBALS['typenow'] ?? '';
		if ( ( $GLOBALS['pagenow'] ?? '' ) !== 'post-new.php' || ! $type || Editor::isBlock() || isset( $_GET['block-editor'] ) ||
			! in_array( $type, Settings::single()->types(), true ) || ! apply_filters( 'so_panels_show_classic_admin_notice', (bool) siteorigin_panels_setting( 'use-classic' ) ) ) {
			return;
		}
		$object = get_post_type_object( $type );
		if ( ! $object || ! $object->show_in_rest || ! post_type_supports( $type, 'editor' ) || ! current_user_can( $object->cap->create_posts ) ) {
			return;
		}
		$url = add_query_arg(
			array(
				'post_type'    => $type,
				'block-editor' => 1,
			),
			admin_url( 'post-new.php' )
		);
		wp_enqueue_script( 'so-panels-admin-notice', siteorigin_panels_url( 'assets/classic-notice.js' ), array(), Editor::version( 'classic-notice.js' ), true );
		echo '<div class="notice notice-info" data-so-classic-notice><p>', esc_html__( 'Page Builder opens new posts in the classic editor on this site.', 'siteorigin-panels' ), ' ',
			'<a href="', esc_url( $url ), '">', esc_html__( 'Start a new draft in the block editor', 'siteorigin-panels' ), '</a> ',
			'<button type="button" class="button-link" data-so-notice-url="', esc_url( admin_url( 'admin-ajax.php' ) ), '" data-so-notice-token="', esc_attr( wp_create_nonce( 'so_panels_dismiss_post_notice' ) ), '">',
			esc_html__( 'Dismiss this notice', 'siteorigin-panels' ), '</button></p></div>';
	}

	/** The post-type filter also runs on lists and inside REST requests. Leave those alone. */
	public function show_classic_editor_for_panels( $use_block_editor, $post_type ) {
		$page = $GLOBALS['pagenow'] ?? '';
		if ( ! $use_block_editor || isset( $_GET['block-editor'] ) || ! in_array( $page, array( 'post.php', 'post-new.php', 'page.php' ), true ) ||
			! in_array( $post_type, Settings::single()->types(), true ) ) {
			return $use_block_editor;
		}
		if ( $page === 'post-new.php' ) {
			return ! ( isset( $_GET['siteorigin-page-builder'] ) || isset( $_GET['siteorigin_panels'] ) || siteorigin_panels_setting( 'use-classic' ) );
		}
		$post = $GLOBALS['post'] ?? null;
		if ( ! $post instanceof \WP_Post || $post->post_type !== $post_type ||
			( isset( $_GET['post'] ) && (int) $_GET['post'] !== $post->ID ) ) {
			return $use_block_editor;
		}
		return Editor::choose( $use_block_editor, $post );
	}
}
