<?php
namespace SiteOrigin\Panels;

/** Resolve only an author's selection. A crawler must never pick the first image from raw blocks. */
final class SharedPhotos {
	public static function selected( int $post, string $key, string $suffix ): string {
		$id = get_post_meta( $post, $key . $suffix, true );
		if ( ! empty( $id ) ) {
			// An ID follows changes to the attachment, its parent and its current URL.
			return self::attachment( $id );
		}
		return self::custom( $post, get_post_meta( $post, $key, true ) );
	}

	private static function attachment( $id ): string {
		$id = MediaCache::id( $id );
		if ( ! $id || ! wp_attachment_is_image( $id ) || PortableMedia::restricted( $id ) ) {
			return '';
		}
		return esc_url_raw( (string) wp_get_attachment_image_url( $id, 'full' ), array( 'http', 'https' ) );
	}

	/** Older custom social images can have just a URL, including a local thumbnail. */
	public static function custom( int $post, $url ): string {
		if ( empty( $url ) ) {
			return self::attachment( get_post_thumbnail_id( $post ) );
		}
		if ( ! is_string( $url ) || ! preg_match( '~^https?://~i', $url ) || preg_match( '/[\s{}\[\]<>"\x00-\x1f]|%%/', $url ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$uploads   = wp_get_upload_dir();
		$base      = $uploads['baseurl'] ?? '';
		$directory = $base ? untrailingslashit( set_url_scheme( $base, 'relative' ) ) : '';
		$file      = rawurldecode( $parts['path'] ?? '' );
		if ( $directory && 0 === strpos( $file, $directory . '/' ) ) {
			$original = preg_replace( '/-\d+x\d+(?=\.[^.\/]+$)/', '', $file );
			$origin   = untrailingslashit( $base );
			foreach ( array_unique( array( $file, $original ) ) as $path ) {
				$id = attachment_url_to_postid( $origin . substr( $path, strlen( $directory ) ) );
				if ( $id && ( ! wp_attachment_is_image( $id ) || PortableMedia::restricted( $id ) ) ) {
					return '';
				}
			}
		}
		return esc_url_raw( $url, array( 'https', 'http' ) );
	}
}
