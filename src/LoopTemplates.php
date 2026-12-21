<?php
namespace SiteOrigin\Panels;

/** Resolve only templates advertised by a theme or a registered provider. */
final class LoopTemplates {
	private static $catalogs  = array();
	private static $filtering = false;

	private static function relative( $name ): string {
		if ( ! is_string( $name ) || strpos( $name, "\0" ) !== false ) {
			return '';
		}
		$name = ltrim( wp_normalize_path( trim( $name ) ), '/' );
		return validate_file( $name ) === 0 && preg_match( '~^(?:[\w.-]+/)*[\w.-]+\.php\z~i', $name ) ? $name : '';
	}

	private static function file( $root, $relative ): string {
		$root = realpath( $root );
		if ( ! $root || ! $relative ) {
			return '';
		}
		$file = realpath( $root . '/' . $relative );
		return $file && strpos( $file, $root . DIRECTORY_SEPARATOR ) === 0 && is_file( $file ) && is_readable( $file ) ? $file : '';
	}

	private static function scan( array $roots ): array {
		$key = serialize( $roots );
		if ( array_key_exists( $key, self::$catalogs ) ) {
			return self::$catalogs[ $key ];
		}
		$files = array();
		foreach ( $roots as $root ) {
			$prefix = trailingslashit( $root );
			foreach ( array( '', '*/', '*/*/' ) as $level ) {
				foreach ( array( 'content', 'loop' ) as $stem ) {
					foreach ( glob( $prefix . $level . $stem . '*.php' ) ?: array() as $hit ) {
						$name = self::relative( substr( $hit, strlen( $prefix ) ) );
						if ( $name && ! isset( $files[ $name ] ) ) {
							$file = self::file( $root, $name );
							if ( $file ) {
								$files[ $name ] = $file;
							}
						}
					}
				}
			}
		}
		self::$catalogs[ $key ] = $files;
		return $files;
	}

	public static function available(): array {
		$theme = array( get_template_directory(), get_stylesheet_directory() );
		$roots = (array) apply_filters( 'siteorigin_panels_postloop_template_directory', $theme );
		// Child theme overrides take precedence when both trees have this filename.
		$roots = array_unique( array_reverse( array_filter( $roots, 'is_string' ) ) );
		$files = self::scan( $roots );
		if ( self::$filtering ) {
			return $files;
		}
		self::$filtering = true;
		try {
			$names = apply_filters( 'siteorigin_panels_postloop_templates', array_keys( $files ) );
		} finally {
			self::$filtering = false;
		}
		$allowed = array();
		foreach ( (array) $names as $candidate ) {
			$name = self::relative( $candidate );
			if ( ! $name ) {
				continue;
			}
			if ( isset( $files[ $name ] ) ) {
				$allowed[ $name ] = $files[ $name ];
				continue;
			}
			// A provider may explicitly advertise a plugin-relative filename.
			foreach ( array_merge( $roots, array( WP_PLUGIN_DIR ) ) as $root ) {
				$file = self::file( $root, $name );
				if ( $file ) {
					$allowed[ $name ] = $file;
					break;
				}
			}
		}
		ksort( $allowed );
		return $allowed;
	}

	public static function find( $names ): string {
		$paths = self::available();
		foreach ( (array) $names as $name ) {
			$key = self::relative( $name );
			if ( isset( $paths[ $key ] ) ) {
				return $paths[ $key ];
			}
		}
		return '';
	}

	public static function labels(): array {
		$labels = array();
		foreach ( self::available() as $name => $path ) {
			$headers         = get_file_data( $path, array( 'label' => 'Loop Name' ) );
			$labels[ $name ] = $headers['label'] ? wp_strip_all_tags( $headers['label'] ) : $name;
		}
		return $labels;
	}
}
