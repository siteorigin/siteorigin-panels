<?php
namespace SiteOrigin\Panels;

/** No network access until the current editor opts in and opens a directory. */
final class LayoutDirectory {
	const PREFERENCE = 'so_panels_directory_enabled';
	const LIMIT      = 8388608;

	public static function enabled(): bool {
		return (bool) get_user_meta( get_current_user_id(), self::PREFERENCE, true );
	}

	public static function consent( bool $active ) {
		$user = get_current_user_id();
		if ( $active ) {
			update_user_meta( $user, self::PREFERENCE, true );
		} else {
			delete_user_meta( $user, self::PREFERENCE );
		}
		return array( 'enabled' => self::enabled() );
	}

	private static function error( $message, int $status = 502 ) {
		return new \WP_Error( 'siteorigin_panels_directory', $message, array( 'status' => $status ) );
	}

	private static function fetch( array $source, string $route, array $params, bool $listing, &$bytes = null ) {
		if ( ! self::enabled() ) {
			return self::error( __( 'Enable the layouts directory before requesting layouts from it.', 'siteorigin-panels' ), 403 );
		}
		$base = $source['url'] ?? '';
		if ( ! is_string( $base ) || wp_parse_url( $base, PHP_URL_SCHEME ) !== 'https' ) {
			return self::error( __( 'The layouts directory needs an HTTPS address.', 'siteorigin-panels' ), 400 );
		}
		$url = add_query_arg( $params + (array) ( $source['args'] ?? array() ), trailingslashit( $base ) . $route );
		if ( $listing ) {
			$url = apply_filters( 'siteorigin_panels_layouts_directory_url', $url );
		}
		if ( ! is_string( $url ) || wp_parse_url( $url, PHP_URL_SCHEME ) !== 'https' ) {
			return self::error( __( 'The directory address is unavailable.', 'siteorigin-panels' ), 400 );
		}
		$cache = '';
		if ( $listing && $params['search'] === '' ) {
			// Different editors may be entitled to different catalogs.
			$cache = 'so_dir_' . hash( 'sha256', get_current_user_id() . ' ' . get_user_locale() . ' ' . $url );
			$hit   = get_transient( $cache );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 2,
				'limit_response_size' => self::LIMIT + 1,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return self::error( __( 'The layouts directory is unavailable. Try again later.', 'siteorigin-panels' ) );
		}
		$body = wp_remote_retrieve_body( $response );
		$data = is_string( $body ) && strlen( $body ) <= self::LIMIT ? Layout::decode( $body ) : null;
		if ( ! $data || ( $listing && ! is_array( $data['items'] ?? null ) ) ) {
			return self::error( __( 'The layouts directory did not return a usable response.', 'siteorigin-panels' ) );
		}
		if ( $cache ) {
			set_transient( $cache, $data, DAY_IN_SECONDS );
		}
		if ( ! $listing ) {
			$bytes = $body;
		}
		return $data;
	}

	private static function terms( $values ): array {
		$terms = array();
		foreach ( (array) $values as $key => $name ) {
			if ( is_string( $name ) ) {
				$terms[ sanitize_key( $key ) ] = sanitize_text_field( $name );
			}
		}
		return $terms;
	}

	public static function query( array $source, string $type, string $search, int $page ) {
		$response = self::fetch(
			$source,
			'wp-admin/admin-ajax.php',
			array(
				'action' => 'query_layouts',
				'search' => rawurlencode( $search ),
				'page'   => $page,
			),
			true
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$items = array();
		foreach ( $response['items'] as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['slug'] ?? null ) || ! self::slug( $item['slug'] ) ) {
				continue;
			}
			$values = array(
				'type' => $type,
				'id'   => $item['slug'],
				'slug' => $item['slug'],
			);
			foreach ( array( 'title', 'access', 'description', 'category' ) as $field ) {
				$values[ $field ] = is_string( $item[ $field ] ?? null ) ? sanitize_text_field( $item[ $field ] ) : '';
			}
			if ( ! $values['title'] ) {
				$values['title'] = $values['id'];
			}
			foreach ( array( 'screenshot', 'preview' ) as $field ) {
				$values[ $field ] = is_string( $item[ $field ] ?? null ) ? esc_url_raw( $item[ $field ], array( 'https', 'http' ) ) : '';
			}
			$values['category'] = $values['category'] ? 'so-' . sanitize_title( $values['category'] ) : '';
			$niches             = array();
			foreach ( Layout::decode( $item['niches'] ?? array() ) ?: array() as $tag ) {
				if ( is_string( $tag ) && $tag !== '' ) {
					$niches[] = 'so-' . sanitize_title( $tag );
				}
			}
			$values['niches'] = $niches ? ' ' . implode( ' ', $niches ) : '';
			$values['class']  = trim( $values['category'] . $values['niches'] );
			$items[]          = $values;
		}
		return array(
			'title'         => sanitize_text_field( $source['title'] ?? '' ),
			'items'         => $items,
			'max_num_pages' => max( 1, (int) ( $response['max_num_pages'] ?? 1 ) ),
			'niches'        => self::terms( $response['niches'] ?? array() ),
			'categories'    => self::terms( $response['categories'] ?? array() ),
		);
	}

	private static function slug( string $value ): bool {
		return $value !== '' && strlen( $value ) < 250 && $value === Layout::identifier( $value );
	}

	public static function download( array $source, string $id, &$bytes = null ) {
		$bytes = null;
		if ( ! self::slug( $id ) ) {
			return self::error( __( 'Choose a layout from this directory.', 'siteorigin-panels' ), 400 );
		}
		return self::fetch(
			$source,
			'layout/' . rawurlencode( $id ) . '/',
			array( 'action' => 'download' ),
			false,
			$bytes
		);
	}
}
