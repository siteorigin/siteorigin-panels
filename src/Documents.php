<?php
namespace SiteOrigin\Panels;

/**
 * One write boundary for prepared Page Builder documents. Maintain the public
 * WordPress revision and the single pre-conversion snapshot independently.
 */
final class Documents {
	const BACKUP = '_so_before_conversion';

	public static function read( int $id ): array {
		$state = array(
			'content' => (string) get_post_field( 'post_content', $id, 'raw' ),
			'layout'  => get_post_meta( $id, 'panels_data', true ),
		);
		$maps  = ClassicMaps::read( $id, $state['layout'] );
		if ( $maps ) {
			$state['maps'] = $maps;
		}
		return $state;
	}

	/** Changing either editor's content or the page's audience invalidates an undo. */
	private static function fingerprint( int $id, array $state ): string {
		$post  = get_post( $id );
		$meta  = get_post_meta( $id, 'siteorigin_premium_meta', true );
		$parts = array( get_current_blog_id(), $id, $state['content'], $state['layout'], $post->post_password ?? '', $meta['toggle_visibility'] ?? null );
		// Keep outstanding undo tokens valid for documents without JSON type hints.
		if ( ! empty( $state['maps'] ) ) {
			$parts[] = $state['maps'];
		}
		return hash( 'sha256', serialize( $parts ) );
	}

	public static function matches( int $id, array $backup, array $current ): bool {
		return ( $backup['after'] ?? null ) === self::fingerprint( $id, $current );
	}

	/** A format or template switch can change the next copy without changing
	 * the post's modification time. Existing undo records retain their scope. */
	public static function reviewVersion( int $id, $state = null ): string {
		$version = self::fingerprint( $id, $state ?? self::read( $id ) );
		$format  = Unwind::copyFormat( $id );
		return $format ? hash( 'sha256', $version . ':' . $format ) : $version;
	}

	private static function meta( int $id, $value ): bool {
		if ( $value === '' || $value === null ) {
			delete_post_meta( $id, 'panels_data' );
			return ! metadata_exists( 'post', $id, 'panels_data' );
		}
		return self::store( $id, 'panels_data', $value );
	}

	/** @internal A revision's metadata belongs to the revision itself. */
	public static function snapshot( int $revision, $data ): bool {
		return wp_is_post_revision( $revision ) && self::store( $revision, 'panels_data', $data );
	}

	private static function store( int $id, string $key, $value ): bool {
		$prepared = LayoutValues::forMetadata( $value, $objects );
		if ( $prepared === null ) {
			return false;
		}
		if ( $objects && ! metadata_exists( 'post', $id, $key ) ) {
			// update_metadata() delegates a missing key to add_metadata()
			// after unslashing each shared object. Add once to avoid a
			// second unslash on those properties.
			add_metadata( 'post', $id, $key, $prepared, true );
		} else {
			update_metadata( 'post', $id, $key, $prepared );
		}
		return LayoutValues::sameStored( get_post_meta( $id, $key, true ), $value );
	}

	private static function archive( int $id, bool $archived ): bool {
		if ( $archived ) {
			update_post_meta( $id, Sources::ARCHIVED, 1 );
		} else {
			delete_post_meta( $id, Sources::ARCHIVED );
		}
		return (bool) get_post_meta( $id, Sources::ARCHIVED, true ) === $archived;
	}

	/** Core already restored the post fields. Never create another revision in this hook. */
	public static function restoreRevision( int $id, int $revision ) {
		$context = new EditContext();
		$result  = $context->metadata(
			static function () use ( $context, $id, $revision ) {
				return self::applyRevision( $context, $id, $revision );
			}
		);
		return $context->current() ? $result : self::revisionError();
	}

	private static function revisionError() {
		return new \WP_Error( 'so_restore_failed', __( 'WordPress could not restore the Page Builder layout.', 'siteorigin-panels' ) );
	}

