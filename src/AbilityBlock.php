<?php
namespace SiteOrigin\Panels;

/** Work out what WordPress would save before an add-on reviews the block. */
final class AbilityBlock {
	public static function validate( array $document, array $old ): array {
		$valid = Layout::forWrite( $document, $old );
		if ( ! $valid ) {
			throw new WriteAborted(
				new \WP_Error(
					'siteorigin_panels_layout_update_unresolved_reference',
					__( 'Check that the layout includes rows and cells and that each widget points to an existing cell.', 'siteorigin-panels' )
				)
			);
		}
		return $valid;
	}

	private static function unstable() {
		throw new WriteAborted(
			new \WP_Error(
				'siteorigin_panels_layout_update_unstable',
				__( 'WordPress save filters changed the layout repeatedly or removed the block. The post was left unchanged.', 'siteorigin-panels' )
			)
		);
	}

	private static function read( $markup, array $input, bool $limited ): array {
		$parsed = is_string( $markup ) && $markup !== '' ? parse_blocks( $markup ) : array();
		$layout = null;
		foreach ( $parsed as $block ) {
			if ( ( $block['blockName'] ?? null ) !== Editor::BLOCK ) {
				continue;
			}
			// Do not guess which copy an extension wanted us to review.
			if ( $layout !== null || ! is_array( $block['attrs']['panelsData'] ?? null ) ) {
				self::unstable();
			}
			$layout = $block['attrs']['panelsData'];
		}
		if ( $layout === null ) {
			self::unstable();
		}
		return $limited ? BlockInputs::repair( $layout, $input ) : $layout;
	}

	private static function verifyKept( array $projection, array $kept ) {
		foreach ( $kept as $key => $original ) {
			if ( ( $projection['widgets'][ $key ] ?? null ) !== $original ) {
				throw new WriteAborted(
					new \WP_Error(
						'siteorigin_panels_layout_update_needs_unfiltered_html',
						__( 'This update would alter existing markup. Ask an administrator to save the layout.', 'siteorigin-panels' ),
						array( 'status' => 403 )
					)
				);
			}
		}
	}

	public static function stored( array $document, array $old, int $id, array $kept ): array {
		$limited = ! current_user_can( 'unfiltered_html' );
		// The public contract permits seven changes and an eighth pass to
		// confirm the result. Never render, save, or run widget updates here.
		for ( $pass = 0; $pass < 8; ++$pass ) {
			$proposed = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $document ), '' );
			$filtered = sanitize_post_field( 'post_content', wp_slash( $proposed ), $id, 'db' );
			$next     = self::read( wp_unslash( $filtered ), $document, $limited );
			if ( $limited && $kept ) {
				self::verifyKept( $next, $kept );
				// A direct caller can have changed roles after core installed
				// the request's filters. Preserve the same KSES check there.
				self::verifyKept( self::read( wp_kses_post( $proposed ), $document, true ), $kept );
			}
			if ( $next === $document ) {
				return $document;
			}
			$next = self::validate( $next, $old );
			// Save filters can supply new markup. Restrict new values without
			// running a third-party widget's update callback a second time.
			$next['widgets'] = WidgetSnapshots::floor( $next['widgets'], $kept );
			$document        = StyleFields::cleanChanges( $document, $next );
		}
		self::unstable();
	}
}
