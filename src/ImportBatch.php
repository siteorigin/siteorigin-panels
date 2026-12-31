<?php
namespace SiteOrigin\Panels;

/** The importer can encounter a photograph before or after the post that uses it. */
final class ImportBatch {
	private static $active;
	private $site;
	private $user;
	private $new   = array();
	private $added = array();
	private $posts = array();
	private $files = array();
	private $urls  = array();

	public static function begin() {
		if ( self::$active ) {
			self::$active->detach();
		}
		if ( current_user_can( 'import' ) ) {
			self::$active = new self();
		}
	}

	private function __construct() {
		$this->site = get_current_blog_id();
		$this->user = get_current_user_id();
		add_action( 'wp_insert_post', array( $this, 'created' ), 10, 3 );
		add_action( 'add_attachment', array( $this, 'added' ) );
		add_action( 'wp_import_insert_post', array( $this, 'inserted' ), 10, 3 );
		add_filter( 'wp_import_post_meta', array( $this, 'attachment' ), 10, 3 );
		add_action( 'import_post_meta', array( $this, 'classic' ), 10, 3 );
		add_action( 'import_end', array( $this, 'finish' ) );
	}

	private function detach() {
		remove_action( 'wp_insert_post', array( $this, 'created' ) );
		remove_action( 'add_attachment', array( $this, 'added' ) );
		remove_action( 'wp_import_insert_post', array( $this, 'inserted' ) );
		remove_filter( 'wp_import_post_meta', array( $this, 'attachment' ) );
		remove_action( 'import_post_meta', array( $this, 'classic' ) );
		remove_action( 'import_end', array( $this, 'finish' ) );
		self::$active = null;
	}

	private function current(): bool {
		return get_current_blog_id() === $this->site && get_current_user_id() === $this->user;
	}

	public function created( $id, $post, $update ) {
		if ( ! $update && $this->current() && $post instanceof \WP_Post && ! in_array( $post->post_type, array( 'attachment', 'revision' ), true ) ) {
			$this->new[ $id ] = true;
		}
	}

	public function added( $id ) {
		if ( $this->current() ) {
			$this->added[ $id ] = count( $this->added ) + 1;
		}
	}

	/** Reused posts also receive postmeta callbacks. Only new posts receive both insert events. */
	public function inserted( $id, $old, $fields ) {
		$id = MediaCache::id( $id );
		if ( true !== ( $this->new[ $id ] ?? null ) || ! $this->current() || ! empty( $fields['ID'] ) ||
			! MediaCache::id( $old ) || MediaCache::id( $old ) !== MediaCache::id( $fields['import_id'] ?? null ) ) {
			return;
		}
		unset( $this->new[ $id ] );
		$body               = get_post_field( 'post_content', $id, 'raw' );
		$this->posts[ $id ] = array();
		if ( is_string( $body ) && ( Sources::hasLayout( $body ) || false !== strpos( $body, 'wp:sowb/' ) ) ) {
			$this->posts[ $id ]['body'] = $body;
			$this->posts[ $id ]['seen'] = count( $this->added );
		}
	}

	public function classic( $id, $key, $value ) {
		if ( 'panels_data' === $key && isset( $this->posts[ $id ] ) && $this->current() && ( is_array( $value ) || is_string( $value ) ) ) {
			$this->posts[ $id ]['classic'] = hash( 'sha256', serialize( $value ) );
		}
	}

	/** Both newly inserted and reused attachments arrive here with their real IDs. */
	public function attachment( $meta, $id, $item ) {
		$from = MediaCache::id( $item['post_id'] ?? null );
		$to   = MediaCache::id( $id );
		if ( $from && $to && 'attachment' === ( $item['post_type'] ?? null ) && $this->current() ) {
			$previous             = $this->files[ $from ] ?? $to;
			$this->files[ $from ] = $previous === $to ? $to : 0;
			if ( isset( $this->added[ $to ] ) ) {
				$this->urls[ $from ] = array( $item['attachment_url'] ?? '', $item['guid'] ?? '' );
			}
		}
		return $meta;
	}

	/** Collect selectors before loading attachments. Most files on a site do not belong to a layout. */
	private function required(): array {
		$required = array();
		foreach ( $this->posts as $id => $record ) {
			if ( ! $record || ! $this->current() ) {
				continue;
			}
			$used    = array();
			$seen    = count( $this->added );
			$collect = function ( $source, $displayed = true ) use ( &$used, &$seen ) {
				$target = $this->files[ $source ] ?? 0;
				if ( $target && ( $target !== $source || ( $displayed && ( $this->added[ $target ] ?? 0 ) > $seen ) ) ) {
					$used[ $source ] = $target;
				}
				return false;
			};
			if ( isset( $record['classic'] ) ) {
				$layout = get_post_meta( $id, 'panels_data', true );
				if ( hash( 'sha256', serialize( $layout ) ) !== $record['classic'] ) {
					continue;
				}
				ImportedMedia::stored( $layout, array(), $collect );
			}
			if ( isset( $record['body'] ) ) {
				$seen = $record['seen'];
				try {
					ImportedMedia::blocks( $record['body'], array(), $collect );
				} catch ( \InvalidArgumentException $error ) {
					continue;
				}
			}
			if ( ! $used || ! $this->current() || ! current_user_can( 'edit_post', $id ) || metadata_exists( 'post', $id, LayoutImport::BACKUP ) ) {
				continue;
			}
			$this->posts[ $id ]['used'] = $used;
			$required                  += $used;
			if ( $this->urls && isset( $record['body'] ) && $record['body'] !== get_post_field( 'post_content', $id, 'raw' ) ) {
				// Check adjacent native images too. The importer rewrites their addresses in SQL.
				foreach ( $this->urls as $old => $links ) {
					if ( isset( $required[ $old ] ) || ! $this->files[ $old ] ) {
						continue;
					}
					foreach ( $links as $link ) {
						if ( is_string( $link ) && $link && false !== strpos( $record['body'], preg_replace( '~\.[a-z0-9]+$~iD', '', $link ) ) ) {
							$required[ $old ] = $this->files[ $old ];
							break;
						}
					}
				}
			}
		}
		return $required;
	}

