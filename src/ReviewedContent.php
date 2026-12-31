<?php
namespace SiteOrigin\Panels;

use SiteOrigin\Widgets\ImportedAuthor;

/**
 * Keep one reviewed change independent of other saves run by WordPress hooks.
 * A marker travels through core's input array and is never a post column.
 */
final class ReviewedContent {
	private $context;
	private $id;
	private $body;
	private $original;
	private $post;
	private $version;
	private $undo;
	private $import;

	public function __construct( int $id, string $original, string $body, callable $undo, $import = null ) {
		$this->context  = new EditContext();
		$this->import   = $import;
		$this->id       = $id;
		$this->original = $original;
		$this->post     = self::fields( $id );
		$this->body     = $body;
		$this->version  = Documents::reviewVersion( $id );
		$this->undo     = $undo;
	}

	public static function conflict() {
		return new \WP_Error( 'so_conversion_stale', __( 'The page changed during conversion. Review the latest version first.', 'siteorigin-panels' ) );
	}

	/** Avoid looking up ancestors and taxonomy terms when comparing post fields. */
	private static function fields( int $id ): array {
		$post = get_post( $id );
		return $post ? get_object_vars( $post ) : array();
	}

	/** Fields a conversion must leave alone, even if a filter rewrites the save. */
	public static function identity( array $source, bool $slashed = false ): array {
		$values = array();
		foreach ( array( 'post_title', 'post_name', 'post_type', 'post_parent', 'post_author', 'post_excerpt', 'post_status', 'post_password', 'menu_order' ) as $key ) {
			if ( ! isset( $source[ $key ] ) || ! is_scalar( $source[ $key ] ) ) {
				return array();
			}
			$value          = (string) $source[ $key ];
			$values[ $key ] = $slashed ? wp_unslash( $value ) : $value;
		}
		return $values;
	}

	public function current( int $id, string $body ): bool {
		return $this->context->current() && $id === $this->id && $body === $this->body &&
			current_user_can( 'edit_post', $id ) && ( ! $this->import || $this->import->matches( $id ) ) &&
			( $this->post['post_content'] ?? null ) === $this->original &&
			self::fields( $id ) === $this->post &&
			Documents::reviewVersion( $id ) === $this->version && $this->context->current();
	}

