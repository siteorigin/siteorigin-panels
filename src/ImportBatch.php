<?php
namespace SiteOrigin\Panels;

use SiteOrigin\Widgets\ImportedLinks;

/** The importer can encounter a photo or linked page before or after the layout that uses it. */
final class ImportBatch {
	private static $active;
	private $site;
	private $user;
	private $new   = array();
	private $added = array();
	private $posts = array();
	private $files = array();
	private $urls  = array();
	private $links;
	private $patterns;

	public static function begin() {
		if ( self::$active ) {
			self::$active->detach();
		}
		if ( current_user_can( 'import' ) ) {
			self::$active = new self();
		}
	}

	private function __construct() {
		$this->site     = get_current_blog_id();
		$this->user     = get_current_user_id();
		$this->patterns = new ImportedPatterns();
		if ( class_exists( ImportedLinks::class ) ) {
			$this->links = new ImportedLinks();
		}
		add_action( 'wp_insert_post', array( $this, 'created' ), 10, 3 );
		add_action( 'add_attachment', array( $this, 'added' ) );
		add_action( 'wp_import_insert_post', array( $this, 'inserted' ), 10, 4 );
		add_action( 'wp_import_post_exists', array( $this->patterns, 'duplicate' ) );
		add_filter( 'wp_import_post_meta', array( $this, 'attachment' ), 10, 3 );
		add_action( 'import_post_meta', array( $this, 'classic' ), 10, 3 );
		add_action( 'import_end', array( self::class, 'complete' ) );
	}

	private function detach() {
		remove_action( 'wp_insert_post', array( $this, 'created' ) );
		remove_action( 'add_attachment', array( $this, 'added' ) );
		remove_action( 'wp_import_insert_post', array( $this, 'inserted' ) );
		remove_action( 'wp_import_post_exists', array( $this->patterns, 'duplicate' ) );
		remove_filter( 'wp_import_post_meta', array( $this, 'attachment' ) );
		remove_action( 'import_post_meta', array( $this, 'classic' ) );
		self::$active = null;
	}

	private function current(): bool {
		return get_current_blog_id() === $this->site && get_current_user_id() === $this->user;
	}

	public function created( $id, $post, $update ) {
		if ( ! $update && $this->current() && $post instanceof \WP_Post && ! in_array( $post->post_type, array( 'attachment', 'revision' ), true ) ) {
			$this->new[ $id ] = true;
			$this->patterns->created( $post );
			if ( $this->links ) {
				$this->links->created( $post );
			}
		}
	}

	public function added( $id ) {
		if ( $this->current() ) {
			$this->added[ $id ] = count( $this->added ) + 1;
		}
	}

	/** Reused posts also receive postmeta callbacks. Only new posts receive both insert events. */
	public function inserted( $id, $old, $fields, $item = array() ) {
		$id = MediaCache::id( $id );
		if ( true !== ( $this->new[ $id ] ?? null ) || ! $this->current() || ! empty( $fields['ID'] ) ||
			! MediaCache::id( $old ) || MediaCache::id( $old ) !== MediaCache::id( $fields['import_id'] ?? null ) ) {
			return;
		}
		unset( $this->new[ $id ] );
		if ( $this->links && is_array( $fields ) && is_array( $item ) &&
			$this->links->inserted( $id, MediaCache::id( $old ), $fields, $item ) ) {
			$this->added[ $id ] = count( $this->added ) + 1;
		}
		$body = get_post_field( 'post_content', $id, 'raw' );
		$this->patterns->inserted( $id, MediaCache::id( $old ), $fields, $item, $body );
		$this->posts[ $id ] = array();
		if ( is_string( $body ) && ( $this->patterns->tracks( $id ) || Sources::hasLayout( $body ) || false !== strpos( $body, 'wp:sowb/' ) ) ) {
			$this->posts[ $id ]['body']      = $body;
			$this->posts[ $id ]['seen']      = count( $this->added );
			$this->posts[ $id ]['rewritten'] = ImportLinks::rewritten( $item['post_content'] ?? null, $fields['post_content'] ?? null );
		}
	}

	public function classic( $id, $key, $value ) {
		if ( 'panels_data' === $key && isset( $this->posts[ $id ] ) && $this->current() && ( is_array( $value ) || is_string( $value ) ) ) {
			$this->posts[ $id ]['classic'] = hash( 'sha256', serialize( $value ) );
		}
	}

	/** New and reused posts both reach this filter with their actual destination IDs. */
	public function attachment( $meta, $id, $item ) {
		$from = MediaCache::id( $item['post_id'] ?? null );
		$to   = MediaCache::id( $id );
		if ( $from && $to && is_array( $item ) && $this->current() ) {
			$this->patterns->record( $to, $from, $item );
			if ( $this->links ) {
				$this->links->record( $to, $item );
			}
		}
		if ( $from && $to && 'attachment' === ( $item['post_type'] ?? null ) && $this->current() ) {
			$previous             = $this->files[ $from ] ?? $to;
			$this->files[ $from ] = $previous === $to ? $to : 0;
			if ( isset( $this->added[ $to ] ) ) {
				$this->urls[ $from ] = array( $item['attachment_url'] ?? '', $item['guid'] ?? '' );
			}
		}
		return $meta;
	}

