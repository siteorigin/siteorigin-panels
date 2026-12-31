<?php
namespace SiteOrigin\Panels;

/**
 * WordPress routes post and metadata calls to the active site. A callback can
 * legitimately visit other blogs, but it must return before a save continues.
 */
final class EditContext {
	private $user;
	private $path;
	private $changed = false;

	public function __construct() {
		$this->user = get_current_user_id();
		$this->path = self::path();
	}

	/** Honor WordPress's edit window, including expiry and the current user's own lock. */
	public static function lockError( int $id ) {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( wp_check_post_lock( $id ) ) {
			return new \WP_Error( 'so_write_locked', __( 'Another user is editing this page.', 'siteorigin-panels' ) );
		}
		return null;
	}

	private static function path(): array {
		$path   = $GLOBALS['_wp_switched_stack'] ?? array();
		$path[] = get_current_blog_id();
		return $path;
	}

	/** Restore the caller's site path without ever switching back to a more privileged account. */
	public function onSite(): bool {
		$path = self::path();
		if ( $path === $this->path ) {
			return true;
		}
		$this->changed = true;
		$common        = 0;
		while ( isset( $path[ $common ], $this->path[ $common ] ) && $path[ $common ] === $this->path[ $common ] ) {
			++$common;
		}
		if ( ! $common || ! is_multisite() ) {
			return false;
		}
		// Site switches themselves call extensions. Stop on any unexpected
		// change and never manipulate WordPress's switch stack directly.
		while ( count( $path ) > $common ) {
			array_pop( $path );
			if ( ! restore_current_blog() || self::path() !== $path ) {
				return false;
			}
		}
		foreach ( array_slice( $this->path, $common ) as $site ) {
			$path[] = $site;
			if ( ! switch_to_blog( $site ) || self::path() !== $path ) {
				return false;
			}
		}
		return true;
	}

	/** Once interrupted, the same write may clean up its own staged values only. */
	public function current(): bool {
		if ( $this->user !== get_current_user_id() ) {
			$this->changed = true;
		}
		return $this->onSite() && ! $this->changed;
	}

	/**
	 * A write hook can run between WordPress selecting a database table and
	 * invalidating the object cache. Return to the correct site before core
	 * continues. A nested operation has its own caller and its own scope.
	 */
	private function during( array $hooks, callable $save ) {
		$depth  = count( $GLOBALS['wp_current_filter'] ?? array() ) + 1;
		$finish = function ( $value = null ) use ( $depth ) {
			if ( count( $GLOBALS['wp_current_filter'] ?? array() ) === $depth ) {
				$this->current();
			}
			return $value;
		};
		foreach ( $hooks as $hook ) {
			add_filter( $hook, $finish, PHP_INT_MAX );
		}
		try {
			return $save();
		} finally {
			foreach ( $hooks as $hook ) {
				remove_filter( $hook, $finish, PHP_INT_MAX );
			}
			$this->current();
		}
	}

	public function metadata( callable $save ) {
		if ( ! is_multisite() ) {
			return $save();
		}
		return $this->during(
			array(
				'get_post_metadata',
				'default_post_metadata',
				'add_post_metadata',
				'add_post_meta',
				'added_post_meta',
				'update_post_metadata',
				'update_post_meta',
				'update_postmeta',
				'updated_post_meta',
				'updated_postmeta',
				'delete_post_metadata',
				'delete_post_meta',
				'delete_postmeta',
				'deleted_post_meta',
				'deleted_postmeta',
			),
			$save
		);
	}

	public function insert( callable $save ) {
		return $this->during(
			array(
				'wp_revisions_to_keep',
				'wp_save_post_revision_post_has_changed',
				'wp_insert_post_empty_content',
				'wp_insert_post_data',
				'save_post',
				'wp_insert_post',
				'wp_after_insert_post',
				'_wp_put_post_revision',
			),
			$save
		);
	}

	/** Option hooks run on both sides of core choosing the current site's table. */
	public function option( string $name, callable $save ) {
		return $this->during(
			array(
				"sanitize_option_{$name}",
				"pre_option_{$name}",
				'add_option',
				"add_option_{$name}",
				'added_option',
				'delete_option',
				"delete_option_{$name}",
				'deleted_option',
			),
			$save
		);
	}

	public function revision( int $id ) {
		return $this->insert(
			static function () use ( $id ) {
				return wp_save_post_revision( $id );
			}
		);
	}

	public function clearPost( int $id ) {
		$this->during(
			array( 'clean_object_term_cache', 'clean_post_cache', 'clean_page_cache' ),
			static function () use ( $id ) {
				clean_post_cache( $id );
			}
		);
	}

	/** Remove a draft created by the current operation. Honor a core deletion veto. */
	public function discard( int $id, string $type ): bool {
		if ( ! $id || ! $this->onSite() ) {
			return false;
		}
		$remove = static function () use ( $id ) {
			wp_delete_post( $id, true );
		};
		if ( is_multisite() ) {
			$hooks = array(
				'pre_delete_post',
				'before_delete_post',
				'delete_term_relationships',
				'deleted_term_relationships',
				'clean_object_term_cache',
				'delete_post_metadata_by_mid',
				"delete_post_{$type}",
				'delete_post',
				"deleted_post_{$type}",
				'deleted_post',
				'clean_post_cache',
				'clean_page_cache',
				'after_delete_post',
			);
			$this->metadata(
				function () use ( $hooks, $remove ) {
					$this->during( $hooks, $remove );
				}
			);
		} else {
			$remove();
		}
		// A short-circuit filter may return the post without removing it.
		if ( ! $this->onSite() ) {
			return false;
		}
		wp_cache_delete( $id, 'posts' );
		return ! get_post( $id );
	}
}
