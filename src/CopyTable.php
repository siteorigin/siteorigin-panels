<?php
namespace SiteOrigin\Panels;

/** Read-only report. The conversion screen separately checks and confirms writes. */
final class CopyTable {
	public static function link( int $after = 0 ): string {
		return add_query_arg(
			array(
				'page'      => Tools::SLUG,
				'so_copies' => 1,
				'after'     => $after ?: false,
			),
			admin_url( 'tools.php' )
		);
	}

	public static function show( int $after ) {
		$batch = CopyReview::batch( $after );
		if ( is_wp_error( $batch ) ) {
			echo '<p class="notice notice-error inline">', esc_html( $batch->get_error_message() ), '</p>';
			return;
		}
		echo '<h2>', esc_html__( 'Saved copies', 'siteorigin-panels' ), '</h2><p>',
			esc_html__( 'When Page Builder is off, visitors may see only the HTML saved in each page. This check reads editable posts on this site without changing them. Test a copy of the site with the plugins off before relying on the result.', 'siteorigin-panels' ), '</p>';
		echo '<p>', esc_html__( 'For a single layout, use Review page and choose Refresh the portable copy to try a draft first. Check mixed pages in the block editor. Forms, live queries and visibility rules need special attention.', 'siteorigin-panels' ), '</p>';
		if ( ! siteorigin_panels_setting( 'copy-content' ) ) {
			echo '<p class="notice notice-warning inline">', esc_html__( 'Automatic copying is off for classic layouts. Check the Page Builder settings before refreshing a copy.', 'siteorigin-panels' ), '</p>';
		}
		if ( $batch['items'] ) {
			self::table( $batch['items'] );
		} else {
			echo '<p>', esc_html__( 'No editable Page Builder layouts in this batch.', 'siteorigin-panels' ), '</p>';
		}
		echo '<p>';
		if ( $after ) {
			echo '<a class="button" href="', esc_url( self::link() ), '">', esc_html__( 'Start again', 'siteorigin-panels' ), '</a> ';
		}
		if ( $batch['next_after'] ) {
			echo '<a class="button" href="', esc_url( self::link( $batch['next_after'] ) ), '">', esc_html__( 'Check next batch', 'siteorigin-panels' ), '</a>';
		} else {
			echo esc_html__( 'End of the post list.', 'siteorigin-panels' );
		}
		echo '</p>';
	}

	private static function table( array $items ) {
		$labels   = array(
			'builder'   => __( 'Classic Page Builder', 'siteorigin-panels' ),
			'block'     => __( 'SiteOrigin Layout block', 'siteorigin-panels' ),
			'mixed'     => __( 'Mixed block page', 'siteorigin-panels' ),
			'secondary' => __( 'Older Page Builder layout', 'siteorigin-panels' ),
		);
		$messages = array(
			'invalid'     => __( 'Review the layout data before making changes.', 'siteorigin-panels' ),
			'missing'     => __( 'A layout has no readable HTML.', 'siteorigin-panels' ),
			'other'       => __( 'Compare the existing content before replacing it.', 'siteorigin-panels' ),
			'conditional' => __( 'Check visibility rules. An empty or partial copy can be intentional.', 'siteorigin-panels' ),
			'present'     => __( 'Saved HTML found. Check the result on a test site.', 'siteorigin-panels' ),
			'empty'       => __( 'No widgets in the layout.', 'siteorigin-panels' ),
			'archived'    => __( 'WordPress content is active. Keep the older layout for recovery.', 'siteorigin-panels' ),
		);
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Page or post', 'siteorigin-panels' ), __( 'Source', 'siteorigin-panels' ), __( 'Saved copy', 'siteorigin-panels' ), __( 'Actions', 'siteorigin-panels' ) ) as $title ) {
			echo '<th scope="col">', esc_html( $title ), '</th>';
		}
		echo '</tr></thead><tbody>';
		$types = Settings::single()->types();
		foreach ( $items as $item ) {
			$id   = $item['id'];
			$edit = get_edit_post_link( $id, 'raw' );
			echo '<tr><th scope="row">#', (int) $id, ' ', esc_html( get_post_field( 'post_title', $id, 'raw' ) ), '</th><td>',
				esc_html( $labels[ $item['source'] ] ), '</td><td>', esc_html( $messages[ $item['status'] ] );
			if ( $item['conditional'] && $item['status'] !== 'conditional' ) {
				echo ' ', esc_html( $messages['conditional'] );
			}
			echo '</td><td>';
			if ( in_array( $item['type'], $types, true ) && $item['source'] !== 'mixed' ) {
				echo '<a href="', esc_url( Tools::link( $id ) ), '">', esc_html__( 'Review page', 'siteorigin-panels' ), '</a> ';
			}
			if ( $edit ) {
				echo '<a href="', esc_url( $edit ), '">', esc_html__( 'Open editor', 'siteorigin-panels' ), '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
