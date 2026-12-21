<?php
namespace SiteOrigin\Panels;

/** Preserve layout-only changes even when the portable copy has not changed. */
final class Revisions {
	private static $transformed = array();

	/** Only a matching WordPress restore event may replay the exact stored bytes. */
	public static function note( int $id, string $input, string $output ) {
		if ( $id && $input !== $output ) {
			self::$transformed[ get_current_blog_id() ][ $id ] = array( hash( 'sha256', $input ), hash( 'sha256', $output ) );
		}
	}

	public static function single(): self {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_filter( 'wp_save_post_revision_post_has_changed', array( $this, 'changed' ), 20, 3 );
		add_filter( '_wp_post_revision_fields', array( $this, 'revisions_fields' ) );
		add_filter( '_wp_post_revision_field_panels_data_field', array( $this, 'revisions_field' ), 10, 3 );
		add_action( '_wp_put_post_revision', array( Admin::class, 'snapshot' ), 20, 2 );
		add_action( 'wp_restore_post_revision', array( $this, 'revisions_restore' ), 20, 2 );
	}

	public function changed( $changed, $last, $post ) {
		return $changed || get_post_meta( $post->ID, 'panels_data', true ) !== get_post_meta( $last->ID, 'panels_data', true ) ||
			get_post_meta( $post->ID, Sources::ARCHIVED, true ) !== get_post_meta( $last->ID, Sources::ARCHIVED, true );
	}

	public function save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) && ! metadata_exists( 'post', $post_id, 'panels_data' ) ) {
			Admin::snapshot( $post_id, $post );
		}
	}

	public function revisions_restore( $id, $revision ) {
		if ( ! current_user_can( 'edit_post', $id ) || (int) wp_is_post_revision( $revision ) !== (int) $id ) {
			return;
		}
		Admin::restore( $id, $revision );
		$blog = get_current_blog_id();
		if ( isset( self::$transformed[ $blog ][ $id ] ) && current_user_can( 'unfiltered_html' ) ) {
			$pair = self::$transformed[ $blog ][ $id ];
			unset( self::$transformed[ $blog ][ $id ] );
			$original = (string) get_post_field( 'post_content', $revision, 'raw' );
			$stored   = (string) get_post_field( 'post_content', $id, 'raw' );
			if ( $pair === array( hash( 'sha256', $original ), hash( 'sha256', $stored ) ) ) {
				Admin::single()->with_save_guard(
					static function () use ( $id, $original ) {
						return Blocks::storePrepared( $id, $original );
					}
				);
			}
		}
		wp_save_post_revision( $id );
	}

	public function revisions_fields( $fields ) {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && $screen->base === 'revision' && ! doing_action( 'wp_after_insert_post' ) ) {
				$fields['panels_data_field'] = __( 'Page Builder layout', 'siteorigin-panels' );
			}
		}
		return $fields;
	}

	public function revisions_field( $value, $field, $revision ) {
		$parent = wp_is_post_revision( $revision->ID );
		if ( ! $parent || ! current_user_can( 'edit_post', $parent ) ) {
			return $value;
		}
		$data = Layout::validate( get_post_meta( $revision->ID, 'panels_data', true ), true );
		if ( ! $data ) {
			return $value;
		}
		// The comparison screen needs a diff, never a live query or widget interaction.
		return esc_html( wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	}
}
