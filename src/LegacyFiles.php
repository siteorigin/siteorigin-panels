<?php
namespace SiteOrigin\Panels;

/** Theme widgets resolve child theme files first, then parent, then the plugin. */
final class LegacyFiles {
	public static function folders( bool $images ): array {
		$sub   = $images ? '/widgets/img' : '/widgets';
		$local = $images ? '/widgets/img' : '/widgets/widgets';
		$roots = array(
			get_stylesheet_directory() . $sub => get_stylesheet_directory_uri() . $sub,
			get_template_directory() . $sub   => get_template_directory_uri() . $sub,
			dirname( SITEORIGIN_PANELS_BASE_FILE ) . $local => siteorigin_panels_url( $local ),
		);
		$roots = $images ? apply_filters( 'siteorigin_widget_image_folders', $roots ) : apply_filters( 'siteorigin_widget_folders', $roots );
		$valid = array();
		foreach ( (array) $roots as $path => $url ) {
			if ( is_string( $path ) && is_string( $url ) && $path !== '' && wp_is_stream( $path ) === false ) {
				$valid[ untrailingslashit( $path ) ] = untrailingslashit( $url );
			}
		}
		return $valid;
	}

	/** No path outside the registered folder, including symlink targets. */
	public static function file( string $root, string $relative ) {
		if ( ! preg_match( '~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\.[A-Za-z0-9]+$~D', $relative ) || wp_is_stream( $root ) ) {
			return null;
		}
		$base = realpath( $root );
		if ( ! $base ) {
			return null;
		}
		$path = realpath( $base . DIRECTORY_SEPARATOR . $relative );
		if ( ! $path || strpos( $path, $base . DIRECTORY_SEPARATOR ) !== 0 || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		return $path;
	}

	public static function image( string $path ): string {
		if ( ! preg_match( '/\.(?:png|jpe?g|webp|gif|svg|avif)\z/i', $path ) ) {
			return '';
		}
		foreach ( self::folders( true ) as $directory => $url ) {
			if ( self::file( $directory, $path ) ) {
				$link = $url . '/' . $path;
				return esc_url_raw( is_ssl() ? set_url_scheme( $link, 'https' ) : $link, array( 'http', 'https' ) );
			}
		}
		return '';
	}

	/** Templates and presets are code and must come from an installed plugin or theme. */
	public static function program( array $paths, string $source ) {
		$trusted = array( get_stylesheet_directory(), get_template_directory(), WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, dirname( SITEORIGIN_PANELS_BASE_FILE ) );
		foreach ( $paths as $root ) {
			$path = self::file( $root, $source );
			if ( ! $path || substr( $path, -4 ) !== '.php' ) {
				continue;
			}
			foreach ( $trusted as $folder ) {
				$allowed = realpath( $folder );
				if ( $allowed && strpos( $path, $allowed . DIRECTORY_SEPARATOR ) === 0 ) {
					return $path;
				}
			}
		}
		return null;
	}
}
