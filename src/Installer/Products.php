<?php
namespace SiteOrigin\Installer;

defined( 'ABSPATH' ) || exit;

/** The same catalog supplies the screen and the allowlist for each action. */
final class Products {
	private static function pluginFile( string $slug, array $installed ): string {
		$standard = $slug . '/' . $slug . '.php';
		if ( isset( $installed[ $standard ] ) ) {
			return $standard;
		}
		$inside = array();
		foreach ( $installed as $path => $header ) {
			if ( dirname( $path ) === $slug ) {
				$inside[] = $path;
			}
		}
		// A directory with several plugin headers needs the regular Plugins screen.
		return count( $inside ) > 1 ? '' : ( $inside[0] ?? $standard );
	}

	private static function catalog(): array {
		$entries = array(
			'siteorigin-premium' => array( 'SiteOrigin Premium', 'plugins', 100, 'premium-documentation' ),
			'siteorigin-panels'  => array( 'Page Builder by SiteOrigin', 'plugins', 95, 'page-builder/documentation' ),
			'so-widgets-bundle'  => array( 'SiteOrigin Widgets Bundle', 'plugins', 90, 'widgets-bundle/getting-started' ),
			'so-css'             => array( 'SiteOrigin CSS', 'plugins', 85, 'css/getting-started' ),
			'siteorigin-corp'    => array( 'Corp', 'themes', 80, 'corp' ),
			'siteorigin-unwind'  => array( 'Unwind', 'themes', 75, 'unwind' ),
			'siteorigin-north'   => array( 'North', 'themes', 70, 'north' ),
			'vantage'            => array( 'Vantage', 'themes', 65, 'vantage' ),
			'origami'            => array( 'Origami', 'themes', 60, 'origami' ),
		);
		$list    = array();
		foreach ( $entries as $slug => $entry ) {
			list( $name, $type, $weight, $guide ) = $entry;
			$list[ $slug ]                        = compact( 'name', 'type', 'weight' );
			if ( $type === 'themes' ) {
				$list[ $slug ]['demo'] = 'https://demo.siteorigin.com/' . $guide . '/';
				$guide                .= '-documentation';
			}
			$list[ $slug ]['documentation'] = 'https://siteorigin.com/' . $guide . '/';
		}
		$list = (array) apply_filters( 'siteorigin_installer_products', $list );
		if ( defined( 'SITEORIGIN_PREMIUM_VERSION' ) || ! apply_filters( 'siteorigin_premium_upgrade_teaser', true ) ) {
			unset( $list['siteorigin-premium'] );
		}
		return $list;
	}

