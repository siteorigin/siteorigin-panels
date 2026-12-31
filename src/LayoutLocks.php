<?php
namespace SiteOrigin\Panels;

/**
 * The core REST controllers verify the request and its permissions before this
 * filter runs. Keep a pending request from a former editor off the live layout.
 */
final class LayoutLocks extends \WP_REST_Controller {
	private $request;
	private $id;
	private $filter;
	private $stale = false;
	private $saved;
	private $base;

	const HEADER = 'X-SiteOrigin-Layout-Base';

	public static function dispatch( $response, $request, $route, $handler ) {
		$callback = $handler['callback'] ?? null;
		if ( null !== $response || ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) ) {
			return $response;
		}

		$controller = $callback[0];
		$method     = $callback[1] ?? '';
		$update     = 'update_item' === $method && $controller instanceof \WP_REST_Posts_Controller;
		$autosave   = 'create_item' === $method && get_class( $controller ) === 'WP_REST_Autosaves_Controller';
		// Core changeset 54130 made autosaves respect this lock in WordPress 6.1.
		$legacy  = $autosave && version_compare( $GLOBALS['wp_version'], '6.1', '<' );
		$version = $update || $autosave ? $request->get_header( self::HEADER ) : null;
		if ( ! $update && ! $legacy && null === $version ) {
			return $response;
		}
		$id   = Layout::positiveInt( $request['id'] ?? null );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post ) {
			return $response;
		}
		$prefix = $id . ':' . get_current_user_id() . ':';
		if ( null !== $version && strpos( $version, $prefix ) !== 0 ) {
			return self::changed();
		}
		$native = null;
		if ( $version === $prefix . 'native:raw' ) {
			// Older HTTP sites lack Web Crypto. Compare the same exact bytes
			// from this authenticated JSON body and keep them out of the post.
			$native = $request->get_json_params()['siteoriginNativeBase'] ?? null;
			unset( $request['siteoriginNativeBase'] );
		}
		// For a published post or another author's draft the autosave is
		// a private revision. It never advances the active page's version.
		if ( $autosave && ( (int) $post->post_author !== get_current_user_id() ||
			! in_array( $post->post_status, array( 'draft', 'auto-draft' ), true ) ) ) {
			return $response;
		}
		$lock = EditContext::lockError( $id );
		if ( ( ! $lock && null === $version ) || ( $lock && $autosave && ! $legacy ) ) {
			return $response;
		}
		$body = $request['content'] ?? '';
		if ( is_array( $body ) ) {
			$body = $body['raw'] ?? '';
		}
		// A guarded editor can remove its last Layout and later undo that
		// removal. Keep rotating its version until the editor is reloaded.
		if ( null === $version && ! ( is_string( $body ) && Sources::hasLayout( $body ) ) && ! Sources::owns( $post ) ) {
			return $response;
		}
		if ( ! $lock ) {
			// WordPress treats two tabs using the same account as one editor.
			// Only the active Gutenberg post editor sends this optional hint.
			if ( strpos( $version, $prefix . 'native:' ) === 0 ) {
				// The tab saved ordinary WordPress content before inserting its
				// first Layout. Plain saves deliberately issue no Layout token.
				$prior   = $post->post_content;
				$matches = $version === $prefix . 'native:raw' ? $native === $prior :
					$version === $prefix . 'native:' . hash( 'sha256', $prior );
				if ( ! current_user_can( 'edit_post', $id ) || ! $matches || ! is_string( $body ) ||
					! Sources::hasLayout( $body ) || Sources::hasLayout( $prior ) ) {
					return self::changed();
				}
				$version = $prefix . Drafts::version( $id );
			} elseif ( ! self::matches( $id, $version ) ) {
				return self::changed();
			}
			$watch          = new self();
			$watch->request = $request;
			$watch->id      = $id;
			$watch->base    = $version;
			$watch->filter  = 'rest_pre_insert_' . $post->post_type;
			add_filter( $watch->filter, array( $watch, 'tag' ), 1, 2 );
			add_filter( 'wp_insert_post_empty_content', array( $watch, 'recheck' ), PHP_INT_MAX, 2 );
			add_filter( 'rest_request_after_callbacks', array( $watch, 'finish' ), PHP_INT_MAX, 3 );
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

	private static function matches( $id, $version ): bool {
		return current_user_can( 'edit_post', $id ) &&
			$version === $id . ':' . get_current_user_id() . ':' . Drafts::version( $id );
	}

	private static function changed(): \WP_Error {
		return new \WP_Error(
			'so_layout_changed',
			__( 'The saved page or signed-in account has changed. Download your edited layouts before reloading.', 'siteorigin-panels' ),
			array( 'status' => 409 )
		);
	}

	/** Identify only this request's prepared post. An extension may perform a
	 * separate edit to the same page while the widget settings are validated. */
	public function tag( $post, $request ) {
		if ( $request === $this->request && $post instanceof \stdClass ) {
			$post->_so_layout_request = spl_object_hash( $request );
		}
		return $post;
	}

	/** Validate at core's pre-write veto point, after every REST callback.
	 * Older WordPress versions can skip the last rest_pre_insert priority
	 * if an extension removes its own filter during a nested save. */
	public function recheck( $empty, $post ) {
		if ( $empty || $this->id !== (int) ( $post['ID'] ?? 0 ) ||
			( $post['_so_layout_request'] ?? null ) !== spl_object_hash( $this->request ) ) {
			return $empty;
		}
		wp_cache_delete( $this->id, 'posts' );
		wp_cache_delete( $this->id, 'post_meta' );
		if ( ! self::matches( $this->id, $this->base ) || EditContext::lockError( $this->id ) ) {
			$this->stale = true;
			return true;
		}
		add_action( 'wp_after_insert_post', array( $this, 'written' ), 10, 2 );
		return $empty;
	}

	/** Rotate only from a real write to this post, never a preview, an
	 * autosave revision or a later editor's version read after the response. */
	public function written( $id, $post ) {
		if ( $this->id === $id && null === $this->saved && $post->post_content === get_post_field( 'post_content', $id, 'raw' ) ) {
			$this->saved = Drafts::version( $id );
		}
	}

	public function finish( $response, $handler, $request ) {
		if ( $request !== $this->request ) {
			return $response;
		}
		remove_filter( $this->filter, array( $this, 'tag' ), 1 );
		remove_filter( 'wp_insert_post_empty_content', array( $this, 'recheck' ), PHP_INT_MAX );
		remove_filter( 'rest_request_after_callbacks', array( $this, 'finish' ), PHP_INT_MAX );
		remove_action( 'wp_after_insert_post', array( $this, 'written' ) );
		if ( $this->stale && is_wp_error( $response ) && 'empty_content' === $response->get_error_code() ) {
			return self::changed();
		}
		if ( $this->saved && $response instanceof \WP_REST_Response && $response->get_status() < 300 &&
			$this->id === (int) ( $response->data['id'] ?? 0 ) ) {
			$response->data['siteoriginDocumentVersion'] = $this->saved;
		}
		return $response;
	}
}
