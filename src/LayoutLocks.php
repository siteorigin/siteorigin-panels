<?php
namespace SiteOrigin\Panels;

/**
 * The core REST controllers verify the request and its permissions before this
 * filter runs. Keep a pending request from a former editor off the live layout.
 */
final class LayoutLocks extends \WP_REST_Controller {
	public static function dispatch( $response, $request, $route, $handler ) {
		$callback = $handler['callback'] ?? null;
		if ( null !== $response || ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) ) {
			return $response;
		}

		$controller = $callback[0];
		$method     = $callback[1] ?? '';
		$update     = 'update_item' === $method && $controller instanceof \WP_REST_Posts_Controller;
		// Core changeset 54130 made autosaves respect this lock in WordPress 6.1.
		$legacy = 'create_item' === $method && get_class( $controller ) === 'WP_REST_Autosaves_Controller' &&
			version_compare( $GLOBALS['wp_version'], '6.1', '<' );
		if ( ! $update && ! $legacy ) {
			return $response;
		}
		$id   = Layout::positiveInt( $request['id'] ?? null );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || ( $legacy && ( (int) $post->post_author !== get_current_user_id() ||
			! in_array( $post->post_status, array( 'draft', 'auto-draft' ), true ) ) ) ) {
			return $response;
		}
		$lock = EditContext::lockError( $id );
		if ( ! $lock ) {
			return $response;
		}
		$body = $request['content'] ?? '';
		if ( is_array( $body ) ) {
			$body = $body['raw'] ?? '';
		}
		if ( ! ( is_string( $body ) && Sources::hasLayout( $body ) ) && ! Sources::owns( $post ) ) {
			return $response;
		}
		$lock->add_data( array( 'status' => 409 ) );
		if ( $update || ! current_user_can( 'edit_post', $id ) ) {
			return $lock;
		}

		// Use the post type's own protected preparation method, including its
		// REST validation filters, and let core manage the author's one revision.
		$type   = get_post_type_object( $post->post_type );
		$writer = $type ? $type->get_rest_controller() : null;
		if ( ! $writer instanceof \WP_REST_Posts_Controller ) {
			return $lock;
		}
		if ( ! defined( 'DOING_AUTOSAVE' ) ) {
			define( 'DOING_AUTOSAVE', true );
		}
		$prepared = $writer->prepare_item_for_database( $request );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$prepared->ID = $id;
		$revision     = $controller->create_post_autosave( (array) $prepared );
		if ( is_wp_error( $revision ) ) {
			return $revision;
		}
		$saved = $revision ? get_post( $revision ) : null;
		if ( ! $saved || (int) wp_is_post_autosave( $saved ) !== $id ) {
			return $lock;
		}
		$request->set_param( 'context', 'edit' );
		return rest_ensure_response( $controller->prepare_item_for_response( $saved, $request ) );
	}
}
