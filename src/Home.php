<?php
namespace SiteOrigin\Panels;

/** Manage the custom home page offered by SiteOrigin themes. */
class Home {
	const PAGE     = 'siteorigin_panels_home_page_id';
	const HISTORY  = '_so_previous_home';
	private $saved = false;

	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
	}

	public function admin_menu() {
		if ( ! siteorigin_panels_setting( 'home-page' ) ) {
			return;
		}
		$hook = add_theme_page(
			__( 'Home Page Builder', 'siteorigin-panels' ),
			__( 'Home Page', 'siteorigin-panels' ),
			'edit_theme_options',
			'so_panels_home_page',
			array( $this, 'render_home' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'load' ) );
			add_action( 'load-' . $hook, array( Preferences::class, 'assets' ) );
		}
	}

	public function load() {
		if ( isset( $_POST['_sopanels_home_nonce'] ) ) {
			$this->save();
		}
		$id = $this->target();
		if ( $id && current_user_can( 'edit_post', $id ) ) {
			$GLOBALS['post'] = get_post( $id );
		}
	}

	public function saved(): bool {
		return $this->saved;
	}

	/** Never adopt an unrelated static front page, including one built in Gutenberg. */
	public function target(): int {
		foreach ( array( get_option( 'page_on_front' ), get_option( self::PAGE ) ) as $candidate ) {
			$id = absint( $candidate );
			if ( ! $id || get_post_type( $id ) !== 'page' || get_post_status( $id ) === 'trash' ) {
				continue;
			}
			if ( metadata_exists( 'post', $id, 'panels_data' ) && ! Sources::secondary( $id ) ) {
				return $id;
			}
		}
		return 0;
	}

	private function source( int $id ) {
		if ( $id ) {
			return Layout::validate( Layout::decode( get_post_meta( $id, 'panels_data', true ) ), true );
		}
		$key      = siteorigin_panels_setting( 'home-page-default' ) ?: 'default_home';
		$patterns = Library::catalog( $key );
		return Layout::validate( $patterns[ $key ] ?? null, true ) ?: Layout::emptyLayout();
	}

	public function template() {
		$id   = $this->target();
		$name = siteorigin_panels_setting( 'home-template' );
		if ( ! $id || ! $name || ! is_string( $name ) || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		$current = get_page_template_slug( $id );
		if ( ! $current && ! validate_file( $name ) && locate_template( array( $name ) ) ) {
			update_post_meta( $id, '_wp_page_template', $name );
		}
	}

	private function active( int $id ): bool {
		return $id && get_option( 'show_on_front' ) === 'page' && (int) get_option( 'page_on_front' ) === $id;
	}

	public function save() {
		$this->saved = false;
		if ( ! current_user_can( 'edit_theme_options' ) || ! is_string( $_POST['_sopanels_home_nonce'] ?? null ) ||
			! wp_verify_nonce( wp_unslash( $_POST['_sopanels_home_nonce'] ), 'save' ) ) {
			return;
		}
		$id       = $this->target();
		$activate = ! empty( $_POST['siteorigin_panels_home_enabled'] );
		if ( ( $id && ! current_user_can( 'edit_post', $id ) ) || ( ! $id && ! current_user_can( 'edit_pages' ) ) ||
			( $activate && ! current_user_can( 'publish_pages' ) ) ) {
			Admin::notice( __( 'You cannot edit or publish this home page.', 'siteorigin-panels' ) );
			return;
		}
		if ( isset( $_POST['so_home_id'] ) && (string) $id !== wp_unslash( $_POST['so_home_id'] ) ) {
			Admin::notice( __( 'The home page changed while you were editing. Reload and try again.', 'siteorigin-panels' ) );
			return;
		}
		$lock = $id ? EditContext::lockError( $id ) : null;
		if ( $lock ) {
			Admin::notice( $lock->get_error_message() );
			return;
		}
		$doc = null;
		if ( isset( $_POST['panels_data'] ) ) {
			$doc = Layout::forWrite( Layout::decode( wp_unslash( $_POST['panels_data'] ) ), $this->source( $id ) );
		} elseif ( isset( $_POST['so_home_id'] ) ) {
			// With no edits the editor deliberately leaves the textarea disabled.
			$doc = $this->source( $id );
		}
		if ( ! $doc ) {
			Admin::notice( __( 'The home page layout is incomplete. No changes were saved.', 'siteorigin-panels' ) );
			return;
		}
		$created = ! $id;
		if ( $created ) {
			$id = wp_insert_post(
				array(
					'post_type'   => 'page',
					'post_title'  => __( 'Home', 'siteorigin-panels' ),
					'post_status' => 'draft',
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				Admin::notice( $id->get_error_message() );
				return;
			}
		}
		// Switching the home page on or off must not resave an untouched layout.
		if ( $created || isset( $_POST['panels_data'] ) ) {
			try {
				$result = Admin::single()->save( $id, $doc, '', isset( $_POST['panels_data'] ) ? wp_unslash( $_POST['panels_data'] ) : null );
			} catch ( \InvalidArgumentException $error ) {
				Admin::notice( $error->getMessage() );
				return;
			}
			if ( is_wp_error( $result ) ) {
				Admin::notice( $result->get_error_message() );
				return;
			}
		}
		$active = $this->active( $id );
		if ( $activate || $active ) {
			$status = $activate ? 'publish' : 'draft';
			if ( get_post_status( $id ) !== $status ) {
				$change = wp_update_post(
					array(
						'ID'            => $id,
						'post_status'   => $status,
						'page_template' => '',
					),
					true
				);
				if ( is_wp_error( $change ) ) {
					Admin::notice( $change->get_error_message() );
					return;
				}
			}
			if ( $activate && ! $active ) {
				update_option(
					self::HISTORY,
					array(
						'show' => get_option( 'show_on_front' ),
						'page' => (int) get_option( 'page_on_front' ),
					),
					false
				);
				update_option( 'page_on_front', $id );
				update_option( 'show_on_front', 'page' );
			} elseif ( ! $activate ) {
				$prior   = get_option( self::HISTORY, array() );
				$front   = (int) ( $prior['page'] ?? 0 );
				$restore = ( $prior['show'] ?? '' ) === 'page' && $front && $front !== $id &&
					get_post_type( $front ) === 'page' && get_post_status( $front ) === 'publish';
				update_option( 'page_on_front', $restore ? $front : 0 );
				update_option( 'show_on_front', $restore ? 'page' : 'posts' );
				delete_option( self::HISTORY );
			}
		}
		update_option( self::PAGE, $id );
		$this->template();
		if ( $created ) {
			do_action( 'siteorigin_panels_create_home_page', $id );
		}
		$this->saved = true;
	}

	public function render_home() {
		$id = $this->target();
		if ( ! current_user_can( 'edit_theme_options' ) || ( $id && ! current_user_can( 'edit_post', $id ) ) ) {
			return;
		}
		$data = $this->source( $id );
		echo '<div class="wrap"><h1>', esc_html__( 'Home Page Builder', 'siteorigin-panels' ), '</h1><hr class="wp-header-end">';
		if ( ! $data ) {
			echo '<div class="notice notice-error"><p>', esc_html__( 'This layout needs to be recovered before it can be edited.', 'siteorigin-panels' ), '</p></div></div>';
			return;
		}
		if ( $this->saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>', esc_html__( 'Home page saved.', 'siteorigin-panels' ), '</p></div>';
		}
		echo '<form method="post" id="so-home-page">';
		wp_nonce_field( 'save', '_sopanels_home_nonce' );
		echo '<input type="hidden" name="so_home_id" value="', (int) $id, '"><div class="so-home-options">';
		echo '<label><input type="checkbox" name="siteorigin_panels_home_enabled" value="1"', checked( $this->active( $id ), true, false ),
			'> ', esc_html__( 'Publish this page as the site home page', 'siteorigin-panels' ), '</label>';
		if ( $id ) {
			echo '<a href="', esc_url( get_edit_post_link( $id ) ), '">', esc_html__( 'Edit page details', 'siteorigin-panels' ), '</a>';
		}
		echo '</div><p>', esc_html__( 'Disabling this home page saves it as a draft and restores the previous front page when available.', 'siteorigin-panels' ), '</p>';
		Editor::mount( 'panels_data', ClassicMaps::editor( $id, $data ), 'data-so-home' );
		submit_button( __( 'Save home page', 'siteorigin-panels' ), 'primary', 'save-post' );
		echo '</form></div>';
	}
}
