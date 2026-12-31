<?php
namespace SiteOrigin\Panels;

/** Discovery and import of theme presets, editable posts and opt-in directories. */
class Library {
	use LibraryRequests;

	const LAYOUT_URL       = 'https://layouts.siteorigin.com/';
	const PAGE_SIZE        = 16;
	const VALID_MIME_TYPES = array( 'application/json', 'text/plain', 'text/html' );

	// Scoped to a single lookup. Catalog filters always receive plain PHP arrays.
	private static $selection;

	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_filter( 'siteorigin_panels_external_layout_directories', array( $this, 'filter_directories' ), 8 );
		add_filter( 'siteorigin_panels_prebuilt_layouts', array( $this, 'get_local_layouts' ), 8 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		foreach ( array(
			'layouts_query'    => 'action_get_prebuilt_layouts',
			'get_layout'       => 'action_get_prebuilt_layout',
			'import_layout'    => 'action_import_layout',
			'export_layout'    => 'action_export_layout',
			'directory_enable' => 'action_directory_enable',
		) as $action => $callback ) {
			add_action( 'wp_ajax_so_panels_' . $action, array( $this, $callback ) );
		}
	}

	public function filter_directories( $directories ) {
		if ( apply_filters( 'siteorigin_panels_layouts_directory_enabled', true ) ) {
			$directories['siteorigin'] = array(
				'title' => __( 'Layouts Directory', 'siteorigin-panels' ),
				'url'   => self::LAYOUT_URL,
				'args'  => array(),
			);
		}
		return $directories;
	}

	public function get_directories() {
		$all = apply_filters( 'siteorigin_panels_external_layout_directories', array() );
		return is_array( $all ) ? array_filter( $all, 'is_array' ) : array();
	}

	/** Earlier menu clients encoded directory names. Prefer an exact match for literal plus signs. */
	private function directory( string $source ) {
		$name        = substr( $source, 10 );
		$directories = $this->get_directories();
		return $directories[ $name ] ?? $directories[ urldecode( $name ) ] ?? null;
	}

	public function post_types() {
		// Extensions can share templates without enabling the page editor
		// for their post type. The same allowlist governs browsing and loading.
		$candidates = apply_filters( 'siteorigin_panels_library_post_types', Settings::single()->types() );
		$types      = array();
		foreach ( (array) $candidates as $key ) {
			if ( ! is_string( $key ) || $key === '' || in_array( $key, $types, true ) ) {
				continue;
			}
			$type = get_post_type_object( $key );
			if ( $type && ! empty( $type->cap->edit_posts ) && current_user_can( $type->cap->edit_posts ) ) {
				$types[] = $key;
			}
		}
		return $types;
	}

	public function sources(): array {
		$sources = array();
		foreach ( $this->post_types() as $type ) {
			$object                      = get_post_type_object( $type );
			$sources[ 'clone_' . $type ] = array(
				'title'    => $object->labels->name,
				'external' => false,
			);
		}
		foreach ( $this->get_directories() as $id => $directory ) {
			$sources[ 'directory-' . $id ] = array(
				'title'    => sanitize_text_field( $directory['title'] ?? $id ),
				'external' => true,
			);
		}
		return $sources;
	}

