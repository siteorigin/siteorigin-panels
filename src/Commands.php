<?php
namespace SiteOrigin\Panels;

/** Work on explicit post IDs. No URL discovery, bulk publishing or implicit writes. */
final class Commands {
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
				'rows'     => count( $plan['layout']['grids'] ?? array() ),
				'widgets'  => count( $plan['layout']['widgets'] ?? array() ),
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
	 * : Choose block, builder, refresh, portable, restore, recover or reconstruct.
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
		if ( in_array( $to, array( 'recover', 'reconstruct' ), true ) && $overwrite ) {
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
}
