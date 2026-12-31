<?php
namespace SiteOrigin\Panels;

/** Compatibility for extensions that register editor controls only under is_admin(). */
trait EditorRequests {
	private function registerEditorRequests() {
		add_filter( 'heartbeat_received', array( $this, 'inline_saving_heartbeat_received' ), 10, 2 );
		add_filter( 'wp_refresh_nonces', array( $this, 'refreshPostNonce' ), 20, 2 );
		add_filter( 'wp_refresh_nonces', array( $this, 'refreshWidgetNonce' ), 20, 2 );
		add_action( 'wp_ajax_so_panels_widget_input', array( $this, 'widgetInput' ) );
		foreach ( array( 'widget_form', 'builder_content', 'builder_content_json', 'live_editor_preview' ) as $endpoint ) {
			add_action( 'wp_ajax_so_panels_' . $endpoint, array( $this, 'action_' . $endpoint ) );
		}
		add_action( 'wp_ajax_so_panels_layout_block_preview', array( $this, 'layout_block_preview' ) );
		add_action( 'wp_ajax_so_panels_dismiss_post_notice', array( $this, 'dismiss_admin_post_notice' ) );
	}

	/** Renew the builder field only alongside core's successful Classic post refresh.
	 * The tab's owner marker prevents applying another account's renewal to an open form.
	 */
	public function refreshPostNonce( $response, $data ) {
		if ( ! is_array( $response ) || ! is_array( $data ) ) {
			return $response;
		}
		$key     = 'wp-refresh-post-nonces';
		$request = $data[ $key ] ?? null;
		if ( ! is_array( $request ) || ! isset( $request['so_panels_user'] ) || ! is_array( $response[ $key ] ?? null ) ) {
			return $response;
		}
		$id      = Layout::positiveInt( $request['post_id'] ?? null );
		$owner   = Layout::positiveInt( $request['so_panels_user'] );
		$replace = $response[ $key ]['replace'] ?? null;
		if ( ! $id || ! $owner || $owner !== get_current_user_id() || ! is_array( $replace ) ||
			! is_string( $replace['_wpnonce'] ?? null ) || ! wp_verify_nonce( $replace['_wpnonce'], 'update-post_' . $id ) ||
			! current_user_can( 'edit_post', $id ) ) {
			return $response;
		}
		$post = get_post( $id );
		if ( $post && $post->post_status !== 'trash' && ! wp_is_post_revision( $post ) &&
			in_array( $post->post_type, Settings::single()->types(), true ) && ! Sources::secondary( $post ) ) {
			$response[ $key ]['replace']['_sopanels_nonce'] = wp_create_nonce( 'so-panels-' . $id );
		}
		return $response;
	}

	/** Admin-only widget controls use their own AJAX nonce, including in Gutenberg.
	 * Renew it on the authenticated core refresh only for the original editor.
	 */
	public function refreshWidgetNonce( $response, $data ) {
		$key     = 'so-panels-widget-form';
		$request = is_array( $data ) ? $data[ $key ] ?? null : null;
		if ( ! is_array( $response ) || ! is_array( $request ) ) {
			return $response;
		}
		$user = Layout::positiveInt( $request['user'] ?? null );
		$post = $request['post'] ?? null;
		$id   = Layout::positiveInt( $post );
		if ( ! $user || $user !== get_current_user_id() || ( ! $id && '0' !== $post && 0 !== $post ) || ! self::editorAccess( $id ) ) {
			return $response;
		}
		$response[ $key ] = array(
			'user'  => $user,
			'post'  => $id,
			'nonce' => wp_create_nonce( 'siteorigin-widget-input' ),
		);
		return $response;
	}

