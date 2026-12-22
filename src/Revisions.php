<?php
namespace SiteOrigin\Panels;

/** Preserve layout-only changes even when the portable copy has not changed. */
class Revisions {
	private static $transformed = array();

	/** Only a matching WordPress restore event may replay the exact stored bytes. */
	public static function note( int $id, string $input, string $output ) {
		if ( $id && $input !== $output ) {
			self::$transformed[ get_current_blog_id() ][ $id ] = array( hash( 'sha256', $input ), hash( 'sha256', $output ) );
		}
	}

	public static function single() {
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
		add_action( 'save_post', array( $this, 'save_post' ), 11, 2 );
		add_action( '_wp_put_post_revision', array( Admin::class, 'snapshot' ), 20, 2 );
		add_action( 'wp_restore_post_revision', array( $this, 'revisions_restore' ), 10, 2 );
	}

	public function changed( $changed, $last, $post ) {
		return $changed || ! LayoutValues::sameStored( get_post_meta( $post->ID, 'panels_data', true ), get_post_meta( $last->ID, 'panels_data', true ) ) ||
			get_post_meta( $post->ID, Sources::ARCHIVED, true ) !== get_post_meta( $last->ID, Sources::ARCHIVED, true ) ||
			ClassicMaps::read( $post->ID, get_post_meta( $post->ID, 'panels_data', true ) ) !==
			ClassicMaps::read( $last->ID, get_post_meta( $last->ID, 'panels_data', true ) );
	}

	public function save_post( $post_id, $post ) {
		if ( ! $post instanceof \WP_Post || $post->post_type !== 'revision' || ! $post->post_parent ) {
			return;
		}
		// Importers may insert a revision directly. When core owns this key it
		// appends metadata after save_post, so let the later hook confirm it.
		$type = get_post_type( $post->post_parent );
		if ( ! $type ) {
			return;
		}
		if ( function_exists( 'wp_post_revision_meta_keys' ) ) {
			$keys = wp_post_revision_meta_keys( $type );
			if ( in_array( 'panels_data', $keys, true ) || in_array( Sources::ARCHIVED, $keys, true ) ) {
				return;
			}
		}
		Admin::snapshot( $post_id, $post );
	}

	public function revisions_restore( $post_id, $revision_id ) {
		$context = new EditContext();
		$blog    = get_current_blog_id();
		if ( ! current_user_can( 'edit_post', $post_id ) || (int) wp_is_post_revision( $revision_id ) !== (int) $post_id || ! $context->current() ) {
			return;
		}
		$pair = self::$transformed[ $blog ][ $post_id ] ?? null;
		unset( self::$transformed[ $blog ][ $post_id ] );
		if ( is_wp_error( Admin::restore( $post_id, $revision_id ) ) || ! $context->current() ) {
			return;
		}
		if ( $pair && current_user_can( 'unfiltered_html' ) ) {
			$original = (string) get_post_field( 'post_content', $revision_id, 'raw' );
			$stored   = (string) get_post_field( 'post_content', $post_id, 'raw' );
			if ( $pair === array( hash( 'sha256', $original ), hash( 'sha256', $stored ) ) && $context->current() ) {
				$review  = new ReviewedContent( $post_id, $stored, $original, '__return_null' );
				$updated = Admin::single()->with_save_guard(
					static function () use ( $post_id, $original, $review ) {
						return Blocks::storePrepared( $post_id, $original, $review );
					}
				);
				if ( is_wp_error( $updated ) ) {
					return;
				}
			}
		}
		if ( $context->current() ) {
			$context->revision( $post_id );
		}
	}

	public function revisions_fields( $fields ) {
		// Core preloads one comparison on the revision screen. Dragging the
		// slider loads the rest through admin-ajax, which has no current screen.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! doing_action( 'wp_after_insert_post' ) &&
			( ( $screen && $screen->base === 'revision' ) || doing_action( 'wp_ajax_get-revision-diffs' ) ) ) {
			$fields['panels_data_field'] = __( 'Page Builder layout', 'siteorigin-panels' );
		}
		return $fields;
	}

	public function revisions_field( $value, $field, $revision ) {
		$parent = wp_is_post_revision( $revision->ID );
		if ( ! $parent || ! current_user_can( 'edit_post', $parent ) ) {
			return $value;
		}
		$data = Layout::validate( Layout::decode( get_post_meta( $revision->ID, 'panels_data', true ) ), true );
		if ( ! $data ) {
			return $value;
		}
		// The comparison screen needs a diff, never a live query or widget interaction.
		return esc_html( wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	}
}
