<?php
namespace SiteOrigin\Panels;

/**
 * A conversion first reserves a draft and then fills it in. Protect both
 * writes, including the title and excerpt sent with the initial reservation.
 */
final class ConversionDraft {
	private $expected;
	private $rejected = false;
	private $target   = 0;

	public function discard( EditContext $context ): bool {
		return ! $this->target || $context->discard( $this->target, $this->expected['post_type'] );
	}

	private function accepts( array $values ): bool {
		foreach ( $this->expected as $field => $value ) {
			if ( ! isset( $values[ $field ] ) || ! is_scalar( $values[ $field ] ) || (string) $values[ $field ] !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	public function matches( int $id ): bool {
		$copy = $id === $this->target && ! $this->rejected ? get_post( $id ) : null;
		return $copy && $this->accepts( get_object_vars( $copy ) );
	}

	public function insert( \WP_Post $source, EditContext $context ) {
		$this->expected = array(
			'post_type'     => $source->post_type,
			'post_status'   => 'draft',
			'post_password' => $source->post_password,
			'post_author'   => get_current_user_id(),
			'post_parent'   => $source->post_parent,
		);
		$marker         = wp_unique_id( 'so-draft-' );
		$fields         = wp_slash(
			$this->expected + array(
				'_so_conversion_draft' => $marker,
				/* translators: %s is the original post title. */
				'post_title'           => sprintf( __( '%s (conversion draft)', 'siteorigin-panels' ), $source->post_title ),
				'post_excerpt'         => $source->post_excerpt,
			)
		);
		if ( ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		$guard = function ( $data, $input ) use ( $context, $marker ) {
			if ( ( $input['_so_conversion_draft'] ?? null ) !== $marker ) {
				return $data;
			}
			if ( $context->current() && $this->accepts( wp_unslash( $data ) ) && ( $data['post_content'] ?? '' ) === '' ) {
				return $data;
			}
			// WordPress is past its insert veto. A status transition can notify
			// other plugins before the caller can discard a rejected draft.
			$this->rejected = true;
			$data           = wp_slash( $this->expected ) + $data;
			foreach ( array( 'post_title', 'post_name', 'post_excerpt', 'post_content', 'post_content_filtered', 'post_password', 'guid' ) as $key ) {
				$data[ $key ] = '';
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
		try {
			$result = $context->insert(
				static function () use ( $fields ) {
					return wp_insert_post( $fields, true );
				}
			);
			if ( is_int( $result ) ) {
				$this->target = $result;
			}
			return $result;
		} finally {
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
		}
	}
}