	/** Filters may hide, rename or reorder sources. They cannot grant access to a post type. */
	public function menu( array $layouts ): array {
		$sources = $this->sources();
		$base    = array(
			'layouts'       => (object) $layouts,
			'layoutSources' => (object) $sources,
		);
		if ( ! has_filter( 'siteorigin_panels_layout_tabs' ) ) {
			return $base;
		}
		$tabs    = $layouts ? array( 'prebuilt' => __( 'Prebuilt Layouts', 'siteorigin-panels' ) ) : array();
		$aliases = array();
		foreach ( $sources as $key => $item ) {
			if ( $item['external'] ) {
				$old             = 'directory-' . urlencode( substr( $key, 10 ) );
				$aliases[ $old ] = $key;
				$tabs[ $old ]    = $item['title'];
			}
		}
		$tabs['import'] = __( 'Import/Export', 'siteorigin-panels' );
		foreach ( $sources as $key => $item ) {
			if ( ! $item['external'] ) {
				/* translators: %s is a plural post type label such as Pages. */
				$tabs[ $key ] = sprintf( __( 'Clone: %s', 'siteorigin-panels' ), $item['title'] );
			}
		}
		$filtered = apply_filters( 'siteorigin_panels_layout_tabs', $tabs );
		if ( ! is_array( $filtered ) ) {
			return $base;
		}
		$visible = array();
		$actions = array();
		foreach ( $filtered as $key => $title ) {
			if ( ! is_string( $title ) ) {
				continue;
			}
			$key   = $aliases[ $key ] ?? $key;
			$title = sanitize_text_field( $title );
			if ( $key === 'import' || $key === 'prebuilt' ) {
				$actions[ $key ] = $title;
			} elseif ( isset( $sources[ $key ] ) ) {
				$visible[ $key ] = array( 'title' => $title ) + $sources[ $key ];
			}
		}
		return array(
			'layouts'       => (object) ( isset( $actions['prebuilt'] ) ? $layouts : array() ),
			'layoutSources' => (object) $visible,
			'layoutTabs'    => (object) $actions,
		);
	}

	/** A legacy public decoder also owns a temporary upload passed to it. */
	public function decode_panels_data( $data, $file = null ) {
		$result = is_string( $data ) ? Layout::decode( $data ) : null;
		if ( is_string( $file ) && $file !== '' && ! is_link( $file ) && is_file( $file ) ) {
			if ( is_uploaded_file( $file ) || realpath( dirname( $file ) ) === realpath( sys_get_temp_dir() ) ) {
				unlink( $file );
			}
		}
		if ( $result === null ) {
			wp_die( __( 'This file does not contain a layout.', 'siteorigin-panels' ), '', 400 );
		}
		return $result;
	}