	/** Accept an explicit save from an open 2.x classic editor during an upgrade. */
	public function inline_saving_heartbeat_received( $response, $data ) {
		if ( ! is_array( $response ) || ! isset( $data['panels'] ) ) {
			return $response;
		}
		$item   = is_string( $data['panels'] ) ? Layout::decode( $data['panels'] ) : null;
		$number = $item['id'] ?? null;
		$id     = ( is_int( $number ) || is_string( $number ) ) && preg_match( '/^[1-9][0-9]*\z/', (string) $number ) ? (int) $number : 0;
		$nonce  = $item['nonce'] ?? null;
		$post   = $id ? get_post( $id ) : null;
		if ( ! $post || ! current_user_can( 'edit_post', $id ) || ! is_string( $nonce ) ||
			! ( wp_verify_nonce( $nonce, 'so-panels-' . $id ) || wp_verify_nonce( $nonce, 'save' ) ) ||
			! in_array( $post->post_type, Settings::single()->types(), true ) || $post->post_status === 'trash' ||
			wp_is_post_revision( $post ) || Sources::blocks( $post->post_content ) || Sources::secondary( $post ) ) {
			$response['error'] = __( 'Open this page again before saving the layout.', 'siteorigin-panels' );
			return $response;
		}
		if ( ( function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $id ) ) ||
			( isset( $item['version'] ) && $item['version'] !== Drafts::version( $id ) ) ) {
			$response['error'] = __( 'Another editor changed the page. Review it before saving.', 'siteorigin-panels' );
			return $response;
		}
		try {
			$source = BlockSpans::layoutObject( $data['panels'] );
			$saved  = $this->save( $id, $item['data'] ?? null, '', $source->data ?? null );
			if ( is_wp_error( $saved ) ) {
				$response['error'] = $saved->get_error_message();
			} else {
				$response['panels'] = array( 'version' => Drafts::version( $id ) );
			}
		} catch ( \InvalidArgumentException $error ) {
			$response['error'] = $error->getMessage();
		}
		return $response;
	}

	private static function parameter( string $key, string $default = '' ): string {
		$value = $_POST[ $key ] ?? $_GET[ $key ] ?? null;
		return is_string( $value ) ? wp_unslash( $value ) : $default;
	}

	private static function editorAccess( int $id, bool $required = false ): bool {
		return $id > 0 ? current_user_can( 'edit_post', $id ) : ( ! $required && $id === 0 &&
			( current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'edit_theme_options' ) ) );
	}

	private static function checkEditor( string $nonce = 'panels_action', bool $required = false ): int {
		check_ajax_referer( $nonce, '_panelsnonce' );
		$raw = self::parameter( 'postId', self::parameter( 'post_id', self::parameter( 'live_editor_post_ID', '0' ) ) );
		$id  = preg_match( '/^[0-9]+\z/', $raw ) ? (int) $raw : -1;
		if ( ! self::editorAccess( $id, $required ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this content.', 'siteorigin-panels' ) ), 403 );
		}
		return $id;
	}

	public function widgetInput() {
		$id       = self::checkEditor( 'siteorigin-widget-input' );
		$response = Routes::form(
			array(
				'postId'         => $id,
				'widgetClass'    => self::parameter( 'widgetClass' ),
				'instance'       => json_decode( self::parameter( 'instance', '{}' ), true, 128, JSON_BIGINT_AS_STRING ),
				'extensionsOnly' => self::parameter( 'extensionsOnly' ) === '1',
				'allowMissing'   => self::parameter( 'allowMissing' ) === '1',
			)
		);
		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => $response->get_error_message() ), 400 );
		}
		wp_send_json( $response );
	}

	public function action_widget_form() {
		$id       = self::checkEditor();
		$class    = Layout::widgetClass( self::parameter( 'widget' ) );
		$settings = json_decode( self::parameter( 'instance', '{}' ), true, 128, JSON_BIGINT_AS_STRING );
		if ( ! $class || ! is_array( $settings ) ) {
			wp_die( esc_html__( 'Choose a widget and check its settings.', 'siteorigin-panels' ), '', array( 'response' => 400 ) );
		}
		$original = $GLOBALS['post'] ?? null;
		try {
			if ( $id ) {
				$GLOBALS['post'] = get_post( $id );
			}
			$html = $this->render_form( $class, $settings, self::parameter( 'raw' ) === 'true' );
			echo apply_filters( 'siteorigin_panels_ajax_widget_form', $html, $class, $settings );
		} catch ( \InvalidArgumentException $error ) {
			wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 400 ) );
		} finally {
			$GLOBALS['post'] = $original;
		}
		wp_die();
	}

	/** The old clients use three names for the same layout, each with its own nonce. */
	private static function frame( int $id, string $field ) {
		$doc = Layout::validate( Layout::decode( self::parameter( $field ) ), true );
		if ( ! $doc ) {
			return null;
		}
		$response = Routes::preview(
			array(
				'postId'          => $id,
				'panelsData'      => $doc,
				'previewLanguage' => self::parameter( 'previewLanguage' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$response['sanitized_panels_data'] = Widgets::clean( $doc );
		return $response;
	}

	public function action_builder_content() {
		$id     = self::checkEditor( 'panels_action', true );
		$layout = self::frame( $id, 'panels_data' );
		echo $layout['contentPreview'] ?? '';
		wp_die();
	}

	public function action_builder_content_json() {
		$id     = self::checkEditor();
		$layout = self::frame( $id, 'panels_data' );
		wp_send_json(
			array(
				'post_content'          => $layout['contentPreview'] ?? '',
				'preview'               => $layout['html'] ?? '',
				'previewLang'           => $layout['previewLang'] ?? '',
				'previewDir'            => $layout['previewDir'] ?? '',
				'sanitized_panels_data' => $layout['sanitized_panels_data'] ?? '',
			)
		);
	}

	private static function printFrame( $frame ) {
		if ( ! $frame ) {
			wp_die( esc_html__( 'Choose a valid layout to preview.', 'siteorigin-panels' ), '', array( 'response' => 400 ) );
		}
		echo '<link rel="stylesheet" href="', esc_url( Plugin::front_css_url() ), '">';
		$bundle = Editor::bundleCss();
		if ( $bundle !== '' ) {
			echo '<link rel="stylesheet" href="', esc_url( $bundle ), '">';
		}
		if ( strpos( $frame['css'], '<' ) === false ) {
			echo '<style>', $frame['css'], '</style>';
		}
		echo $frame['html'];
	}

	public function layout_block_preview() {
		$id = self::checkEditor( 'layout-block-preview' );
		self::printFrame( self::frame( $id, 'panelsData' ) );
		wp_die();
	}

	public function action_live_editor_preview() {
		$id = self::checkEditor( 'live-editor-preview' );
		LiveEditor::maybe_send_isolation_header();
		$frame = self::frame( $id, 'live_editor_panels_data' );
		if ( ! $frame ) {
			wp_die( esc_html__( 'Choose a valid layout to preview.', 'siteorigin-panels' ), '', array( 'response' => 400 ) );
		}
		echo '<!doctype html><html lang="', esc_attr( $frame['previewLang'] ), '" dir="', esc_attr( $frame['previewDir'] ), '"><head><meta charset="', esc_attr( get_bloginfo( 'charset' ) ), '">',
			'<meta name="viewport" content="width=device-width,initial-scale=1">',
			'<link rel="stylesheet" href="', esc_url( get_stylesheet_uri() ), '"></head><body><main id="content" class="site-content"><div class="entry-content">';
		self::printFrame( $frame );
		echo '</div></main><script src="', esc_url( siteorigin_panels_url( 'assets/front.js' ) ), '"></script></body></html>';
		wp_die();
	}

	public function dismiss_admin_post_notice() {
		check_ajax_referer( 'so_panels_dismiss_post_notice' );
		update_user_meta( get_current_user_id(), 'so_panels_hide_post_notice', 1 );
		wp_die( get_user_meta( get_current_user_id(), 'so_panels_hide_post_notice', true ) ? '1' : '0' );
	}
}