	/** Read installed versions and WordPress's update cache without a directory request. */
	public static function all(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugins = get_plugins();
		$updates = get_site_transient( 'update_plugins' );
		$themes  = get_site_transient( 'update_themes' );
		$items   = array();
		foreach ( self::catalog() as $slug => $item ) {
			if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,100}\z/', $slug ) ||
				! is_array( $item ) || ! is_string( $item['name'] ?? null ) ||
				! in_array( $item['type'] ?? '', array( 'plugins', 'themes' ), true ) ) {
				continue;
			}
			$theme = $item['type'] === 'themes';
			$file  = $theme ? $slug : self::pluginFile( $slug, $plugins );
			if ( ! $file ) {
				continue;
			}
			if ( $theme ) {
				$installed = wp_get_theme( $slug );
				$exists    = $installed->exists();
				$current   = $exists ? (string) $installed->get( 'Version' ) : '';
				$active    = get_stylesheet() === $slug;
				$new       = $themes->response[ $slug ]['new_version'] ?? '';
			} else {
				$exists  = isset( $plugins[ $file ] );
				$current = $plugins[ $file ]['Version'] ?? '';
				$active  = is_plugin_active( $file );
				$new     = $updates->response[ $file ]->new_version ?? '';
			}
			$update         = $exists && is_string( $new ) && $new && version_compare( $current, $new, '<' );
			$items[ $slug ] = array(
				'file'      => $file,
				'installed' => $current,
				'version'   => $update ? $new : $current,
				'update'    => $update,
				'status'    => $exists ? ( $active ? false : 'activate' ) : 'install',
			) + $item;
		}
		return $items;
	}

	public static function tasks( string $slug, array $entry ): array {
		$theme = $entry['type'] === 'themes';
		$tasks = array();
		if ( $entry['status'] === 'install' && $slug !== 'siteorigin-premium' ) {
			$tasks[] = 'install';
		}
		if ( $entry['update'] ) {
			$tasks[] = 'update';
		}
		if ( $entry['status'] === 'activate' ) {
			if ( $theme ) {
				$themeObject = wp_get_theme( $slug );
				if ( current_user_can( 'switch_themes' ) && ! $themeObject->errors() && ( ! is_multisite() || $themeObject->is_allowed() ) ) {
					$tasks[] = 'activate';
				}
			} elseif ( current_user_can( 'activate_plugins' ) && current_user_can( 'activate_plugin', $entry['file'] ) ) {
				$tasks[] = 'activate';
			}
		}
		return $tasks;
	}

	/**
	 * Core obtains the latest directory release. Never accept a client package
	 * URL, version, filesystem path or download for SiteOrigin Premium.
	 */
	private static function install( string $slug, bool $theme, $upgrader ) {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		$args = array(
			'slug'   => $slug,
			'fields' => array( 'sections' => false ),
		);
		$info = $theme ? themes_api( 'theme_information', $args ) : plugins_api( 'plugin_information', $args );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		$url = $info->download_link ?? '';
		if ( ( $info->slug ?? null ) !== $slug || ! is_string( $url ) ||
			! preg_match( '~^https://downloads\.wordpress\.org/' . ( $theme ? 'theme' : 'plugin' ) . '/' . preg_quote( $slug, '~' ) . '(?:\.[a-z0-9_-]+)*\.zip\z~i', $url ) ) {
			return new \WP_Error( 'so_installer_directory', __( 'WordPress could not confirm this download. Open the directory to check availability.', 'siteorigin-panels' ) );
		}
		return $upgrader->install( $url );
	}

	public static function change( string $slug, string $type, string $task ) {
		if ( ! \SiteOrigin_Installer::user_has_permission() || ! apply_filters( 'siteorigin_add_installer', true ) ) {
			return new \WP_Error( 'so_installer_permission', __( 'The SiteOrigin Installer is unavailable for this account.', 'siteorigin-panels' ) );
		}
		$items   = self::all();
		$product = $items[ $slug ] ?? null;
		if ( ! $product || $product['type'] !== $type || ! in_array( $task, self::tasks( $slug, $product ), true ) ) {
			return new \WP_Error( 'so_installer_action', __( 'That action is no longer available. Refresh the Installer and check the current status.', 'siteorigin-panels' ) );
		}
		$theme = $type === 'themes';
		$file  = $product['file'];
		if ( $task === 'activate' ) {
			if ( $theme ) {
				switch_theme( $slug );
				$result = get_stylesheet() === $slug;
			} else {
				$result = activate_plugin( $file );
				$result = is_wp_error( $result ) ? $result : is_plugin_active( $file );
			}
		} else {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			$skin = new \WP_Ajax_Upgrader_Skin();
			$tool = $theme ? new \Theme_Upgrader( $skin ) : new \Plugin_Upgrader( $skin );
			if ( $task === 'install' ) {
				$result = self::install( $slug, $theme, $tool );
			} else {
				// The single-plugin upgrader expects its own browser screen to
				// reactivate the plugin. Use the core dashboard's AJAX path for
				// one product so active and inactive states both survive.
				$batch  = $tool->bulk_upgrade( array( $file ) );
				$result = is_array( $batch ) ? ( $batch[ $file ] ?? false ) : $batch;
			}
			if ( is_wp_error( $skin->result ) ) {
				$result = $skin->result;
			} elseif ( method_exists( $skin, 'get_errors' ) && $skin->get_errors()->get_error_code() ) {
				$result = $skin->get_errors();
			}
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new \WP_Error( 'so_installer_incomplete', __( 'WordPress could not finish. Check the Plugins or Themes screen for details.', 'siteorigin-panels' ) );
		}
		delete_transient( 'siteorigin_installer_product_data' );
		return true;
	}
}
