<?php
namespace SiteOrigin\Panels;

/** A single post whose media selectors WordPress can resolve at the end of an import. */
final class ImportUpdate {
	private $context;
	private $original;
	private $body;
	private $files;

	public function __construct( \WP_Post $post, $body, array $files ) {
		$this->context  = new EditContext();
		$this->original = get_object_vars( $post );
		$this->body     = $body;
		$this->files    = array_unique( $files );
	}

	/** A null body leaves a Classic page's independently authored copy intact. */
	public function content() {
		return $this->body;
	}

	public function matches( int $id ): bool {
		if ( ! $this->context->current() || ! current_user_can( 'import' ) || ! current_user_can( 'edit_post', $id ) ||
			EditContext::lockError( $id ) || metadata_exists( 'post', $id, LayoutImport::BACKUP ) ) {
			return false;
		}
		$post = get_post( $id );
		return $post && $this->original === get_object_vars( $post ) && $this->context->current();
	}

	public static function attachment( int $id ) {
		$file = get_post( $id );
		return $file && 'attachment' === $file->post_type && ! in_array( $file->post_status, array( 'trash', 'auto-draft' ), true ) &&
			current_user_can( 'read_post', $id ) ? $file : null;
	}

	/** Run after save filters, while we can still decline the outer write. */
	public function readable(): bool {
		foreach ( $this->files as $id ) {
			if ( ! $this->context->current() || ! self::attachment( $id ) ) {
				return false;
			}
		}
		return $this->context->current();
	}
}
