<?php
namespace SiteOrigin\Panels;

/** Dry runs by default. Work only on the current site and never publish a draft. */
final class Commands {
	/**
	 * Check saved HTML on the current site. No page changes or widget rendering.
	 *
	 * ## OPTIONS
	 *
	 * [--after=<id>]
	 * : Start after this post ID. Use the next_after cursor to continue.
	 *
	 * [--limit=<number>]
	 * : Review 1 to 100 candidates. Defaults to 20.
	 *
	 * [--format=<format>]
	 * : Show a table or a JSON object with items and next_after.
	 * ---
	 * options:
	 *   - table
	 *   - json
	 * ---
	 */
	public function copies( $args, $flags ) {
		$after  = (string) ( $flags['after'] ?? '0' );
		$limit  = $flags['limit'] ?? CopyReview::BATCH;
		$result = CopyReview::batch( $after === '0' ? 0 : self::id( $after ), self::id( $limit ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( ( $flags['format'] ?? 'table' ) === 'json' ) {
			\WP_CLI::line( wp_json_encode( $result ) );
			return;
		}
		if ( $result['items'] ) {
			\WP_CLI\Utils\format_items( 'table', $result['items'], array_keys( $result['items'][0] ) );
		} else {
			\WP_CLI::line( 'No editable Page Builder layouts in this batch.' );
		}
		if ( $result['next_after'] ) {
			\WP_CLI::line( 'Continue with --after=' . $result['next_after'] );
		}
	}

	/**
	 * Report the source, available targets and fallback warnings for posts.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Page or post IDs.
	 *
	 * [--format=<format>]
	 * : Output format, such as table or json.
	 */
	public function inspect( $args, $flags ) {
		$rows = array();
		foreach ( $args as $raw ) {
			$id   = self::id( $raw );
			$plan = Conversion::describe( $id );
			if ( is_wp_error( $plan ) ) {
				\WP_CLI::error( $plan->get_error_message() );
			}
			$rows[] = array(
				'id'       => $id,
				'source'   => $plan['source'],
				'rows'     => $plan['rows'],
				'widgets'  => $plan['widgets'],
				'targets'  => implode( ',', array_keys( $plan['choices'] ) ),
				'warnings' => implode( ' ', $plan['warnings'] ),
			);
		}
		\WP_CLI\Utils\format_items( $flags['format'] ?? 'table', $rows, array_keys( $rows[0] ) );
	}

	private static function id( $raw ): int {
		if ( ! preg_match( '/^[1-9][0-9]*\z/', (string) $raw ) ) {
			\WP_CLI::error( 'Use a positive post ID.' );
		}
		return (int) $raw;
	}

	/**
	 * Review a proposed conversion or save a draft. Requires a user who can edit the post.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Page or post IDs.
	 *
	 * --to=<target>
	 * : Choose block, builder, refresh, portable, restore, recover, reconstruct, nested, unplaced, references or media.
	 *   Use nested to restore previously hidden Layout Builder widgets in a draft.
	 *   Use references to reconnect columns when the row sizes and column indexes agree.
	 *   Use unplaced to collect widgets with missing positions for review in a draft.
	 *   Use media to review an updated copy after an attachment became restricted.
	 *
	 * [--write]
	 * : Save the result as a new draft unless --in-place is present.
	 *
	 * [--in-place]
	 * : Update the original and retain a reversible snapshot. Required to restore.
	 */
	public function convert( $args, $flags ) {
		$to        = $flags['to'];
		$overwrite = isset( $flags['in-place'] );
		if ( $to === 'restore' && ! $overwrite ) {
			\WP_CLI::error( 'Use --in-place to restore a saved conversion.' );
		}
		if ( Conversion::draftOnly( $to ) && $overwrite ) {
			\WP_CLI::error( 'Recovery always creates a new draft. Omit --in-place.' );
		}
		$tokens = array();
		foreach ( array_unique( $args ) as $raw ) {
			$id   = self::id( $raw );
			$plan = Conversion::describe( $id );
			if ( is_wp_error( $plan ) ) {
				\WP_CLI::error( $plan->get_error_message() );
			}
			if ( ! isset( $plan['choices'][ $to ] ) ) {
				\WP_CLI::error( "Cannot convert post $id to $to. Run siteorigin-panels inspect first." );
			}
			foreach ( $plan['warnings'] as $message ) {
				\WP_CLI::warning( $message );
			}
			$tokens[ $id ] = $plan['token'];
			\WP_CLI::log( sprintf( '#%d %s → %s (%s)', $id, $plan['source'], $to, $overwrite ? 'original' : 'draft copy' ) );
		}
		if ( empty( $flags['write'] ) ) {
			\WP_CLI::success( 'Dry run. No pages changed.' );
			return;
		}
		foreach ( $tokens as $id => $token ) {
			$result = Conversion::run( $id, $to, $overwrite, $token );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( "#$id " . $result->get_error_message() );
			}
			\WP_CLI::success( "Saved post $result." );
		}
	}

	/** Page by primary key. The post body is fetched only for the current review. */
	private static function candidates( bool $restore ): \Generator {
		global $wpdb;
		$after  = 0;
		$needle = '%' . $wpdb->esc_like( 'wp:' . Editor::BLOCK ) . '%';
		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					WHERE p.ID > %d AND p.post_type NOT IN ('revision','attachment','customize_changeset','oembed_cache')
					AND p.post_status NOT IN ('auto-draft','trash')
					AND ((%d = 0 AND p.post_content LIKE %s) OR (%d = 1 AND EXISTS
					(SELECT 1 FROM {$wpdb->postmeta} r WHERE r.post_id = p.ID AND r.meta_key = %s)))
					ORDER BY p.ID LIMIT 100",
					$after,
					(int) $restore,
					$needle,
					(int) $restore,
					Rollback::BACKUP
				)
			);
			if ( $wpdb->last_error ) {
				\WP_CLI::error( 'The site inventory could not be read.' );
			}
			foreach ( $ids as $id ) {
				$after = (int) $id;
				yield $after;
			}
		} while ( count( $ids ) === 100 );
	}

	/**
	 * Prepare Layout blocks for the Page Builder 2 editor or restore the portable copies.
	 *
	 * ## OPTIONS
	 *
	 * [<post-id>...]
	 * : Explicit post, page, pattern or template IDs.
	 *
	 * [--all]
	 * : Scan all candidate posts on the current site.
	 *
	 * [--widgets]
	 * : Include block widgets in registered and inactive widget areas.
	 *
	 * [--restore]
	 * : Restore the exact copies saved during preparation.
	 *
	 * [--apply]
	 * : Save changes after checking every candidate. Without this, only review.
	 */
	public function rollback( $args, $flags ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'Select a site administrator with --user.' );
		}
		$all     = isset( $flags['all'] );
		$widgets = isset( $flags['widgets'] );
		$restore = isset( $flags['restore'] );
		if ( ( ! $args && ! $widgets && ! $all ) || ( $args && $all ) ) {
			\WP_CLI::error( 'Select post IDs or --all, or use --widgets for widget areas.' );
		}
		$ids    = $all ? self::candidates( $restore ) : array_map( array( self::class, 'id' ), array_unique( $args ) );
		$tokens = array();
		$total  = 0;
		$errors = 0;
		$review = static function ( $id ) use ( &$tokens, &$errors, &$total, $restore ) {
			$label = $id ? "#$id" : 'Widget areas';
			$plan  = Rollback::inspect( $id, $restore );
			if ( is_wp_error( $plan ) ) {
				++$errors;
				\WP_CLI::warning( $label . ' ' . $plan->get_error_message() );
			} elseif ( $plan['count'] ) {
				$tokens[ $id ] = $plan['token'];
				$total        += $plan['count'];
				\WP_CLI::log( sprintf( '%s %s %d Layout block(s)', $label, $restore ? 'restore' : 'prepare', $plan['count'] ) );
			}
		};
		foreach ( $ids as $id ) {
			$review( $id );
		}
		if ( $widgets ) {
			$review( 0 );
		}
		if ( $errors ) {
			\WP_CLI::error( "$errors item(s) require review. No changes saved." );
		}
		if ( empty( $flags['apply'] ) ) {
			\WP_CLI::success( "Dry run. $total Layout block(s). No changes saved." );
			return;
		}
		$done = 0;
		foreach ( $tokens as $id => $token ) {
			$label  = $id ? "#$id" : 'Widget areas';
			$result = Rollback::apply( $id, $restore, $token );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( "$done block(s) saved before stopping at $label. " . $result->get_error_message() );
			}
			$done += $result;
			\WP_CLI::log( "$label saved." );
		}
		\WP_CLI::success( "$done Layout block(s) updated." );
	}
}
