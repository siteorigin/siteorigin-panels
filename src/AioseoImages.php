<?php
namespace SiteOrigin\Panels;

/**
 * AIOSEO may serve a page before its saved image index is populated.
 * Associate the final public response with its post ID for this batch only.
 * Never change AIOSEO's index or run front-end widgets from a sitemap.
 */
final class AioseoImages {
	private static $observed = array();
	private static $batches  = array();

	private static function group( $type ): string {
		return get_current_blog_id() . '/' . ( is_string( $type ) ? $type : '' );
	}

	/** Keep the original row only for the duration of the per-post filter. */
	public static function observe( $entry, $id, $type = '', $context = 'post' ) {
		$id = Layout::positiveInt( $id, true );
		if ( $id && $context === 'post' && is_array( $entry ) && is_string( $entry['loc'] ?? null ) &&
			$entry['loc'] !== '' && is_array( $entry['images'] ?? null ) ) {
			self::$observed[ self::group( $type ) ][ $id ] = array( $entry['loc'], $entry['images'] );
		}
		return $entry;
	}

	/** Respect plugins that intentionally remove or redirect images and posts. */
	public static function confirm( $entry, $id, $type = '', $context = 'post' ) {
		$id    = Layout::positiveInt( $id, true );
		$group = self::group( $type );
		if ( $context === 'post' && isset( self::$observed[ $group ][ $id ] ) ) {
			list( $url, $original ) = self::$observed[ $group ][ $id ];
			unset( self::$observed[ $group ][ $id ] );
			$previous = self::$batches[ $group ][ $url ] ?? null;
			if ( ! is_array( $entry ) || $url !== ( $entry['loc'] ?? null ) || $original !== ( $entry['images'] ?? null ) ||
				( $previous !== null && $previous !== $id ) ) {
				// Ambiguous localised permalinks must not cross-contaminate pages.
				self::$batches[ $group ][ $url ] = 0;
			} else {
				self::$batches[ $group ][ $url ] = $id;
			}
		}
		return $entry;
	}

	/** Most posts on an ordinary site need no metadata or block parsing. */
	private static function candidates( array $ids ): array {
		global $wpdb;
		$filters = array( '%' . $wpdb->esc_like( 'wp:' . Editor::BLOCK ) . '%', '%wp:block%', '%wp:core/block%', 'panels_data' );
		$values  = array_merge( $ids, $filters );
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")
				AND p.post_status = 'publish' AND p.post_password = ''
				AND (p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s OR EXISTS
				(SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s))",
				$values
			)
		);
	}

	public static function complete( $entries, $type = '' ) {
		$group = self::group( $type );
		$known = self::$batches[ $group ] ?? array();
		unset( self::$batches[ $group ], self::$observed[ $group ] );
		if ( ! $known || ! is_array( $entries ) || Seo::indexing() ) {
			return $entries;
		}
		$positions = array();
		foreach ( $entries as $key => $entry ) {
			if ( is_array( $entry ) && is_string( $entry['loc'] ?? null ) && ! empty( $known[ $entry['loc'] ] ) && is_array( $entry['images'] ?? null ) ) {
				$positions[ $known[ $entry['loc'] ] ][] = $key;
			}
		}
		foreach ( array_chunk( array_keys( $positions ), 100 ) as $ids ) {
			$selected = self::candidates( $ids );
			if ( ! $selected ) {
				continue;
			}
			_prime_post_caches( $selected, false, true );
			foreach ( $selected as $id ) {
				$post = get_post( $id );
				if ( ! $post || ( $type && $type !== $post->post_type ) ) {
					continue;
				}
				$view = Seo::published( $post, array( self::class, 'collect' ) );
				if ( $view ) {
					foreach ( $positions[ $id ] as $key ) {
						$entries[ $key ]['images'] = self::merge( $entries[ $key ]['images'], $view );
					}
				}
			}
		}
		return $entries;
	}

	/** Scan just Layouts and explicit core Image siblings on a mixed document. */
	public static function collect( $classic, $blocks ): array {
		$images   = array();
		$excluded = array();
		if ( $classic ) {
			$html = MediaReview::indexImages( $classic, Portable::layout( $classic ), $excluded );
			self::record( $images, $html );
		} else {
			self::blocks( $blocks, $images, $excluded );
		}
		return array( $images, array_diff_key( $excluded, $images ) );
	}

	private static function record( array &$images, string $html ) {
		foreach ( ImageSitemaps::sources( $html ) as $candidate ) {
			$url = MediaReview::address( ImageSitemaps::url( $candidate ) );
			if ( $url ) {
				$images[ $url ] = true;
			}
		}
	}

	private static function blocks( array $blocks, array &$images, array &$excluded, array $overrides = array() ) {
		foreach ( $blocks as $block ) {
			if ( Audience::conditional( $block['attrs']['siteoriginPremium'] ?? null ) ) {
				continue;
			}
			$name = $block['blockName'] ?? '';
			if ( $name === Editor::BLOCK ) {
				$data = Layout::validate( Layout::decode( $block['attrs']['panelsData'] ?? null ), true );
				if ( $data ) {
					self::record( $images, MediaReview::indexImages( $data, Portable::layout( $data ), $excluded ) );
				}
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				self::blocks( $block['innerBlocks'], $images, $excluded, $block['soOverrides'] ?? $overrides );
			} elseif ( $name === 'core/image' ) {
				$block = $overrides ? IndexPatterns::bind( $block, $overrides ) : $block;
				$id    = MediaCache::blockId( $name, $block['attrs'] ?? array() );
				if ( ! $id || ! PortableMedia::restricted( $id ) ) {
					self::record( $images, $block['innerHTML'] ?? '' );
				}
			}
		}
	}

	/** Existing rows can be objects or arrays and may carry third-party metadata. */
	private static function merge( array $items, array $view ): array {
		list( $images, $excluded ) = $view;
		$seen                      = array();
		foreach ( $items as $key => $item ) {
			$row = (array) $item;
			$url = MediaReview::address( ImageSitemaps::url( $row['image:loc'] ?? null ) );
			if ( isset( $excluded[ $url ] ) ) {
				unset( $items[ $key ] );
			} else {
				$seen[ $url ] = true;
			}
		}
		$plugin = function_exists( 'aioseo' ) ? aioseo() : null;
		$helper = $plugin->helpers ?? null;
		$format = $plugin->sitemap->helpers ?? null;
		$parser = $plugin->sitemap->image ?? null;
		$valid  = is_callable( array( $parser, 'getImageExtensionRegexPattern' ) ) ? $parser->getImageExtensionRegexPattern() : '~\.(?:jpg|jpeg|png|gif|webp|avif)$~i';
		foreach ( array_keys( $images ) as $url ) {
			if ( count( $items ) >= 1000 ) {
				break;
			}
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			if ( is_callable( array( $helper, 'removeImageDimensions' ) ) ) {
				$original = ImageSitemaps::url( $helper->removeImageDimensions( $url ) );
				if ( $original && ! isset( $excluded[ $original ] ) ) {
					$url = $original;
				}
			}
			$address = is_callable( array( $format, 'formatUrl' ) ) ? $format->formatUrl( $url ) : $url;
			if ( is_string( $address ) && preg_match( $valid, $address ) && ! isset( $seen[ $url ] ) ) {
				$items[]      = array( 'image:loc' => $address );
				$seen[ $url ] = true;
			}
		}
		return $items;
	}
}
