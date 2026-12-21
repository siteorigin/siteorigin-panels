<?php
namespace SiteOrigin\Panels;

/** Review and convert pages through wp-admin. All writes require a POST and a fresh document. */
final class Tools {
	const SLUG = 'siteorigin-panels-convert';

	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		foreach ( array( 'post_row_actions', 'page_row_actions' ) as $filter ) {
			add_filter( $filter, array( self::class, 'links' ), 15, 2 );
		}
		add_action( 'admin_post_so_panels_convert', array( self::class, 'submit' ) );
		add_action( 'admin_post_so_panels_rollback', array( self::class, 'rollback' ) );
		add_action( 'admin_notices', array( self::class, 'result' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'siteorigin-panels', Commands::class );
		}
	}

	public static function menu() {
		$title = __( 'Page Builder conversions', 'siteorigin-panels' );
		$hook  = add_management_page(
			$title,
			__( 'Page Builder', 'siteorigin-panels' ),
			current_user_can( 'edit_pages' ) ? 'edit_pages' : 'edit_posts',
			self::SLUG,
			array( self::class, 'screen' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( Preferences::class, 'assets' ) );
		}
	}

	public static function link( int $id ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'post' => $id,
			),
			admin_url( 'tools.php' )
		);
	}

	public static function links( $actions, $post ) {
		if ( ! in_array( $post->post_type, Settings::single()->types(), true ) || $post->post_status === 'trash' ||
			! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		if ( ! Sources::hasBlocks( $post->post_content ) && ! get_post_meta( $post->ID, 'panels_data', true ) ) {
			$actions['so_builder'] = '<a href="' . esc_url( add_query_arg( 'siteorigin_panels', '1', get_edit_post_link( $post, 'raw' ) ) ) . '">' .
				esc_html__( 'Edit in Page Builder', 'siteorigin-panels' ) . '</a>';
		}
		$actions['so_convert'] = '<a href="' . esc_url( self::link( $post->ID ) ) . '">' . esc_html__( 'Convert layout', 'siteorigin-panels' ) . '</a>';
		return $actions;
	}

	/** Only the active, editable classic document supports opening the Live Editor. */
	public static function livePost(): int {
		if ( is_admin() || ! is_singular() || ! siteorigin_panels_setting( 'live-editor-quick-link' ) ) {
			return 0;
		}
		$id = (int) get_queried_object_id();
		return $id && current_user_can( 'edit_post', $id ) && Sources::classic( $id ) ? $id : 0;
	}

	public static function toolbar( $bar ) {
		if ( is_admin() ) {
			return;
		}
		$id = self::livePost();
		if ( $id ) {
			$bar->add_node(
				array(
					'id'    => 'so_live_editor',
					'meta'  => array( 'class' => 'live-edit-page' ),
					'title' => __( 'Live Editor', 'siteorigin-panels' ),
					'href'  => add_query_arg(
						array(
							'siteorigin_panels' => 1,
							'so_live_editor'    => 1,
						),
						get_edit_post_link( $id, 'raw' )
					),
				)
			);
		}
		if ( ( is_front_page() || is_home() ) && siteorigin_panels_setting( 'home-page' ) && current_user_can( 'edit_theme_options' ) &&
			( ! is_page() || Sources::classic( get_queried_object_id() ) ) ) {
			$bar->add_node(
				array(
					'id'    => 'edit-home-page',
					'title' => __( 'Edit Home Page', 'siteorigin-panels' ),
					'href'  => admin_url( 'themes.php?page=so_panels_home_page' ),
				)
			);
			if ( is_page() ) {
				$bar->remove_node( 'edit' );
			}
		}
	}

	public static function result() {
		if ( empty( $_GET['so_converted'] ) || empty( $_GET['post'] ) ) {
			return;
		}
		$id = absint( $_GET['post'] );
		if ( $id && current_user_can( 'edit_post', $id ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>', esc_html__( 'Conversion saved. Review the page before publishing.', 'siteorigin-panels' ),
				' <a href="', esc_url( self::link( $id ) ), '">', esc_html__( 'Conversion tools', 'siteorigin-panels' ), '</a></p></div>';
			$source = (int) get_post_meta( $id, '_so_converted_from', true );
			if ( $source && current_user_can( 'edit_post', $source ) && get_post_status( $source ) === 'private' && get_post_status( $id ) === 'draft' ) {
				echo '<div class="notice notice-warning"><p>', esc_html__( 'The original is private. Choose Private in WordPress if you publish this draft.', 'siteorigin-panels' ), '</p></div>';
			}
		}
	}

	public static function submit() {
		$id = is_scalar( $_POST['source'] ?? null ) ? absint( $_POST['source'] ) : 0;
		check_admin_referer( 'so-panels-convert-' . $id );
		$target = is_string( $_POST['target'] ?? null ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : '';
		$token  = is_string( $_POST['version'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		if ( ! $id || ! $token || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Select a page you can edit.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		$result = Conversion::run( $id, $target, ( $_POST['in_place'] ?? '' ) === '1', $token );
		if ( is_wp_error( $result ) ) {
			Admin::notice( $result->get_error_message() );
			$url = self::link( $id );
		} else {
			$url = add_query_arg( 'so_converted', '1', get_edit_post_link( $result, 'raw' ) );
		}
		wp_safe_redirect( $url, 303 );
		exit;
	}

	public static function rollback() {
		$source = is_string( $_POST['source'] ?? null ) ? wp_unslash( $_POST['source'] ) : '';
		if ( ! current_user_can( 'manage_options' ) || ! preg_match( '/^(?:[1-9][0-9]*|widgets)\z/', $source ) ) {
			wp_die( esc_html__( 'Choose a page or widget areas as a site administrator.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		$id = (int) $source;
		check_admin_referer( 'so-panels-rollback-' . $source );
		$token  = is_string( $_POST['version'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		$result = Rollback::apply( $id, ( $_POST['restore'] ?? '' ) === '1', $token );
		$url    = self::link( $id );
		if ( is_wp_error( $result ) ) {
			Admin::notice( $result->get_error_message() );
		} else {
			$url = add_query_arg( 'so_rollback_count', $result, $url );
		}
		wp_safe_redirect( $url, 303 );
		exit;
	}

	private static function downgrade( int $id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$restore = Rollback::saved( $id );
		$plan    = Rollback::inspect( $id, $restore );
		if ( ! is_wp_error( $plan ) && ! $plan['count'] ) {
			return;
		}
		if ( is_wp_error( $plan ) ) {
			echo '<p class="notice notice-warning inline">', esc_html( $plan->get_error_message() ), '</p>';
			return;
		}
		$source = $id ? (string) $id : 'widgets';
		echo '<details class="so-rollback"><summary>', esc_html( $id ? __( 'Page Builder 2 compatibility for this post', 'siteorigin-panels' ) : __( 'Page Builder 2 compatibility for widget areas', 'siteorigin-panels' ) ), '</summary>';
		echo '<p>',
			/* translators: %d is the number of affected Layout blocks. */
			esc_html( sprintf( _n( '%d Layout block will change.', '%d Layout blocks will change.', $plan['count'], 'siteorigin-panels' ), $plan['count'] ) ), ' ',
			esc_html(
				$restore ? __( 'Restore the exact HTML saved during preparation. If you also prepared Widgets Bundle blocks, reverse the changes in the opposite order.', 'siteorigin-panels' ) :
				__( 'Use only before reinstalling Page Builder 2. The older editor requires a dynamic block. This removes the readable copy shown when Page Builder is disabled and saves a separate backup. Close other editors first.', 'siteorigin-panels' )
			), '</p>';
		echo '<form method="post" action="', esc_url( admin_url( 'admin-post.php' ) ), '">';
		wp_nonce_field( 'so-panels-rollback-' . $source );
		echo '<input type="hidden" name="action" value="so_panels_rollback"><input type="hidden" name="source" value="', esc_attr( $source ),
			'"><input type="hidden" name="version" value="', esc_attr( $plan['token'] ), '"><input type="hidden" name="restore" value="', (int) $restore, '">';
		submit_button( $restore ? __( 'Restore readable copies', 'siteorigin-panels' ) : __( 'Prepare for Page Builder 2', 'siteorigin-panels' ), 'secondary' );
		echo '</form></details>';
	}

	public static function screen() {
		$id = is_scalar( $_GET['post'] ?? null ) ? absint( $_GET['post'] ) : 0;
		echo '<div class="wrap so-preferences"><header class="so-pref-heading"><h1 class="wp-heading-inline">',
			esc_html__( 'Page Builder conversions', 'siteorigin-panels' ), '</h1></header><hr class="wp-header-end">';
		echo '<form method="get" class="so-home-options"><input type="hidden" name="page" value="', esc_attr( self::SLUG ), '"><label>',
			esc_html__( 'Page or post ID', 'siteorigin-panels' ), ' <input type="number" name="post" min="1" required value="',
			$id ?: '', '"></label><button class="button">', esc_html__( 'Review page', 'siteorigin-panels' ), '</button></form>';
		if ( current_user_can( 'manage_options' ) && is_scalar( $_GET['so_rollback_count'] ?? null ) ) {
			/* translators: %d is the number of Layout blocks changed. */
			echo '<p class="notice notice-success inline">', esc_html( sprintf( _n( '%d Layout block updated.', '%d Layout blocks updated.', absint( $_GET['so_rollback_count'] ), 'siteorigin-panels' ), absint( $_GET['so_rollback_count'] ) ) ), '</p>';
		}
		if ( ! $id ) {
			if ( current_user_can( 'manage_options' ) && ( $_GET['so_copies'] ?? '' ) === '1' ) {
				$after = is_scalar( $_GET['after'] ?? null ) ? absint( $_GET['after'] ) : 0;
				CopyTable::show( $after );
				echo '</div>';
				return;
			}
			self::downgrade( 0 );
			echo '<p>', esc_html__( 'Choose Convert layout from any page or post in the WordPress list, or enter its ID here.', 'siteorigin-panels' ), '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p><a class="button" href="', esc_url( CopyTable::link() ), '">', esc_html__( 'Check saved copies', 'siteorigin-panels' ), '</a></p>';
			}
			echo '</div>';
			return;
		}
		$plan = Conversion::describe( $id );
		if ( is_wp_error( $plan ) ) {
			self::downgrade( $id );
			echo '<p>', esc_html( $plan->get_error_message() ), '</p></div>';
			return;
		}
		$labels = array(
			'builder'   => __( 'Classic Page Builder', 'siteorigin-panels' ),
			'block'     => __( 'SiteOrigin Layout block', 'siteorigin-panels' ),
			'mixed'     => __( 'Mixed block page', 'siteorigin-panels' ),
			'secondary' => __( 'Older Page Builder layout', 'siteorigin-panels' ),
			'content'   => __( 'WordPress content', 'siteorigin-panels' ),
		);
		echo '<h2>', esc_html( get_the_title( $id ) ), '</h2><p>', esc_html( $labels[ $plan['source'] ] ), ' · ',
			/* translators: %d is the number of layout rows. */
			esc_html( sprintf( _n( '%d row', '%d rows', $plan['rows'], 'siteorigin-panels' ), $plan['rows'] ) ),
			/* translators: %d is the number of widgets. */
			' · ', esc_html( sprintf( _n( '%d widget', '%d widgets', $plan['widgets'], 'siteorigin-panels' ), $plan['widgets'] ) ),
			' · <a href="', esc_url( get_edit_post_link( $id ) ), '">', esc_html__( 'Open editor', 'siteorigin-panels' ), '</a></p>';
		foreach ( $plan['warnings'] as $kind => $warning ) {
			echo '<p class="notice notice-warning inline">', esc_html( $warning );
			if ( $kind === 'bundle_blocks' ) {
				echo ' ';
				CopyTable::bundleLink( $id );
			}
			echo '</p>';
		}
		foreach ( array( 'nested', 'unplaced', 'references', 'media' ) as $review ) {
			if ( ! isset( $plan['choices'][ $review ] ) ) {
				continue;
			}
			// Keep draft recovery separate from the option to overwrite the page.
			echo '<form method="post" action="', esc_url( admin_url( 'admin-post.php' ) ), '" id="so-recover-', esc_attr( $review ), '">',
				'<input type="hidden" name="_wpnonce" value="', esc_attr( wp_create_nonce( 'so-panels-convert-' . $id ) ), '">',
				'<input type="hidden" name="action" value="so_panels_convert"><input type="hidden" name="source" value="', $id,
				'"><input type="hidden" name="version" value="', esc_attr( $plan['token'] ), '"><input type="hidden" name="target" value="', esc_attr( $review ), '">';
			submit_button( $plan['choices'][ $review ], 'secondary', 'recover-' . $review );
			echo '</form>';
			unset( $plan['choices'][ $review ] );
		}
		if ( $plan['choices'] ) {
			echo '<form method="post" action="', esc_url( admin_url( 'admin-post.php' ) ), '" id="so-convert">';
			wp_nonce_field( 'so-panels-convert-' . $id );
			echo '<input type="hidden" name="action" value="so_panels_convert"><input type="hidden" name="source" value="', $id,
				'"><input type="hidden" name="version" value="', esc_attr( $plan['token'] ), '"><div class="so-home-options"><label>',
				esc_html__( 'Conversion', 'siteorigin-panels' ), ' <select name="target">';
			foreach ( $plan['choices'] as $to => $label ) {
				echo '<option value="', esc_attr( $to ), '">', esc_html( $label ), '</option>';
			}
			echo '</select></label>';
			if ( $plan['source'] === 'secondary' ) {
				echo '</div>';
				submit_button( __( 'Create recovery draft', 'siteorigin-panels' ) );
			} else {
				echo '<label><input type="checkbox" name="in_place" value="1"> ',
					esc_html__( 'Update the original page', 'siteorigin-panels' ), '</label></div><p>',
					esc_html__( 'By default this creates a new draft. Updating the original replaces its previous conversion backup. Restoring requires updating the original.', 'siteorigin-panels' ),
					'</p><p>', esc_html__( 'Static HTML loses interactive behavior. For native WordPress blocks, convert to a Layout block first, then transform it to a Group in the block editor.', 'siteorigin-panels' ), '</p>';
				submit_button( __( 'Apply conversion', 'siteorigin-panels' ) );
			}
			echo '</form>';
		}
		self::downgrade( $id );
		echo '</div>';
	}
}