	private static function json( $path, &$bytes = null ) {
		if ( ! is_string( $path ) || strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== 'json' || ! stream_is_local( $path ) ) {
			return null;
		}
		$path = realpath( $path );
		if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > LayoutDirectory::LIMIT ) {
			return null;
		}
		$bytes = file_get_contents( $path );
		// Match file uploads and keep the same JSON for restoring object-shaped fields.
		if ( is_string( $bytes ) && 0 === strpos( $bytes, "\xEF\xBB\xBF" ) ) {
			$bytes = substr( $bytes, 3 );
		}
		return Layout::decode( $bytes );
	}

	private static function remember( $id, $bytes ) {
		if ( self::$selection && self::$selection['id'] === (string) $id ) {
			self::$selection['bytes'] = $bytes;
		}
	}

	private static function screenshot( string $path ): string {
		$root = trailingslashit( wp_normalize_path( realpath( WP_CONTENT_DIR ) ?: WP_CONTENT_DIR ) );
		// Earlier themes can ship several formats for one layout. Keep their chosen preview.
		foreach ( array( 'png', 'gif', 'jpeg', 'jpg', 'webp' ) as $extension ) {
			$file = realpath( substr( $path, 0, -4 ) . $extension );
			if ( $file && is_file( $file ) ) {
				$file = wp_normalize_path( $file );
				if ( strpos( $file, $root ) === 0 ) {
					return content_url( substr( $file, strlen( $root ) ) );
				}
			}
		}
		return '';
	}

	private static function label( $value, string $fallback ): string {
		return ! empty( $value ) && ( is_string( $value ) || is_int( $value ) ) ? (string) $value : $fallback;
	}

	public function get_local_layouts() {
		$layouts = func_get_args()[0] ?? array();
		$folders = array( get_template_directory() . '/siteorigin-page-builder-layouts' );
		if ( is_child_theme() ) {
			$folders[] = get_stylesheet_directory() . '/siteorigin-page-builder-layouts';
		}
		foreach ( (array) apply_filters( 'siteorigin_panels_local_layouts_directories', $folders ) as $folder ) {
			$base = is_string( $folder ) && $folder !== '' ? realpath( $folder ) : false;
			if ( ! $base || ! is_dir( $base ) || ! is_readable( $base ) ) {
				continue;
			}
			foreach ( new \DirectoryIterator( $base ) as $candidate ) {
				if ( $candidate->isLink() || ! $candidate->isFile() || strtolower( $candidate->getExtension() ) !== 'json' ) {
					continue;
				}
				$file = $candidate->getPathname();
				$item = self::json( $file, $bytes );
				if ( ! $item || ! Layout::validate( Layout::decode( $item['panels_data'] ?? $item ), true ) ) {
					continue;
				}
				// Titles can be translated or shared by several distinct numeric presets.
				$title = self::label( $item['name'] ?? null, pathinfo( $file, PATHINFO_FILENAME ) );
				$id    = sanitize_title_with_dashes( self::label( $item['id'] ?? null, $title ) );
				if ( $id === '' ) {
					continue;
				}
				$item['id']         = $id;
				$item['name']       = sanitize_text_field( $title );
				$item['screenshot'] = is_string( $item['screenshot'] ?? null ) && $item['screenshot'] !== '' ? esc_url_raw( $item['screenshot'] ) : self::screenshot( $file );
				$layouts[ $id ]     = $item;
				self::remember( $id, $bytes );
			}
		}
		return $layouts;
	}

	public function load_layout( $id, $name, $json_file, $screenshot = false ) {
		$layout = self::json( $json_file, $bytes );
		if ( ! $layout ) {
			return array();
		}
		self::remember( $id, $bytes );
		$layout = apply_filters( 'siteorigin_panels_load_layout_' . $id, $layout );
		return is_array( $layout ) ? $layout + array(
			'name'       => sanitize_text_field( $name ),
			'screenshot' => is_string( $screenshot ) ? esc_url_raw( $screenshot ) : '',
		) : array();
	}

	private static function unavailable() {
		return new \WP_Error( 'so_layout_missing', __( 'This layout is unavailable or cannot be edited.', 'siteorigin-panels' ), array( 'status' => 404 ) );
	}

	/** A listing has no requested ID. A lookup may be scoped to one editing session. */
	public static function catalog( string $id = '', int $postId = 0 ): array {
		return (array) apply_filters( 'siteorigin_panels_prebuilt_layouts', array(), compact( 'id', 'postId' ) );
	}

	private static function presets( string $search, int $postId ): array {
		$items  = array();
		$needle = remove_accents( $search );
		foreach ( self::catalog( '', $postId ) as $id => $layout ) {
			if ( ! is_array( $layout ) ) {
				continue;
			}
			$name        = sanitize_text_field( $layout['name'] ?? $id );
			$description = sanitize_text_field( $layout['description'] ?? '' );
			if ( '' !== $needle ) {
				$label = remove_accents( $name . ' ' . $description );
				$match = function_exists( 'mb_stripos' ) ? mb_stripos( $label, $needle, 0, 'UTF-8' ) : stripos( $label, $needle );
				if ( false === $match ) {
					continue;
				}
			}
			$items[] = array(
				'id'          => (string) $id,
				'type'        => 'prebuilt',
				'title'       => $name,
				'description' => $description,
				'screenshot'  => is_string( $layout['screenshot'] ?? null ) ? esc_url_raw( $layout['screenshot'] ) : '',
			);
		}
		return array(
			'items'         => $items,
			'title'         => __( 'Theme Defined Layouts', 'siteorigin-panels' ),
			'max_num_pages' => 1,
		);
	}

	private static function cloneable( $post, &$sources = null ): array {
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) || ! in_array( $post->post_status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
			return array();
		}
		$read = Layouts::single()->records( $post->ID, $sources );
		return is_wp_error( $read ) ? array() : $read['layouts'];
	}

	private function posts( string $type, string $search, int $page ) {
		if ( ! in_array( $type, $this->post_types(), true ) ) {
			return self::unavailable();
		}
		$object = get_post_type_object( $type );
		$args   = array(
			'post_type'              => $type,
			'post_status'            => array( 'publish', 'draft', 'private', 'pending', 'future' ),
			'posts_per_page'         => self::PAGE_SIZE,
			'paged'                  => $page,
			's'                      => $search,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => false,
			'perm'                   => 'editable',
		);
		if ( ! current_user_can( $object->cap->edit_others_posts ) ) {
			$args['author'] = get_current_user_id();
		}
		// Filter before pagination. An editor with hundreds of ordinary pages
		// should not have to page through empty results to find one layout.
		$query       = new \WP_Query();
		$withLayouts = static function ( $where, $active ) use ( $query ) {
			global $wpdb;
			if ( $active !== $query ) {
				return $where;
			}
			$needle = '%' . $wpdb->esc_like( 'wp:' . Editor::BLOCK ) . '%';
			return $where . $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_content LIKE %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} so_layout WHERE so_layout.post_id = {$wpdb->posts}.ID AND so_layout.meta_key = %s ) )",
				$needle,
				'panels_data'
			);
		};
		add_filter( 'posts_where', $withLayouts, 10, 2 );
		try {
			$query->query( $args );
		} finally {
			remove_filter( 'posts_where', $withLayouts );
		}
		$items = array();
		foreach ( $query->posts as $post ) {
			$entries = self::cloneable( $post );
			foreach ( $entries as $index => $entry ) {
				$name = get_the_title( $post ) ?: __( 'Untitled', 'siteorigin-panels' );
				if ( count( $entries ) > 1 ) {
					$name .= ' (' . ( $index + 1 ) . ')';
				}
				$items[] = array(
					'id'         => $index ? $post->ID . ':' . $index : $post->ID,
					'title'      => wp_strip_all_tags( $name ),
					'screenshot' => get_the_post_thumbnail_url( $post, 'medium' ) ?: '',
					'type'       => 'clone_' . $type,
				);
			}
		}
		return array(
			'title'         => $object->labels->name,
			'items'         => $items,
			'max_num_pages' => max( 1, $query->max_num_pages ),
		);
	}

	public function query( string $type, string $search, int $page, int $postId = 0 ) {
		if ( $type === 'prebuilt' ) {
			$result = self::presets( $search, $postId );
		} elseif ( strpos( $type, 'clone_' ) === 0 ) {
			$result = $this->posts( substr( $type, 6 ), $search, $page );
		} elseif ( strpos( $type, 'directory-' ) === 0 ) {
			$source = $this->directory( $type );
			$result = $source ? LayoutDirectory::query( $source, $type, $search, $page ) : self::unavailable();
		} else {
			return self::unavailable();
		}
		return is_wp_error( $result ) ? $result : apply_filters( 'siteorigin_panels_layouts_result', $result, $type );
	}

	private static function preset( $id, int $postId ) {
		$presets = self::catalog( $id, $postId );
		$layout  = $presets[ $id ] ?? null;
		if ( ! is_array( $layout ) ) {
			return null;
		}
		if ( isset( $layout['filename'] ) ) {
			$file = self::json( $layout['filename'], $bytes );
			if ( ! $file ) {
				return null;
			}
			self::remember( $id, $bytes );
			$layout = $file + $layout;
		}
		return apply_filters( 'siteorigin_panels_prebuilt_layout', $layout, $id );
	}

	/** Timestamps, open panels and form IDs belong to the original editing session. */
	private static function reset( array $fields, int $depth = 0 ): array {
		if ( $depth > 96 ) {
			throw new \InvalidArgumentException( __( 'The imported widget has too many nested fields.', 'siteorigin-panels' ) );
		}
		unset( $fields['_sow_form_id'], $fields['_sow_form_timestamp'] );
		foreach ( $fields as $key => $child ) {
			if ( $key === 'so_field_container_state' ) {
				$fields[ $key ] = 'closed';
			} elseif ( is_array( $child ) ) {
				$fields[ $key ] = self::reset( $child, $depth + 1 );
			}
		}
		return $fields;
	}

	public static function normalize( $source, bool $filter, bool $restrict ) {
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( ! is_array( $source ) && ! is_string( $source ) ) {
			return self::unavailable();
		}
		$data = Layout::decode( $source['panels_data'] ?? $source );
		if ( ! $data ) {
			return self::unavailable();
		}
		if ( $filter ) {
			unset( $data['name'], $data['screenshot'], $data['filename'] );
			$data = apply_filters( 'siteorigin_panels_data', $data, false );
		}
		$data = EditorCopy::layout( $data );
		if ( ! $data ) {
			return self::unavailable();
		}
		try {
			$data['widgets'] = self::reset( $data['widgets'] );
			$data            = StyleFields::single()->remove_invalid_styles( $data );
			return $restrict || ! current_user_can( 'unfiltered_html' ) ? Widgets::clean( $data ) : $data;
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'so_import_invalid', $error->getMessage(), array( 'status' => 400 ) );
		}
	}

	public function item( string $source, string $id, int $postId = 0 ) {
		return $this->select( $source, $id, $postId, false );
	}

	/** Respect filters, widget cleanup and the caller's permissions before restoring object types. */
	private static function imported( $input, $bytes, bool $restrict, bool $json ) {
		$clean = self::normalize( $input, true, $restrict );
		if ( ! $json || ! is_array( $clean ) ) {
			return $clean;
		}
		$payload = $input['panels_data'] ?? $input;
		$shape   = BlockSpans::layoutObject( is_string( $payload ) ? $payload : $bytes );
		if ( ! $shape ) {
			return $clean;
		}
		return BlockSpans::restoreContainers( $clean, self::fileShape( $shape->panels_data ?? $shape ) );
	}

	private function select( string $source, string $id, int $postId, bool $json ) {
		if ( $source === 'prebuilt' ) {
			// An extension can request another preset while assembling this one.
			$previous        = self::$selection;
			self::$selection = $json ? array( 'id' => $id ) : null;
			try {
				$preset = self::preset( $id, $postId );
				$bytes  = self::$selection['bytes'] ?? null;
			} finally {
				self::$selection = $previous;
			}
			return self::imported( $preset, $bytes, false, $json );
		}
		if ( strpos( $source, 'directory-' ) === 0 ) {
			$directory = $this->directory( $source );
			if ( ! $directory ) {
				return self::unavailable();
			}
			$input = LayoutDirectory::download( $directory, $id, $bytes );
			return self::imported( $input, $bytes, true, $json );
		}
		$type = substr( $source, 6 );
		if ( strpos( $source, 'clone_' ) !== 0 || ! in_array( $type, $this->post_types(), true ) || ! preg_match( '/^([1-9][0-9]*)(?::([0-9]+))?\z/', $id, $matches ) ) {
			return self::unavailable();
		}
		$sourceId = Layout::positiveInt( $matches[1] );
		$position = ltrim( $matches[2] ?? '', '0' );
		$index    = Layout::positiveInt( $position );
		if ( ! $sourceId || ( $position !== '' && ! $index ) ) {
			return self::unavailable();
		}
		$post = get_post( $sourceId );
		if ( ! $post || $post->post_type !== $type ) {
			return self::unavailable();
		}
		$types   = $json ? array() : null;
		$layouts = self::cloneable( $post, $types );
		$layout  = $layouts[ $index ]['panels_data'] ?? null;
		$copy    = self::normalize( $layout, false, false );
		if ( ! is_array( $copy ) || empty( $types[ $index ] ) ) {
			return $copy;
		}
		// Reindex the surviving shape in the same order as EditorCopy. Never
		// bring the unfiltered values or original widget form IDs into a copy.
		$typed = ClassicMaps::apply( $layout, $types[ $index ] );
		return BlockSpans::restoreContainers( $copy, self::fileShape( wp_json_encode( $typed ) ) );
	}
}