	/** Collect actual selectors before loading their targets. Never scan the author's text for IDs. */
	private function required( array $probes ): array {
		$required = array();
		foreach ( $this->posts as $id => $record ) {
			if ( ! $record || ! $this->current() ) {
				continue;
			}
			$used    = array();
			$related = array();
			$seen    = count( $this->added );
			$collect = function ( $source, $displayed = true ) use ( &$used, &$related, &$seen, $probes ) {
				// Only recognized link and post selection controls report "post: N".
				$link   = isset( $probes[ $source ] );
				$target = $link ? $this->links->target( $source ) : ( $this->files[ $source ] ?? 0 );
				$same   = $source === ( $link ? 'post: ' . $target : $target );
				if ( $target && ( ! $same || ( $displayed && ( $this->added[ $target ] ?? 0 ) > $seen ) ) ) {
					$used[ $source ] = $target;
				} elseif ( $target && $link && ! $displayed ) {
					// A list can contain a mix of moved and retained posts. Confirm
					// the entire list without refreshing an unchanged block copy.
					$related[ $source ] = $target;
				}
				return false;
			};
			if ( isset( $record['classic'] ) ) {
				$layout = get_post_meta( $id, 'panels_data', true );
				if ( hash( 'sha256', serialize( $layout ) ) !== $record['classic'] ) {
					continue;
				}
				ImportedMedia::stored( $layout, $probes, $collect );
			}
			if ( isset( $record['body'] ) ) {
				$seen = $record['seen'];
				try {
					ImportedMedia::blocks( $record['body'], $probes, $collect );
				} catch ( \InvalidArgumentException $error ) {
					continue;
				}
			}
			$pattern = $this->urls && $this->patterns->tracks( $id );
			if ( ( ! $used && ! $pattern ) || ! $this->current() || ! current_user_can( 'edit_post', $id ) || metadata_exists( 'post', $id, LayoutImport::BACKUP ) ) {
				continue;
			}
			if ( $pattern ) {
				wp_cache_delete( $id, 'posts' );
			}
			$this->posts[ $id ]['used']    = $used;
			$this->posts[ $id ]['related'] = $related;
			$required                     += $used + $related;
			if ( $this->urls && isset( $record['body'] ) && $record['body'] !== get_post_field( 'post_content', $id, 'raw' ) ) {
				// Check adjacent native images too. The importer rewrites their addresses in SQL.
				$this->posts[ $id ]['backfill'] = $pattern;
				foreach ( $this->urls as $old => $links ) {
					if ( isset( $required[ $old ] ) || ! $this->files[ $old ] ) {
						continue;
					}
					if ( ImportLinks::mentioned( $links, $record ) ) {
						$required[ $old ] = $this->files[ $old ];
					}
				}
			}
		}
		return $required;
	}

	/** Removing the current priority during dispatch can skip the next plugin's callback. */
	public static function complete() {
		if ( self::$active ) {
			self::$active->finish();
		}
	}

	private function finish() {
		$this->detach();
		if ( ! $this->current() || ! current_user_can( 'import' ) || ! $this->posts ) {
			return;
		}
		$this->selections();
		$this->patterns->finish();
	}

	private function selections() {
		$probes = $this->links ? $this->links->probes() : array();
		if ( ! $this->files && ! $probes ) {
			return;
		}
		$required = $this->required( $probes );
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
			if ( isset( $probes[ $old ] ) ) {
				if ( $this->current() && $this->links->valid( $old, $id ) ) {
					if ( $old === 'post: ' . $id ) {
						$kept[ $old ] = $id;
					} else {
						$ids[ $old ] = $id;
					}
				}
				continue;
			}
			$file = ImportUpdate::attachment( $id );
			if ( ! $file ) {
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
				// A native image may have changed on a page with only a pattern reference.
				if ( ! empty( $record['backfill'] ) && $this->current() && ImportLinks::matches( get_post_field( 'post_content', $id, 'raw' ), $record, $urls ) ) {
					$this->patterns->updated( $id, $record['body'], $id );
				}
				if ( empty( $record['used'] ) ) {
					continue;
				}
				$late   = array_intersect_key( $record['used'], $kept );
				$mapped = array_intersect_key( $record['used'], $ids );
				if ( ( $mapped || $late ) && $this->current() && current_user_can( 'edit_post', $id ) && ! metadata_exists( 'post', $id, LayoutImport::BACKUP ) ) {
					$mapped += array_intersect_key( $record['related'], $kept );
					$this->apply( $id, $record, $mapped, $urls, $late );
				}
			}
		}
	}

	private function apply( int $id, array $record, array $ids, array $urls, array $late ) {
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
			if ( ! ImportLinks::matches( $body, $record, $urls ) ) {
				return;
			}
			$later = $late ? static function ( $source, $displayed = true ) use ( $late ) {
				return $displayed && isset( $late[ $source ] );
			} : null;
			try {
				$body = ImportedMedia::blocks( $body, $ids + $late, $later, $refresh );
			} catch ( \InvalidArgumentException $error ) {
				return;
			}
		}
		if ( ( ! $refresh && $layout === $before['layout'] && $body === $before['content'] ) ||
			! $this->current() || ! LayoutValues::sameStored( $before, Documents::read( $id ) ) ) {
			return;
		}
		$update = new ImportUpdate( $post, $refresh || $body !== $before['content'] ? $body : null, $ids + $late, $this->links );
		$result = Documents::write( $id, '' === $layout ? null : $layout, $update );
		$this->patterns->updated( $id, $before['content'], $result );
	}
}
