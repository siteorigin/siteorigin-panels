<?php
namespace SiteOrigin\Panels;

/**
 * Classic post recovery belongs to the current author. A recovery point never
 * becomes a public revision or runs a widget's update callback. Expired entries
 * are disposable, just like WordPress's other temporary editor state.
 */
final class Drafts {
	public static function register() {
		register_rest_route(
			Routes::API,
			'/autosave',
			array(
				'methods'             => array( 'GET', 'POST', 'DELETE' ),
				'args'                => array(
					'postId'     => Routes::number( 1 ) + array( 'required' => true ),
					'editorUser' => Routes::number( 1 ),
					'base'       => array( 'type' => 'string' ),
					'token'      => array( 'type' => 'string' ),
					'panelsData' => array( 'type' => 'object' ),
				),
				'permission_callback' => array( self::class, 'allowed' ),
				'callback'            => array( self::class, 'handle' ),
			)
		);
	}

	public static function allowed( $request ) {
		// A REST token can be refreshed under a different account before the
		// Classic tab receives its next Heartbeat. Never move pending work to
		// that user's recovery slot. Older clients omit the identity hint.
		if ( isset( $request['editorUser'] ) && Layout::positiveInt( $request['editorUser'] ) !== get_current_user_id() ) {
			return false;
		}
		$id   = (int) $request['postId'];
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && ! wp_is_post_revision( $post ) && $post->post_status !== 'trash' &&
			in_array( $post->post_type, Settings::single()->types(), true ) &&
			get_current_user_id() && current_user_can( 'edit_post', $id );
	}

	public static function version( int $id ): string {
		if ( ! $id ) {
			return '';
		}
		$state = Documents::read( $id );
		$parts = array( get_current_blog_id(), $id, $state );
		if ( Sources::hasLayout( $state['content'] ) && ( ! $state['layout'] || Sources::secondary( $id, $state['layout'] ) ) ) {
			// Two audiences can both require an empty portable copy. A change
			// between them must still invalidate the other tab's write. Never
			// send the editor a digest of a password without a server secret.
			$password = (string) get_post_field( 'post_password', $id, 'raw' );
			$meta     = (array) get_post_meta( $id, 'siteorigin_premium_meta', true );
			$rule     = Audience::documentSettings( $meta ) ? $meta['toggle_visibility'] : null;
			if ( '' !== $password || null !== $rule ) {
				$parts[] = $password;
				$parts[] = $rule;
				return hash_hmac( 'sha256', serialize( $parts ), wp_salt( 'nonce' ) );
			}
		}
		return hash( 'sha256', serialize( $parts ) );
	}

	private static function key( int $id ): string {
		return 'so_panels_draft_' . get_current_user_id() . '_' . $id;
	}

	public static function clear( int $id, $token ): bool {
		if ( ! is_string( $token ) || $token === '' || ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		$key   = self::key( $id );
		$draft = get_transient( $key );
		return is_array( $draft ) && $token === $draft['token'] && delete_transient( $key );
	}

	private static function conflict() {
		return new \WP_Error(
			'so_panels_draft_changed',
			__( 'A newer version is available. Check the latest changes before saving again.', 'siteorigin-panels' ),
			array( 'status' => 409 )
		);
	}

	/** Retain PHP ordering in the draft itself, even if the live post is later rebuilt. */
	private static function ordered( $next, $prior, int $depth = 0 ) {
		if ( $depth > Layout::MAX_DEPTH ) {
			return null;
		}
		$doc = Layout::forWrite( $next, $prior );
		if ( ! $doc ) {
			return null;
		}
		$widgets = new WidgetHistory( (array) ( $prior['widgets'] ?? array() ) );
		foreach ( $doc['widgets'] as $key => $item ) {
			$info = Layout::info( $item );
			if ( ! array_key_exists( 'panels_data', $item ) || ! Layout::isBuilderWidget( $info['class'] ) ) {
				continue;
			}
			$before = $widgets->previous( $key, $item )['panels_data'] ?? null;
			if ( $before === $item['panels_data'] || is_string( $item['panels_data'] ) ) {
				// JSON strings already carry order. Keep opaque legacy bytes intact.
				continue;
			}
			$child = self::ordered( $item['panels_data'], Layout::decode( $before ), $depth + 1 );
			if ( ! $child ) {
				return null;
			}
			$doc['widgets'][ $key ]['panels_data'] = $child;
		}
		return $doc;
	}

	public static function handle( \WP_REST_Request $request ) {
		if ( ! self::allowed( $request ) ) {
			return new \WP_Error( 'so_panels_draft_forbidden', __( 'You cannot edit this document.', 'siteorigin-panels' ), array( 'status' => 403 ) );
		}
		$id     = (int) $request['postId'];
		$key    = self::key( $id );
		$method = $request->get_method();
		$none   = array( 'draft' => null );
		if ( $method === 'DELETE' ) {
			return self::clear( $id, $request['token'] ) || ! get_transient( $key ) ? $none : self::conflict();
		}
		$base = self::version( $id );
		if ( $method === 'POST' ) {
			if ( $request['base'] !== $base ) {
				return self::conflict();
			}
			if ( isset( $request['token'] ) ) {
				$prior = get_transient( $key );
				if ( ( $prior['token'] ?? '' ) !== $request['token'] ) {
					return self::conflict();
				}
			}
			$data = self::ordered( $request['panelsData'], Layout::decode( get_post_meta( $id, 'panels_data', true ) ) );
			if ( ! $data || wp_json_encode( $data, 0, 96 ) === false ) {
				return new \WP_Error( 'so_panels_draft_incomplete', __( 'The recovery copy is incomplete.', 'siteorigin-panels' ), array( 'status' => 400 ) );
			}
			$draft = array(
				'base'       => $base,
				'token'      => wp_generate_uuid4(),
				'modified'   => time(),
				'panelsData' => current_user_can( 'unfiltered_html' ) ? $data : Widgets::clean( $data ),
			);
			$json  = $request->get_body();
			if ( $json && is_string( $json ) ) {
				$raw  = json_decode( $json, false, 128, JSON_BIGINT_AS_STRING );
				$maps = ClassicMaps::capture( $draft['panelsData'], $raw->panelsData ?? null );
				if ( $maps ) {
					$draft['maps'] = $maps;
				}
			}
			if ( ! set_transient( $key, $draft, DAY_IN_SECONDS ) ) {
				return new \WP_Error( 'so_panels_draft_unavailable', __( 'Could not save a recovery copy.', 'siteorigin-panels' ), array( 'status' => 503 ) );
			}
			unset( $draft['panelsData'] );
		} else {
			$draft = get_transient( $key );
			if ( ! is_array( $draft ) || ! isset( $draft['base'], $draft['token'], $draft['modified'], $draft['panelsData'] ) ) {
				return $none;
			}
			$source = ClassicMaps::source( $draft['panelsData'], (array) ( $draft['maps'] ?? array() ) );
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				$draft['panelsData'] = Widgets::clean( $draft['panelsData'] );
			}
			$order = Layout::order( $draft['panelsData'] );
			if ( $order ) {
				$draft['order'] = $order;
			}
			if ( $source ) {
				$draft['panelsData'] = BlockSpans::restoreContainers( $draft['panelsData'], $source );
			}
		}
		unset( $draft['maps'] );
		$draft['stale'] = $draft['base'] !== $base;
		unset( $draft['base'] );
		$response = rest_ensure_response( array( 'draft' => $draft ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