	private static function applyRevision( EditContext $context, int $id, int $revision ) {
		if ( ! $id || ! current_user_can( 'edit_post', $id ) || (int) wp_is_post_revision( $revision ) !== $id ) {
			return;
		}
		$marker  = (int) get_post_meta( $revision, '_so_layout_revision', true );
		$present = metadata_exists( 'post', $revision, 'panels_data' );
		if ( ! $present && ! $marker ) {
			return;
		}
		$value = $present ? get_post_meta( $revision, 'panels_data', true ) : null;
		$maps  = $present ? ClassicMaps::read( $revision, $value ) : array();
		if ( ( ! $present && $marker !== 1 ) || ( $marker === 3 && ! $maps ) ||
			( $present && ! Layout::validate( Layout::decode( $value ), true ) ) ) {
			return new \WP_Error( 'so_incomplete_revision', __( 'The revision has an incomplete Page Builder layout. WordPress restored the post fields and kept the current layout.', 'siteorigin-panels' ) );
		}
		$before             = self::read( $id );
		$before['archived'] = (bool) get_post_meta( $id, Sources::ARCHIVED, true );
		$target             = array(
			'layout'   => $value ?? '',
			'maps'     => $maps,
			'archived' => $present && get_post_meta( $revision, Sources::ARCHIVED, true ),
		);
		if ( ! $context->current() ) {
			return self::revisionError();
		}
		$ok        = false;
		$attempted = array();
		try {
			if ( ! self::meta( $id, $value ) || ! $context->current() ) {
				return self::revisionError();
			}
			$attempted['maps'] = true;
			if ( ! ClassicMaps::store( $id, $value, $maps ) || ! $context->current() ) {
				return self::revisionError();
			}
			$attempted['archived'] = true;
			$ok                    = self::archive( $id, $target['archived'] ) && $context->current() &&
				LayoutValues::sameStored( get_post_meta( $id, 'panels_data', true ), $target['layout'] ) &&
				ClassicMaps::read( $id, $value ) === $maps && $context->current();
			if ( ! $ok ) {
				return self::revisionError();
			}
		} finally {
			if ( ! $ok && $context->onSite() ) {
				self::undoRevision( $context, $id, $before, $target, $attempted );
			}
		}
	}

	/** Each field may have been replaced by another edit in a save listener. */
	private static function undoRevision( EditContext $context, int $id, array $before, array $target, array $attempted ) {
		wp_cache_delete( $id, 'post_meta' );
		$layout = get_post_meta( $id, 'panels_data', true );
		if ( ! LayoutValues::sameStored( $layout, $target['layout'] ) || ! $context->onSite() ||
			! self::meta( $id, $before['layout'] ) || ! $context->onSite() ) {
			return;
		}
		if ( isset( $attempted['maps'] ) && get_post_meta( $id, ClassicMaps::KEY, true ) === ( $target['maps'] ?: '' ) &&
			$context->onSite() ) {
			ClassicMaps::store( $id, $before['layout'], $before['maps'] ?? array() );
		}
		if ( isset( $attempted['archived'] ) && $target['archived'] !== $before['archived'] && $context->onSite() &&
			LayoutValues::sameStored( get_post_meta( $id, 'panels_data', true ), $before['layout'] ) &&
			(bool) get_post_meta( $id, Sources::ARCHIVED, true ) === $target['archived'] && $context->onSite() ) {
			self::archive( $id, $before['archived'] );
		}
	}