	public function finish() {
		$this->detach();
		if ( ! $this->current() || ! current_user_can( 'import' ) || ! $this->files || ! $this->posts ) {
			return;
		}
		$required = $this->required();
		if ( ! $this->current() || ! $required ) {
			return;
		}
		if ( count( $required ) > 1 && ! wp_suspend_cache_addition() ) {
			foreach ( array_chunk( array_unique( $required ), 100 ) as $batch ) {
				_prime_post_caches( $batch, false, false );
				if ( ! $this->current() ) {
					return;
				}
			}
		}
		$ids  = array();
		$urls = array();
		$kept = array();
		foreach ( $required as $old => $id ) {
			$file = get_post( $id );
			if ( ! $file || 'attachment' !== $file->post_type || in_array( $file->post_status, array( 'trash', 'auto-draft' ), true ) || ! current_user_can( 'read_post', $id ) ) {
				continue;
			}
			if ( $id !== $old ) {
				$ids[ $old ] = $id;
			} elseif ( isset( $this->added[ $id ] ) ) {
				$kept[ $id ] = $this->added[ $id ];
			}
			foreach ( $this->urls[ $old ] ?? array() as $key => $url ) {
				if ( is_string( $url ) && preg_match( '~^https?://~i', $url ) && '' !== $file->guid ) {
					$urls[ $url ] = $file->guid;
					// The importer also replaces resized variants of the attachment URL.
					if ( 0 === $key && 0 === strpos( $file->post_mime_type, 'image/' ) &&
						preg_match( '~^(.+/[^/?#]+)\.[a-z0-9]+$~iD', $url, $from ) &&
						preg_match( '~^(.+/[^/?#]+)\.[a-z0-9]+$~iD', $file->guid, $to ) ) {
						$urls[ $from[1] ] = $to[1];
					}
				}
			}
		}
		if ( $ids || $kept ) {
			foreach ( $this->posts as $id => $record ) {
				if ( empty( $record['used'] ) ) {
					continue;
				}
				$seen   = $record['seen'] ?? count( $this->added );
				$later  = $kept && $seen < count( $this->added ) ? static function ( $source, $displayed = true ) use ( $kept, $seen ) {
					return $displayed && ( $kept[ $source ] ?? 0 ) > $seen;
				} : null;
				$mapped = array_intersect_key( $record['used'], $ids );
				if ( ( $mapped || $later ) && $this->current() && current_user_can( 'edit_post', $id ) && ! metadata_exists( 'post', $id, LayoutImport::BACKUP ) ) {
					$this->apply( $id, $record, $mapped, $urls, $later );
				}
			}
		}
	}

	private function apply( int $id, array $record, array $ids, array $urls, $later ) {
		$post = get_post( $id );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return;
		}
		$before  = Documents::read( $id );
		$layout  = $before['layout'];
		$body    = $before['content'];
		$refresh = false;
		if ( isset( $record['classic'] ) ) {
			if ( 1 !== count( get_post_meta( $id, 'panels_data' ) ) || hash( 'sha256', serialize( $layout ) ) !== $record['classic'] ) {
				return;
			}
			$layout = ImportedMedia::stored( $layout, $ids );
		}
		if ( isset( $record['body'] ) ) {
			// Core backfills imported file addresses before import_end. Leave every other edit alone.
			if ( $record['body'] !== $body && strtr( $record['body'], $urls ) !== $body ) {
				return;
			}
			try {
				$body = ImportedMedia::blocks( $body, $ids, $later, $refresh );
			} catch ( \InvalidArgumentException $error ) {
				return;
			}
		}
		if ( ( ! $refresh && $layout === $before['layout'] && $body === $before['content'] ) ||
			! $this->current() || ! LayoutValues::sameStored( $before, Documents::read( $id ) ) ) {
			return;
		}
		$changed = $body !== $before['content'];
		$result  = Documents::write( $id, '' === $layout ? null : $layout, $changed ? $body : null );
		if ( $refresh && ! $changed && ! is_wp_error( $result ) && $this->current() && current_user_can( 'edit_post', $id ) &&
			$body === get_post_field( 'post_content', $id, 'raw' ) && ! EditContext::lockError( $id ) ) {
			// A standalone widget may need a new copy without changing its settings.
			Admin::single()->with_save_guard(
				static function () use ( $id, $body ) {
					return ReviewedContent::update( $id, $body );
				}
			);
		}
	}
}
