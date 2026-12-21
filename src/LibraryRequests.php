<?php
namespace SiteOrigin\Panels;

/** REST and older wp-admin clients share the same providers and permissions. */
trait LibraryRequests {
	public function routes() {
		$target = array(
			'postId' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
		);
		$read   = array(
			'source' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => static function ( $value ) {
					return sanitize_key( $value );
				},
			),
		) + $target;
		$this->route(
			'',
			$read + array(
				'search' => array(
					'type'    => 'string',
					'default' => '',
				),
				'page'   => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
			),
			function ( $request ) {
				return $this->query( $request['source'], sanitize_text_field( $request['search'] ), (int) $request['page'], (int) $request['postId'] );
			}
		);
		$this->route(
			'/item',
			$read + array(
				'id' => array(
					'type'     => array( 'string', 'integer' ),
					'required' => true,
				),
			),
			function ( $request ) {
				$data = $this->item( $request['source'], (string) $request['id'], (int) $request['postId'] );
				return is_wp_error( $data ) ? $data : array( 'panelsData' => $data );
			}
		);
		$this->route(
			'/directory',
			$target + array(
				'enabled' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			),
			static function ( $request ) {
				return LayoutDirectory::consent( $request['enabled'] );
			},
			'POST'
		);
	}

	private function route( string $suffix, array $args, callable $handler, string $verb = 'GET' ) {
		register_rest_route(
			Routes::API,
			'/library' . $suffix,
			array(
				'methods'             => $verb,
				'permission_callback' => array( Routes::class, 'allowed' ),
				'callback'            => $handler,
				'args'                => $args,
			)
		);
	}

	private static function field( string $key, string $default = '' ): string {
		return isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : $default;
	}

	private static function authorize() {
		check_ajax_referer( 'panels_action', '_panelsnonce' );
		$id       = absint( self::field( 'postId' ) );
		$editable = $id ? current_user_can( 'edit_post', $id ) : ( current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'edit_theme_options' ) );
		if ( ! $editable ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this layout.', 'siteorigin-panels' ) ), 403 );
		}
	}

	private static function respond( $data ) {
		if ( is_wp_error( $data ) ) {
			wp_send_json_error(
				array(
					'error'   => true,
					'message' => $data->get_error_message(),
				)
			);
		}
	}

	public function action_get_prebuilt_layouts() {
		self::authorize();
		$source = sanitize_key( self::field( 'type', 'directory-siteorigin' ) );
		$result = $this->query( $source, sanitize_text_field( self::field( 'search' ) ), max( 1, (int) self::field( 'page' ) ), absint( self::field( 'postId' ) ) );
		self::respond( $result );
		// Original clients interpolate strings into an HTML template.
		wp_send_json(
			map_deep(
				$result,
				static function ( $value ) {
					return is_string( $value ) ? esc_html( $value ) : $value;
				}
			)
		);
	}

	public function action_get_prebuilt_layout() {
		self::authorize();
		$source = sanitize_key( self::field( 'type' ) );
		$layout = $this->item( $source, self::field( 'lid' ), absint( self::field( 'postId' ) ) );
		self::respond( $layout );
		wp_send_json_success( $layout );
	}

	public function action_directory_enable() {
		self::authorize();
		LayoutDirectory::consent( true );
		wp_die();
	}

	public function action_import_layout() {
		self::authorize();
		$upload = $_FILES['panels_import_data'] ?? array();
		$file   = $upload['tmp_name'] ?? null;
		if ( ! is_string( $file ) || ! is_uploaded_file( $file ) || ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK ) {
			wp_send_json_error( array( 'message' => __( 'Choose a layout export to import.', 'siteorigin-panels' ) ), 400 );
		}
		if ( filesize( $file ) > LayoutDirectory::LIMIT ) {
			wp_send_json_error( array( 'message' => __( 'The selected layout exceeds the size limit.', 'siteorigin-panels' ) ), 413 );
		}
		$input = $this->decode_panels_data( file_get_contents( $file ), $file );
		$data  = self::normalize( $input, true, true );
		self::respond( $data );
		try {
			$data['widgets'] = Admin::single()->process_raw_widgets( $data['widgets'], array(), true, true );
			$data['widgets'] = self::reset( Widgets::clean( $data['widgets'] ) );
		} catch ( \InvalidArgumentException $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 400 );
		}
		wp_send_json( $data );
	}

	public function action_export_layout() {
		self::authorize();
		$source = $_POST['panels_export_data'] ?? null;
		$data   = is_string( $source ) ? Layout::decode( wp_unslash( $source ) ) : null;
		if ( ! Layout::validate( $data, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a complete layout to export.', 'siteorigin-panels' ) ), 400 );
		}
		$title = is_string( $data['name'] ?? null ) ? sanitize_title_with_dashes( $data['name'] ) : '';
		if ( $title !== '' ) {
			$data['id'] = $title;
		}
		$file = sanitize_file_name( $title ?: 'layout-' . gmdate( 'dmY' ) );
		header( 'Content-Disposition: attachment; filename="' . $file . '.json"' );
		wp_send_json( $data );
	}
}
