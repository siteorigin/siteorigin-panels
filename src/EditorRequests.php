<?php
namespace SiteOrigin\Panels;

/** Compatibility for extensions that register editor controls only under is_admin(). */
trait EditorRequests {
	private function registerEditorRequests() {
		add_action( 'wp_ajax_so_panels_widget_input', array( $this, 'widgetInput' ) );
	}

	private static function parameter( string $key, string $default = '' ): string {
		$value = $_POST[ $key ] ?? $_GET[ $key ] ?? null;
		return is_string( $value ) ? wp_unslash( $value ) : $default;
	}

	private static function checkEditor( string $nonce = 'panels_action', bool $required = false ): int {
		check_ajax_referer( $nonce, '_panelsnonce' );
		$raw    = self::parameter( 'postId', self::parameter( 'post_id', '0' ) );
		$id     = preg_match( '/^[0-9]+\z/', $raw ) ? (int) $raw : -1;
		$access = $id > 0 ? current_user_can( 'edit_post', $id ) : ( ! $required && $id === 0 &&
			( current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'edit_theme_options' ) ) );
		if ( ! $access ) {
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
			)
		);
		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => $response->get_error_message() ), 400 );
		}
		wp_send_json( $response );
	}
}