	/** Normal editor saves still use the site's usual content filters. */
	public static function update( int $id, string $body, $review = null ) {
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'so_write_denied', __( 'You cannot change this document.', 'siteorigin-panels' ) );
		}
		// WP_Post::to_array() includes a virtual page_template. Without an
		// explicit empty input core may try to save a provider's archive
		// template after it has already replaced the post body.
		$post = array(
			'ID'            => $id,
			'post_content'  => $body,
			'page_template' => '',
		);
		if ( $review instanceof self && ! $review->current( $id, $body ) ) {
			return self::conflict();
		}
		// A multilingual slug filter may propose a different translation's
		// address on a content-only update. Let independent saves run normally.
		$name     = (string) get_post_field( 'post_name', $id, 'raw' );
		$depth    = count( $GLOBALS['wp_current_filter'] ?? array() ) + 1;
		$preserve = static function ( $value, $proposed, $target ) use ( $name, $id, $depth ) {
			return $name !== '' && (int) $target === $id && count( $GLOBALS['wp_current_filter'] ) === $depth ? $name : $value;
		};
		add_filter( 'pre_wp_unique_post_slug', $preserve, PHP_INT_MAX, 3 );
		try {
			return $review instanceof self ? $review->commit( $post ) : wp_update_post( wp_slash( $post ), true );
		} finally {
			remove_filter( 'pre_wp_unique_post_slug', $preserve, PHP_INT_MAX );
		}
	}

	/**
	 * Core has no veto after wp_insert_post_data. If a pre_post_update
	 * listener completed another edit, decline only the outer wpdb update.
	 * Core wpdb can stop before the transition hooks. Early SQLite drivers
	 * still try to execute an empty query and need a valid zero-row result.
	 */
	private function decline( int $depth ): callable {
		global $wpdb;
		$start = "UPDATE `{$wpdb->posts}` SET ";
		$end   = " WHERE `ID` = {$this->id}";
		$empty = $wpdb instanceof \WP_SQLite_DB ? 'SELECT 1 WHERE 0 = 1' : '';
		return static function ( $query ) use ( $start, $end, $depth, $empty ) {
			if ( count( $GLOBALS['wp_current_filter'] ) === $depth && is_string( $query ) &&
				strpos( $query, $start ) === 0 && substr( $query, -strlen( $end ) ) === $end ) {
				return $empty;
			}
			return $query;
		};
	}

	/** A database drop-in may bypass the query filter. Guard its exact write. */
	private function revertWrite( array $prior, array $columns, \WP_Post $saved ) {
		if ( ! $this->context->onSite() || ! isset( $prior['post_content'] ) || $saved->post_content !== $this->body ) {
			return;
		}
		// Restore only columns core actually overwrote. Extension fields and
		// values changed again after the write belong to their own authors.
		$set    = array();
		$where  = array( 'ID = %d', 'HEX(post_content) = HEX(%s)', 'post_modified_gmt = %s' );
		$values = array();
		$match  = array( $this->id, $this->body, $saved->post_modified_gmt );
		$fields = array(
			'post_content',
			'post_title',
			'post_excerpt',
			'post_name',
			'post_password',
			'post_author',
			'post_date',
			'post_date_gmt',
			'post_content_filtered',
			'post_status',
			'post_type',
			'comment_status',
			'ping_status',
			'to_ping',
			'pinged',
			'post_modified',
			'post_modified_gmt',
			'post_parent',
			'menu_order',
			'post_mime_type',
			'guid',
		);
		foreach ( $fields as $field ) {
			if ( ! isset( $prior[ $field ], $columns[ $field ], $saved->$field ) ||
				(string) $columns[ $field ] !== (string) $saved->$field || (string) $saved->$field === (string) $prior[ $field ] ) {
				continue;
			}
			$set[]    = "`$field` = %s";
			$values[] = $prior[ $field ];
			if ( $field !== 'post_content' && $field !== 'post_modified_gmt' ) {
				$where[] = in_array( $field, array( 'post_author', 'post_parent', 'menu_order' ), true ) ?
					"`$field` = %d" : "HEX(`$field`) = HEX(%s)";
				$match[] = $saved->$field;
			}
		}
		if ( ! $set ) {
			return;
		}
		global $wpdb;
		$restored = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only literal column names from the list above. Every value has a placeholder. WP 5.9 lacks identifier placeholders.
				"UPDATE {$wpdb->posts} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ),
				array_merge( $values, $match )
			)
		);
		if ( $restored === 1 ) {
			clean_post_cache( $this->id );
			call_user_func( $this->undo );
		}
	}

	private function commit( array $fields ) {
		// Only a checked importer rewrite is a second WXR save. A conversion,
		// recovery or an edit triggered by another plugin is a normal write.
		if ( $this->import instanceof ImportUpdate && is_callable( array( ImportedAuthor::class, 'mark' ) ) ) {
			$fields = ImportedAuthor::mark( $fields );
		}
		$marker                      = wp_unique_id( 'so-reviewed-' );
		$fields['_so_panels_review'] = $marker;
		$changed                     = false;
		$conflict                    = false;
		$pending                     = false;
		$late                        = null;
		$decline                     = null;
		$depth                       = count( $GLOBALS['wp_current_filter'] ?? array() ) + 1;

		// Core can still decline the update after content_save_pre, including KSES.
		$check = function ( $empty, $post ) use ( $marker, &$changed, &$conflict ) {
			if ( ( $post['_so_panels_review'] ?? null ) === $marker ) {
				$conflict = ! $this->current( (int) ( $post['ID'] ?? 0 ), $this->body );
				$filtered = wp_unslash( $post['post_content'] ?? '' );
				$changed  = $filtered !== $this->body && ( ! $this->import || ! is_string( $filtered ) || ! $this->import->matchesEscaped( $filtered ) );
				return $empty || $conflict || $changed;
			}
			return $empty;
		};

		// A later filter cannot cancel wp_update_post. Use current values if
		// another save completed during the filter, and undo our staged metadata
		// before core can create a revision that mixes the two documents.
		$guard  = function ( $data, $post ) use ( $marker, &$changed, &$conflict, &$pending ) {
			if ( ( $post['_so_panels_review'] ?? null ) !== $marker ) {
				return $data;
			}
			$id       = (int) ( $post['ID'] ?? 0 );
			$conflict = ! $this->current( $id, $this->body );
			if ( ! $conflict && $this->import && is_string( $data['post_content'] ?? null ) ) {
				// An import runs the normal block save filters to generate the public
				// copy. Use that result when identifying our own write for rollback.
				$this->body = wp_unslash( $data['post_content'] );
			}
			$changed = wp_unslash( $data['post_content'] ?? '' ) !== $this->body ||
				self::identity( $data, true ) !== self::identity( $this->post );
			if ( $conflict || $changed ) {
				$live = self::fields( $id );
				if ( $live ) {
					$data = wp_slash( array_intersect_key( $live, $data ) );
				}
			}
			if ( ( $changed || $conflict ) && $this->context->onSite() ) {
				call_user_func( $this->undo );
			}
			$pending = true;
			return $data;
		};
		$before = function ( $id, $columns ) use ( $depth, &$pending, &$changed, &$conflict, &$late, &$decline ) {
			if ( ! $pending || (int) $id !== $this->id || count( $GLOBALS['wp_current_filter'] ) !== $depth ) {
				return;
			}
			$pending = false;
			// Another request or an importer may have changed the row without
			// invalidating the post cached earlier in this request. Core will
			// invalidate it again as part of a successful update.
			if ( $this->context->onSite() ) {
				wp_cache_delete( $this->id, 'posts' );
			}
			if ( ! $changed && ! $conflict ) {
				$conflict = ( $this->import && ! $this->import->readable() ) || ! $this->current( $this->id, $this->body );
			}
			if ( $changed || $conflict ) {
				$late = array( self::fields( $this->id ), $columns );
				if ( $this->context->onSite() ) {
					call_user_func( $this->undo );
				}
				$decline = $this->decline( $depth );
				add_filter( 'query', $decline, PHP_INT_MIN );
			}
		};
		$after  = function ( $id, $post ) use ( $depth, &$late ) {
			if ( $late && (int) $id === $this->id && count( $GLOBALS['wp_current_filter'] ) === $depth ) {
				$this->revertWrite( $late[0], $late[1], $post );
				$late = null;
			}
		};
		add_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
		add_action( 'pre_post_update', $before, PHP_INT_MAX, 2 );
		add_action( 'post_updated', $after, PHP_INT_MIN, 2 );
		try {
			$result = wp_update_post( wp_slash( $fields ), true );
		} finally {
			if ( $decline ) {
				remove_filter( 'query', $decline, PHP_INT_MIN );
			}
			remove_action( 'pre_post_update', $before, PHP_INT_MAX );
			remove_action( 'post_updated', $after, PHP_INT_MIN );
			remove_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
		}
		if ( $conflict ) {
			return self::conflict();
		}
		if ( $changed ) {
			return new \WP_Error( 'so_refresh_filtered', __( 'A save filter would have changed the reviewed content. Check the page and its save filters before trying again.', 'siteorigin-panels' ) );
		}
		return $result;
	}
}
