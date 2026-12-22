<?php
namespace SiteOrigin\Panels;

/** Shared read model for the read-only REST route and the WordPress Abilities API. */
class Layouts {
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public static function single() {
		static $service;
		if ( ! isset( $service ) ) {
			$service = new self();
		}
		return $service;
	}

	public function register_routes() {
		register_rest_route(
			'siteorigin-panels/v1',
			'/layouts/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'get_layout_permissions_check' ),
				'callback'            => array( $this, 'get_layout' ),
				'args'                => array(
					'id' => Routes::number( 1 ) + array( 'required' => true ),
				),
			)
		);
	}

	/** Direct PHP callers skip the REST and Abilities input schemas. */
	public static function requested_post( $request, string $key ): int {
		if ( ! is_array( $request ) && ! ( $request instanceof \ArrayAccess ) ) {
			return 0;
		}
		return Layout::positiveInt( $request[ $key ] ?? null, true );
	}

	private function mayRead( int $id ) {
		return $id && current_user_can( 'edit_post', $id ) ? true :
			new \WP_Error(
				'rest_cannot_read_layout',
				__( 'You need editing access to view this layout.', 'siteorigin-panels' ),
				array( 'status' => rest_authorization_required_code() )
			);
	}

	public function get_layout_permissions_check( $request ) {
		return $this->mayRead( self::requested_post( $request, 'id' ) );
	}

	public function get_layout( $request ) {
		$id         = self::requested_post( $request, 'id' );
		$permission = $this->mayRead( $id );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$sources = array();
		$result  = $this->records( $id, $sources );
		if ( ! is_wp_error( $result ) ) {
			foreach ( $sources as $key => $maps ) {
				if ( $maps ) {
					$data                                     = $result['layouts'][ $key ]['panels_data'];
					$result['layouts'][ $key ]['panels_data'] = ClassicMaps::apply( $data, $maps );
				}
			}
		}
		return rest_ensure_response( $result );
	}

	public function layout_block_name() {
		return Editor::BLOCK;
	}

	public function get_qualifying_block_layouts( $post ) {
		return $this->qualifying( $post );
	}

	private function qualifying( $post, &$sources = null ) {
		$list = array();
		if ( ! $post || ! Sources::hasLayout( $post->post_content ) ) {
			return $list;
		}
		$blocks = parse_blocks( $post->post_content );
		$types  = is_array( $sources ) ? BlockSpans::topLevelSources( $post->post_content, $blocks ) : array();
		foreach ( $blocks as $offset => $node ) {
			if ( ( $node['blockName'] ?? '' ) !== Editor::BLOCK || empty( $node['attrs']['panelsData'] ) ) {
				continue;
			}
			$data = Layout::decode( $node['attrs']['panelsData'] );
			if ( ! $data ) {
				continue;
			}
			$layout = apply_filters( 'siteorigin_panels_data', $data, (int) $post->ID );
			if ( is_array( $layout ) && $layout ) {
				if ( is_array( $sources ) ) {
					$raw       = $node['attrs']['panelsData'];
					$sources[] = ClassicMaps::capture( $layout, is_string( $raw ) ? $raw : ( $types[ $offset ] ?? null ) );
				}
				$list[] = array(
					'block_index' => count( $list ),
					'block_key'   => $offset,
					'panels_data' => $layout,
				);
			}
		}
		return $list;
	}

	public function read_layouts( $post_id ) {
		return $this->records( Layout::positiveInt( $post_id, true ) );
	}

	/** Keep the source container types separate from the PHP arrays consumed
	 * by extensions. Only JSON endpoints request the list of type hints. */
	public function records( int $id, &$sources = null ) {
		if ( is_array( $sources ) ) {
			$sources = array();
		}
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post ) {
			return new \WP_Error( 'rest_layout_not_found', __( 'The post could not be found.', 'siteorigin-panels' ), array( 'status' => 404 ) );
		}
		$entries = array();
		$stored  = get_post_meta( $id, 'panels_data', true );
		$classic = Layout::decode( $stored );
		if ( $classic ) {
			$classic = apply_filters( 'siteorigin_panels_data', $classic, $id );
			if ( is_array( $classic ) && $classic ) {
				if ( is_array( $sources ) ) {
					$sources[] = ClassicMaps::capture( $classic, ClassicMaps::source( $stored, ClassicMaps::read( $id, $stored ) ) );
				}
				$entries[] = array(
					'storage'     => 'meta',
					'block_index' => null,
					'panels_data' => $classic,
				);
			}
		}
		$blocks = $this->qualifying( $post, $sources );
		foreach ( $blocks as $entry ) {
			$entries[] = array(
				'storage'     => 'block',
				'block_index' => $entry['block_index'],
				'panels_data' => $entry['panels_data'],
			);
		}
		$source = is_array( $classic ) && $classic ? ( $blocks ? 'mixed' : 'meta' ) : ( $blocks ? 'block' : 'none' );
		return array(
			'post_id' => $id,
			'source'  => $source,
			'layouts' => $entries,
		);
	}
}
