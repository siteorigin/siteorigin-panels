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
					'id' => array(
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 1,
					),
				),
			)
		);
	}

	public function get_layout_permissions_check( $request ) {
		return current_user_can( 'edit_post', (int) $request['id'] ) ? true :
			new \WP_Error(
				'rest_cannot_read_layout',
				__( 'You need editing access to view this layout.', 'siteorigin-panels' ),
				array( 'status' => rest_authorization_required_code() )
			);
	}

	public function get_layout( $request ) {
		$permission = $this->get_layout_permissions_check( $request );
		return is_wp_error( $permission ) ? $permission : rest_ensure_response( $this->read_layouts( (int) $request['id'] ) );
	}

	public function layout_block_name() {
		return Editor::BLOCK;
	}

	public function get_qualifying_block_layouts( $post ) {
		$list = array();
		if ( ! $post || ! has_block( Editor::BLOCK, $post->post_content ) ) {
			return $list;
		}
		foreach ( parse_blocks( $post->post_content ) as $offset => $node ) {
			if ( ( $node['blockName'] ?? '' ) !== Editor::BLOCK || empty( $node['attrs']['panelsData'] ) ) {
				continue;
			}
			$data = Layout::decode( $node['attrs']['panelsData'] );
			if ( ! $data ) {
				continue;
			}
			$layout = apply_filters( 'siteorigin_panels_data', $data, (int) $post->ID );
			if ( is_array( $layout ) && $layout ) {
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
		$id   = (int) $post_id;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post ) {
			return new \WP_Error( 'rest_layout_not_found', __( 'The post could not be found.', 'siteorigin-panels' ), array( 'status' => 404 ) );
		}
		$entries = array();
		$classic = Layout::decode( get_post_meta( $id, 'panels_data', true ) );
		if ( $classic ) {
			$classic = apply_filters( 'siteorigin_panels_data', $classic, $id );
			if ( is_array( $classic ) && $classic ) {
				$entries[] = array(
					'storage'     => 'meta',
					'block_index' => null,
					'panels_data' => $classic,
				);
			}
		}
		$blocks = $this->get_qualifying_block_layouts( $post );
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
