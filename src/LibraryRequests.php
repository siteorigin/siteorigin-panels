<?php
namespace SiteOrigin\Panels;

/** REST and older wp-admin clients share the same providers and permissions. */
trait LibraryRequests {
	public function routes() {
		$target = array(
			'postId' => Routes::number( 0 ) + array( 'default' => 0 ),
		);
		$read   = array(
			'source' => array(
				'type'      => 'string',
				'required'  => true,
				'maxLength' => 1024,
			),
		) + $target;
		$this->route(
			'',
			$read + array(
				'search' => array(
					'type'    => 'string',
					'default' => '',
				),
				'page'   => Routes::number( 1, intdiv( PHP_INT_MAX, self::PAGE_SIZE ) ) + array( 'default' => 1 ),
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
				$data = $this->select( $request['source'], (string) $request['id'], (int) $request['postId'], true );
				return is_wp_error( $data ) ? $data : array( 'panelsData' => $data );
			}
		);
		$this->route(
			'/import',
			$target + array(
				'source' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
			static function ( $request ) {
				return self::importFile( $request['source'] );
			},
			'POST'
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

	/**
	 * A file is a new document. Accept complete numbered collections (even
	 * if a JSON object listed the keys in a different order) and named rows.
	 * Only a saved document has a baseline for verifying a sparse map.
	 */
	private static function fileLists( $layout, int $depth = 0 ): bool {
		if ( $depth > Layout::MAX_DEPTH ) {
			return false;
		}
		$layout = Layout::validate( $layout, true );
		if ( ! $layout || ( ! $depth && ! $layout['grids'] ) ) {
			return false;
		}
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $name ) {
			$size  = count( $layout[ $name ] );
			$named = 0;
			foreach ( $layout[ $name ] as $id => $_item ) {
				if ( $name === 'grids' && is_string( $id ) && ! preg_match( '/^\d+\z/', $id ) ) {
					++$named;
				} elseif ( ! is_int( $id ) || $id < 0 || $id >= $size ) {
					return false;
				}
			}
			if ( $named && $named !== $size ) {
				return false;
			}
		}
		foreach ( $layout['widgets'] as $widget ) {
			if ( Layout::isBuilderWidget( Layout::info( $widget )['class'] ) &&
				! self::fileLists( Layout::nested( $widget['panels_data'] ?? null ), $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/** Match the display order and nested decoding in EditorCopy. This tree
	 * supplies container types only. Values always come from validation. */
	private static function fileShape( $source, int $depth = 0 ) {
		if ( $depth > Layout::MAX_DEPTH ) {
			return null;
		}
		$source = BlockSpans::layoutObject( $source );
		if ( ! $source ) {
			return null;
		}
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $name ) {
			$items = $source->$name ?? array();
			if ( $items instanceof \stdClass ) {
				$items = get_object_vars( $items );
			}
			if ( ! is_array( $items ) ) {
				return null;
			}
			$source->$name = array_values( $name === 'grids' ? Layout::displayRows( $items ) : $items );
		}
		foreach ( $source->widgets as $widget ) {
			$info = $widget->panels_info ?? $widget->info ?? null;
			if ( Layout::isBuilderWidget( $info->class ?? '' ) ) {
				$widget->panels_data = self::fileShape( $widget->panels_data ?? null, $depth + 1 );
			}
		}
		return $source;
	}

	/** Review the import through the same widget validation as a new write.
	 * No post, preference or recovery record is written by this request. */
	private static function importFile( string $source ) {
		// Match the editor's 16 MiB local file limit. Remote downloads and
		// multipart uploads retain their separate, lower size limit.
		if ( strlen( $source ) > 16 * MB_IN_BYTES ) {
			return new \WP_Error( 'so_file_size', __( 'The selected layout exceeds the size limit.', 'siteorigin-panels' ), array( 'status' => 413 ) );
		}
		if ( substr( $source, 0, 3 ) === "\xEF\xBB\xBF" ) {
			$source = substr( $source, 3 );
		}
		$invalid = new \WP_Error( 'so_file_invalid', __( 'This file does not contain a layout.', 'siteorigin-panels' ), array( 'status' => 400 ) );
		$input   = Layout::decode( $source );
		if ( ! self::fileLists( $input ) ) {
			return $invalid;
		}
		try {
			$input = apply_filters( 'siteorigin_panels_data', $input, false );
			if ( ! self::fileLists( $input ) ) {
				return $invalid;
			}
			$data = EditorCopy::layout( $input );
			unset( $input );
			$data            = Widgets::prepare( $data, null, true );
			$data            = StyleFields::single()->remove_invalid_styles( $data );
			$data['widgets'] = self::reset( $data['widgets'] );
			$response        = rest_ensure_response( array( 'panelsData' => BlockSpans::restoreContainers( $data, self::fileShape( $source ) ) ) );
			$response->header( 'Cache-Control', 'private, no-store' );
			return $response;
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'so_import_invalid', $error->getMessage(), array( 'status' => 400 ) );
		} catch ( \Throwable $error ) {
			return $invalid;
		}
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

	private static function authorize(): int {
		check_ajax_referer( 'panels_action', '_panelsnonce' );
		$value = $_REQUEST['postId'] ?? 0;
		$id    = Routes::readNumber( $value === '' ? 0 : $value, 0 );
		self::respond( $id );
		$editable = $id ? current_user_can( 'edit_post', $id ) : ( current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'edit_theme_options' ) );
		if ( ! $editable ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit this layout.', 'siteorigin-panels' ) ), 403 );
		}
		return $id;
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
		$id    = self::authorize();
		$value = $_REQUEST['page'] ?? 1;
		$page  = Routes::readNumber( in_array( $value, array( '', '0', 0 ), true ) ? 1 : $value, 1, intdiv( PHP_INT_MAX, self::PAGE_SIZE ) );
		self::respond( $page );
		$source = self::field( 'type', 'directory-siteorigin' );
		$result = $this->query( $source, sanitize_text_field( self::field( 'search' ) ), $page, $id );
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
		$id     = self::authorize();
		$source = self::field( 'type' );
		$lid    = self::field( 'lid' );
		// Early Premium Custom Layouts sent the editor context here.
		// Resolve only a post ID, then use the normal type and edit checks.
		if ( 'editor_attached' === $source && Layout::positiveInt( $lid ) ) {
			$source = 'clone_' . get_post_type( (int) $lid );
		}
		$layout = $this->select( $source, $lid, $id, true );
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
		$source = file_get_contents( $file );
		$input  = $this->decode_panels_data( $source, $file );
		$data   = self::normalize( $input, true, true );
		self::respond( $data );
		try {
			$data['widgets'] = Admin::single()->process_raw_widgets( $data['widgets'], array(), true, true );
			$data['widgets'] = self::reset( Widgets::clean( $data['widgets'] ) );
		} catch ( \InvalidArgumentException $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 400 );
		}
		$shape = BlockSpans::layoutObject( $source );
		wp_send_json( BlockSpans::restoreContainers( $data, self::fileShape( $shape->panels_data ?? $shape ) ) );
	}

	public function action_export_layout() {
		self::authorize();
		$source = isset( $_POST['panels_export_data'] ) && is_string( $_POST['panels_export_data'] ) ? wp_unslash( $_POST['panels_export_data'] ) : '';
		$data   = Layout::decode( $source );
		if ( ! Layout::validate( $data, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a complete layout to export.', 'siteorigin-panels' ) ), 400 );
		}
		$title = is_string( $data['name'] ?? null ) ? sanitize_title_with_dashes( $data['name'] ) : '';
		if ( $title !== '' ) {
			$data['id'] = $title;
		}
		$file = sanitize_file_name( $title ?: 'layout-' . gmdate( 'dmY' ) );
		header( 'Content-Disposition: attachment; filename="' . $file . '.json"' );
		wp_send_json( ClassicMaps::apply( $data, ClassicMaps::capture( $data, $source ) ) );
	}
}