	/** $body === null leaves post_content alone. $layout === null removes classic metadata. */
	public static function write( int $id, $layout, $body, bool $snapshot = false, bool $prepared = false, bool $restoring = false, $maps = null, $draft = null ) {
		$context = new EditContext();
		if ( ! $id || ! current_user_can( 'edit_post', $id ) || wp_is_post_revision( $id ) ) {
			return new \WP_Error( 'so_write_denied', __( 'You cannot change this document.', 'siteorigin-panels' ) );
		}
		if ( $layout !== null && ! Layout::validate( Layout::decode( $layout ), true ) ) {
			return new \WP_Error( 'so_write_invalid', __( 'Check the layout before saving.', 'siteorigin-panels' ) );
		}
		$import = $body instanceof ImportUpdate ? $body : null;
		$source = $import ?? $draft;
		if ( $import ) {
			$body = $import->content();
		}
		if ( ! $context->current() || ( $source && ! $source->matches( $id ) ) ) {
			return ReviewedContent::conflict();
		}
		$before  = self::read( $id );
		$mirror  = $body instanceof Mirror ? $body : null;
		$copies  = $body instanceof BlockCopies ? $body : null;
		$version = $mirror || $copies ? self::reviewVersion( $id, $before ) : null;
		if ( $mirror ) {
			$body = $mirror->html( $id );
		} elseif ( $copies ) {
			$body = $copies->html();
		}
		if ( ! $context->current() || ( $version && $version !== self::reviewVersion( $id ) ) ) {
			return ReviewedContent::conflict();
		}
		// Rendering a saved copy can run arbitrary widget filters while a second
		// editor takes ownership. Refresh this post's cached metadata before writing.
		wp_cache_delete( $id, 'post_meta' );
		$lock = EditContext::lockError( $id );
		if ( $lock ) {
			return $lock;
		}
		if ( ! $context->current() || ! LayoutValues::sameStored( self::read( $id ), $before ) ) {
			return ReviewedContent::conflict();
		}
		$prior       = $before['maps'] ?? array();
		$metaChanged = ! LayoutValues::sameStored( $before['layout'], $layout ?? '' );
		if ( $layout === null ) {
			$maps = array();
		} elseif ( $maps === null ) {
			$maps = ! $metaChanged ? $prior :
				ClassicMaps::capture( $layout, ClassicMaps::source( $before['layout'], $prior ) );
		}
		// A newly available attachment can change a widget copy without changing its settings.
		$bodyChanged = $body !== null && ( $import || $body !== $before['content'] );
		if ( ! $metaChanged && ! $bodyChanged && $prior === $maps ) {
			return $id;
		}
		$oldBackup = null;
		if ( $snapshot ) {
			$oldBackup = get_post_meta( $id, self::BACKUP, true );
			$target    = array(
				'content' => $body ?? $before['content'],
				'layout'  => $layout ?? '',
			);
			if ( $maps ) {
				$target['maps'] = $maps;
			}
			$backup = $before + array(
				'time'  => time(),
				'after' => self::fingerprint( $id, $target ),
			);
		}
		// Direct updates, old installations and the classic editor do not always
		// have a current revision. Preserve it before changing the metadata.
		$ok          = false;
		$metaWritten = false;
		$staged      = false;
		$undo        = static function () use ( $id, $context, $before, $prior, $layout, $maps, $metaChanged, &$staged, &$metaWritten ) {
			if ( ! $metaWritten || ! $context->onSite() ) {
				return;
			}
			if ( $staged && ( ! LayoutValues::sameStored( get_post_meta( $id, 'panels_data', true ), $layout ?? '' ) || ClassicMaps::read( $id, $layout ) !== $maps ) ) {
				// A second edit now owns the metadata.
				return;
			}
			$metaWritten = false;
			if ( $metaChanged ) {
				self::meta( $id, $before['layout'] );
			}
			if ( $context->onSite() ) {
				ClassicMaps::store( $id, $before['layout'], $prior );
			}
		};
		try {
			if ( ! $context->current() ) {
				return ReviewedContent::conflict();
			}
			if ( $snapshot ) {
				$stored = $context->metadata(
					static function () use ( $id, $backup ) {
						return self::store( $id, self::BACKUP, $backup );
					}
				);
				if ( ! $context->current() ) {
					return ReviewedContent::conflict();
				}
				if ( ! $stored ) {
					return new \WP_Error( 'so_backup_failed', __( 'Could not store the previous document. Conversion stopped.', 'siteorigin-panels' ) );
				}
			}
			$context->revision( $id );
			if ( $context->current() ) {
				$lock = EditContext::lockError( $id );
				if ( $lock ) {
					return $lock;
				}
			}
			if ( ! $context->current() || ( $source && ! $source->matches( $id ) ) ||
				( $snapshot && ( ! LayoutValues::sameStored( self::read( $id ), $before ) || ! self::matches( $id, $backup, $target ) || ! LayoutValues::sameStored( get_post_meta( $id, self::BACKUP, true ), $backup ) ) ) ) {
				return ReviewedContent::conflict();
			}
			$metaWritten = $metaChanged || $maps !== $prior;
			$stored      = ! $metaChanged || $context->metadata(
				static function () use ( $id, $layout ) {
					return self::meta( $id, $layout );
				}
			);
			if ( ! $context->current() ) {
				// A metadata listener may have left a different site's cache active.
				$metaWritten = $context->onSite() && LayoutValues::sameStored( get_post_meta( $id, 'panels_data', true ), $layout ?? '' );
				return ReviewedContent::conflict();
			}
			if ( ! $stored ) {
				// An add or update listener can already have completed a new save.
				$current = get_post_meta( $id, 'panels_data', true );
				if ( ! LayoutValues::sameStored( $current, $before['layout'] ) && ( $current === '' || Layout::validate( Layout::decode( $current ), true ) ) ) {
					$metaWritten = false;
					return ReviewedContent::conflict();
				}
				return new \WP_Error( 'so_write_failed', __( 'WordPress could not save the layout.', 'siteorigin-panels' ) );
			}
			if ( $metaWritten && ! $context->metadata(
				static function () use ( $id, $layout, $maps ) {
					return ClassicMaps::store( $id, $layout, $maps );
				}
			) ) {
				return new \WP_Error( 'so_write_failed', __( 'WordPress could not save the layout.', 'siteorigin-panels' ) );
			}
			$staged = true;
			if ( ! $context->current() || ( $source && ! $source->matches( $id ) ) || ( $import && ! $bodyChanged && ! $import->readable() ) ||
				( $snapshot && ( ! self::matches( $id, $backup, $target ) || get_post_field( 'post_content', $id, 'raw' ) !== $before['content'] ) ) ) {
				return ReviewedContent::conflict();
			}
			if ( $bodyChanged ) {
				$review = $snapshot || $copies || $prepared || $source ? new ReviewedContent( $id, $before['content'], $body, $undo, $import ) : null;
				$result = Admin::single()->with_save_guard(
					static function () use ( $id, $body, $prepared, $mirror, $copies, $restoring, $review ) {
						if ( $restoring && $prepared ) {
							return BlockCopies::storeExact( $id, $body, $review );
						}
						if ( $mirror ) {
							return $mirror->store( $id, $review );
						}
						if ( $copies ) {
							return $copies->store( $id, $review );
						}
						return $prepared ? Blocks::storePrepared( $id, $body, $review ) : ReviewedContent::update( $id, $body, $review );
					}
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( ! $result ) {
					return new \WP_Error( 'so_write_failed', __( 'WordPress could not update the post.', 'siteorigin-panels' ) );
				}
			} else {
				$context->revision( $id );
			}
			$ok = true;
			// A save_post listener may have completed an independent edit after
			// the write. Do not report success or undo that newer document.
			if ( ! $context->current() || ( $snapshot && ! self::matches( $id, $backup, self::read( $id ) ) ) ) {
				return ReviewedContent::conflict();
			}
			return $id;
		} finally {
			if ( ! $ok && $context->onSite() ) {
				$undo();
				if ( $snapshot && $context->onSite() && LayoutValues::sameStored( get_post_meta( $id, self::BACKUP, true ), $backup ) ) {
					if ( $oldBackup === '' ) {
						delete_post_meta( $id, self::BACKUP );
					} else {
						self::store( $id, self::BACKUP, $oldBackup );
					}
				}
			}
		}
	}

	/** A restore is itself reversible. Only the protected snapshot is accepted. */
	public static function restore( int $id ) {
		$context = new EditContext();
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'so_restore_denied', __( 'You cannot restore this page.', 'siteorigin-panels' ) );
		}
		$before = get_post_meta( $id, self::BACKUP, true );
		if ( ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		if ( ! is_array( $before ) || ! is_string( $before['content'] ?? null ) || ! array_key_exists( 'layout', $before ) ) {
			return new \WP_Error( 'so_restore_missing', __( 'This page has no saved conversion to restore.', 'siteorigin-panels' ) );
		}
		if ( ! self::matches( $id, $before, self::read( $id ) ) ) {
			return new \WP_Error( 'so_restore_changed', self::changedMessage() );
		}
		$layout  = $before['layout'];
		$decoded = Layout::decode( $layout );
		if ( $layout !== '' && ! Layout::validate( $decoded, true ) ) {
			return new \WP_Error( 'so_restore_invalid', __( 'The saved layout is incomplete. The current page was left untouched.', 'siteorigin-panels' ) );
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			try {
				$allowed = wp_kses_post( $before['content'] ) === $before['content'] && Widgets::clean( $decoded ) === $decoded;
			} catch ( \InvalidArgumentException $error ) {
				$allowed = false;
			}
			if ( ! $allowed ) {
				return new \WP_Error( 'so_restore_restricted', __( 'An administrator must restore this page to preserve its original markup.', 'siteorigin-panels' ) );
			}
		}
		$trusted = current_user_can( 'unfiltered_html' );
		if ( ! $context->current() || ! self::matches( $id, $before, self::read( $id ) ) ||
			! LayoutValues::sameStored( get_post_meta( $id, self::BACKUP, true ), $before ) || ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		return self::write( $id, $layout === '' ? null : $layout, $before['content'], true, $trusted, true, (array) ( $before['maps'] ?? array() ) );
	}

	public static function changedMessage(): string {
		return __( 'This page has changed since the last conversion. Undo changes from other plugins in reverse order or check WordPress revisions before restoring.', 'siteorigin-panels' );
	}
}
