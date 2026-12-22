<?php
namespace SiteOrigin\Panels;

/** Prepare for a deliberate downgrade to the dynamic-only block in Page Builder 2. */
final class Rollback {
	const BACKUP = '_so_before_rollback';
	const AREAS  = '_so_before_rollback_widget_block';

	private static function scan( array $blocks, array &$flags, int $depth = 0 ) {
		if ( $depth > 128 ) {
			throw new \InvalidArgumentException( __( 'This document has too many nested groups to verify.', 'siteorigin-panels' ) );
		}
		foreach ( $blocks as $block ) {
			if ( $block['blockName'] !== Editor::BLOCK ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					self::scan( $block['innerBlocks'], $flags, $depth + 1 );
				}
				continue;
			}
			$inner = trim( $block['innerHTML'] ?? '' );
			if ( $inner === '' && empty( $block['innerBlocks'] ) ) {
				$flags[] = null;
				continue;
			}
			$attrs = $block['attrs'] ?? array();
			if ( ! empty( $block['innerBlocks'] ) || $inner !== ( $attrs['contentPreview'] ?? null ) ||
				! Portable::recognizes( $inner ) || ! Layout::complete( Layout::decode( $attrs['panelsData'] ?? null ) ) ) {
				throw new \InvalidArgumentException( __( 'A Layout block contains unrecognized or edited HTML. Review the page before downgrading.', 'siteorigin-panels' ) );
			}
			$flags[] = true;
		}
	}

	public static function prepare( string $content, &$count = 0 ): string {
		$count = 0;
		if ( ! Sources::hasLayout( $content ) ) {
			return $content;
		}
		$flags = array();
		self::scan( parse_blocks( $content ), $flags );
		$count = count( array_filter( $flags ) );
		return BlockSpans::collapse( $content, $flags );
	}

	/** A positive ID identifies a post. Zero is the block widgets option. */
	public static function saved( int $id ): bool {
		return $id ? metadata_exists( 'post', $id, self::BACKUP ) : get_option( self::AREAS, null ) !== null;
	}

	private static function transform( int $id, $before, &$count ) {
		if ( $id ) {
			return self::prepare( $before, $count );
		}
		if ( ! is_array( $before ) ) {
			throw new \InvalidArgumentException( __( 'The block widgets option is not in the expected format.', 'siteorigin-panels' ) );
		}
		$count = 0;
		foreach ( $before as $number => $widget ) {
			if ( is_numeric( $number ) && is_string( $widget['content'] ?? null ) ) {
				$before[ $number ]['content'] = self::prepare( $widget['content'], $found );
				$count                       += $found;
			}
		}
		return $before;
	}

	private static function digest( $value ): string {
		return hash( 'sha256', maybe_serialize( $value ) );
	}

	private static function plan( int $id, bool $restore ) {
		if ( $id < 0 || ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'so_downgrade_access', __( 'Only a site administrator can prepare a downgrade.', 'siteorigin-panels' ) );
		}
		if ( $id ) {
			$post = get_post( $id );
			if ( ! $post || ! current_user_can( 'edit_post', $id ) || wp_is_post_revision( $id ) ||
				in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ||
				in_array( $post->post_type, array( 'attachment', 'customize_changeset', 'oembed_cache' ), true ) ) {
				return new \WP_Error( 'so_downgrade_access', __( 'Select an editable post, page, pattern or template.', 'siteorigin-panels' ) );
			}
			if ( function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $id ) ) {
				return new \WP_Error( 'so_downgrade_locked', __( 'Another user is editing this post.', 'siteorigin-panels' ) );
			}
			$current = $post->post_content;
			$backup  = get_post_meta( $id, self::BACKUP, true );
		} else {
			if ( ! current_user_can( 'edit_theme_options' ) ) {
				return new \WP_Error( 'so_downgrade_access', __( 'You cannot change widget areas.', 'siteorigin-panels' ) );
			}
			$current = get_option( 'widget_block', array() );
			$backup  = get_option( self::AREAS );
		}
		$exists = self::saved( $id );
		$token  = self::digest( array( get_current_blog_id(), get_current_user_id(), $id, $restore, $current, $backup ) );
		$next   = $current;
		$count  = 0;
		try {
			if ( $exists ) {
				// A reverse operation is safe only for the precise bytes we wrote.
				// Prove the saved copy still reduces to that document as well.
				if ( ! isset( $backup['original'], $backup['after'] ) ||
					( $id ? ! is_string( $backup['original'] ) : ! is_array( $backup['original'] ) ) ||
					self::digest( $current ) !== $backup['after'] ||
					self::transform( $id, $backup['original'], $count ) !== $current || ! $count ) {
					return new \WP_Error( 'so_downgrade_changed', __( 'The document changed after preparation. Undo other plugin conversions in reverse order and review any newer edits.', 'siteorigin-panels' ) );
				}
				if ( $restore ) {
					$next = $backup['original'];
				} else {
					$count = 0;
				}
			} elseif ( ! $restore ) {
				$next   = self::transform( $id, $current, $count );
				$backup = array(
					'original' => $current,
					'after'    => self::digest( $next ),
				);
			}
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'so_downgrade_unknown', $e->getMessage() );
		}
		return compact( 'token', 'count', 'current', 'next', 'backup', 'exists' );
	}

	public static function inspect( int $id, bool $restore = false ) {
		$context = new EditContext();
		$plan    = self::plan( $id, $restore );
		if ( ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		return is_wp_error( $plan ) ? $plan : array_intersect_key( $plan, array_flip( array( 'token', 'count', 'exists' ) ) );
	}

	private static function reserve( int $id, array $backup, EditContext $context ): bool {
		if ( $id ) {
			$created = $context->metadata(
				static function () use ( $id, $backup ) {
					return add_post_meta( $id, self::BACKUP, wp_slash( $backup ), true );
				}
			);
			return $created && $context->onSite() && get_post_meta( $id, self::BACKUP, true ) === $backup;
		}
		$created = $context->option(
			self::AREAS,
			static function () use ( $backup ) {
				return add_option( self::AREAS, $backup, '', false );
			}
		);
		return $created && $context->onSite() && get_option( self::AREAS ) === $backup;
	}

	private static function forget( int $id, array $backup, EditContext $context ): bool {
		if ( ! $context->onSite() ) {
			return false;
		}
		if ( $id ) {
			return $context->metadata(
				static function () use ( $id, $backup ) {
					return delete_post_meta( $id, self::BACKUP, wp_slash( $backup ) );
				}
			);
		}
		return $context->option(
			self::AREAS,
			static function () use ( $backup ) {
				return get_option( self::AREAS ) === $backup && delete_option( self::AREAS );
			}
		);
	}

	/**
	 * Save filters from either plugin would immediately recreate a portable copy.
	 * Change only the exact value read, with byte equality on both MySQL and SQLite.
	 */
	private static function replace( int $id, $current, $next, EditContext $context ): bool {
		global $wpdb;
		if ( $id ) {
			$context->revision( $id );
		}
		if ( ! $context->current() || ! current_user_can( 'manage_options' ) ||
			! ( $id ? current_user_can( 'edit_post', $id ) : current_user_can( 'edit_theme_options' ) ) || ! $context->current() ) {
			return false;
		}
		if ( $id ) {
			$written = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->posts} SET post_content = %s WHERE ID = %d AND HEX(post_content) = HEX(%s)",
					$next,
					$id,
					$current
				)
			);
			clean_post_cache( $id );
			if ( $written === 1 && $context->current() ) {
				$context->revision( $id );
			}
		} else {
			$written = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'widget_block' AND HEX(option_value) = HEX(%s)",
					maybe_serialize( $next ),
					maybe_serialize( $current )
				)
			);
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'widget_block', 'options' );
			if ( $written === 1 ) {
				do_action( 'update_option_widget_block', $current, $next, 'widget_block' );
				if ( $context->current() ) {
					do_action( 'updated_option', 'widget_block', $current, $next );
				}
			}
		}
		return $written === 1;
	}

	public static function apply( int $id, bool $restore, string $token ) {
		$context = new EditContext();
		$plan    = self::plan( $id, $restore );
		if ( ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( ! hash_equals( $plan['token'], $token ) ) {
			return new \WP_Error( 'so_downgrade_stale', __( 'This document changed. Review it again.', 'siteorigin-panels' ) );
		}
		if ( ! $plan['count'] ) {
			return 0;
		}
		if ( ! $restore && ! self::reserve( $id, $plan['backup'], $context ) ) {
			return new \WP_Error( 'so_downgrade_copy', __( 'The original could not be backed up. No block was changed.', 'siteorigin-panels' ) );
		}
		if ( ! $context->current() || ! self::replace( $id, $plan['current'], $plan['next'], $context ) ) {
			if ( ! $restore ) {
				self::forget( $id, $plan['backup'], $context );
			}
			return new \WP_Error( 'so_downgrade_write', __( 'The database rejected the change or another writer saved first. Review the latest content.', 'siteorigin-panels' ) );
		}
		if ( $restore && ! self::forget( $id, $plan['backup'], $context ) ) {
			return new \WP_Error( 'so_downgrade_cleanup', __( 'The original was restored but the downgrade snapshot could not be removed.', 'siteorigin-panels' ) );
		}
		// A post-commit hook cannot move a completed change to another blog.
		if ( $context->current() ) {
			try {
				do_action( 'siteorigin_panels_rollback_applied', $id, $restore, $plan['count'] );
			} finally {
				$context->onSite();
			}
		}
		return $plan['count'];
	}
}
