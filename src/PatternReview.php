<?php
namespace SiteOrigin\Panels;

/** Keep a local checklist for the WordPress importer screen, including matched targets. */
final class PatternReview {
	private $owned   = array();
	private $moved   = array();
	private $parents = array();
	private $changed = array();

	public static function screen(): bool {
		return is_admin() && did_action( 'load-importer-wordpress' ) && ! wp_doing_ajax() && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	public function pattern( int $source, int $id, string $body ) {
		$refs = PatternReferences::scan( $body, $owned );
		if ( $owned ) {
			$this->owned[ $source ] = true;
		}
		if ( $source !== $id ) {
			$this->moved[ $source ] = true;
		}
		foreach ( $refs as $child ) {
			$this->parents[ $child ][ $source ] = true;
		}
	}

	public function applied( int $id, array $mapped ) {
		$this->changed[ $id ] = $mapped;
	}

	/** Identify unresolved uses by source number. Two source numbers may overlap the new ones. */
	public function pending( array $records ): array {
		$found = $this->owned;
		$queue = array_keys( $found );
		while ( $queue ) {
			$child = array_pop( $queue );
			foreach ( $this->parents[ $child ] ?? array() as $parent => $unused ) {
				if ( ! isset( $found[ $parent ] ) ) {
					$found[ $parent ] = true;
					$queue[]          = $parent;
				}
			}
		}
		$pending = array();
		foreach ( $records as $id => $record ) {
			foreach ( $record['refs'] as $source ) {
				if ( isset( $found[ $source ], $this->moved[ $source ] ) && ! isset( $this->changed[ $id ][ $source ] ) ) {
					$pending[] = $id;
					break;
				}
			}
		}
		return $pending;
	}

	/** Render inside the importer's results, without persisting an extra option or notice. */
	public function display( array $records, EditContext $context ) {
		$pending = $this->pending( $records );
		if ( ! $pending || ! self::screen() || ! $context->current() || ! current_user_can( 'import' ) ) {
			return;
		}
		$links = array();
		foreach ( array_slice( $pending, 0, 10 ) as $id ) {
			if ( ! $context->current() || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$url = get_edit_post_link( $id, 'raw' );
			if ( $url ) {
				$links[ $id ] = array( $url, get_post_field( 'post_title', $id, 'raw' ) );
			}
		}
		if ( ! $context->current() || ! current_user_can( 'import' ) ) {
			return;
		}
		echo '<div class="notice notice-warning inline siteorigin-pattern-review" role="alert"><p>';
		esc_html_e( 'Check synced patterns before publishing. Some imported references still use the original site’s numbers and may show a different design here.', 'siteorigin-panels' );
		echo '</p>';
		if ( $links ) {
			echo '<ul>';
			foreach ( $links as $id => $link ) {
				echo '<li><a href="', esc_url( $link[0] ), '">', esc_html( '#' . $id . ' ' . $link[1] ), '</a></li>';
			}
			echo '</ul>';
		}
		if ( count( $pending ) > count( $links ) ) {
			echo '<p>', esc_html__( 'More items need review. Check the other imported pages and patterns too.', 'siteorigin-panels' ), '</p>';
		}
		echo '</div>';
	}
}
