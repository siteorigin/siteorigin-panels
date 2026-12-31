<?php
namespace SiteOrigin\Panels;

/**
 * Portable HTML is shared by every reader, including when the rule provider
 * has been removed. Recognize stored display conditions without deciding
 * which readers match them or modifying the author's source document.
 */
final class Audience {
	private static function on( $value ): bool {
		return ! in_array( $value, array( false, 0, '0', 'false', 'off', 'no', '', null, array() ), true );
	}

	public static function conditional( $settings ): bool {
		if ( ! $settings ) {
			return false;
		}
		$style = (array) $settings;
		if ( ( isset( $style['disable_logged_in'] ) && self::on( $style['disable_logged_in'] ) ) ||
			( isset( $style['disable_logged_out'] ) && self::on( $style['disable_logged_out'] ) ) ||
			( isset( $style['disable_widget'] ) && self::on( $style['disable_widget'] ) ) ||
			( isset( $style['disable_row'] ) && self::on( $style['disable_row'] ) ) ) {
			return true;
		}
		if ( isset( $style['toggle_user_role'] ) ) {
			$roles = (array) $style['toggle_user_role'];
			if ( ( $roles['roles'] ?? $style['toggle_user_role_roles'] ?? false ) &&
				self::on( $roles['enabled'] ?? $roles['state'] ?? $style['toggle_user_role'] ) ) {
				return true;
			}
		}
		// Older rows store dates outside the group. An empty schedule inherits
		// those dates, unlike a role selector, which needs an active switch.
		$toggle   = $style['toggle_scheduling'] ?? null;
		$schedule = (array) $toggle;
		$from     = $style['toggle_scheduling_toggle_date_from'] ?? $schedule['toggle_date_from'] ?? $style['toggle_date_from'] ?? false;
		$to       = $style['toggle_scheduling_toggle_date_to'] ?? $schedule['toggle_date_to'] ?? $style['toggle_date_to'] ?? false;
		if ( ! $from && ! $to ) {
			return false;
		}
		return $toggle === null || self::on( $schedule['enabled'] ?? $schedule['state'] ?? ( is_array( $toggle ) ? true : $toggle ) );
	}

	public static function document( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		// An older companion may not recognize every stored representation.
		if ( function_exists( 'siteorigin_premium_document_restricted' ) && siteorigin_premium_document_restricted( $id ) ) {
			return true;
		}
		return self::documentSettings( (array) get_post_meta( $id, 'siteorigin_premium_meta', true ) );
	}

	/** The importer receives the document rules before WordPress writes its post metadata. */
	public static function documentSettings( array $meta ): bool {
		$rule = (array) ( $meta['toggle_visibility'] ?? array() );
		if ( ! in_array( $rule['target'] ?? null, array( 'page', 'content' ), true ) ) {
			return false;
		}
		if ( 'show' !== ( $rule['status'] ?? $rule['action'] ?? 'disabled' ) ) {
			return true;
		}
		// A partially imported group is not evidence that its author removed
		// the restriction. Leave the metadata available for explicit repair.
		if ( self::unreadableGroup( $rule['advanced'] ?? null ) ) {
			return true;
		}
		$advanced = (array) ( $rule['advanced'] ?? array() );
		if ( self::unreadableGroup( $advanced['scheduling'] ?? null ) ) {
			return true;
		}
		$schedule = (array) ( $advanced['scheduling'] ?? array() );
		if ( ! empty( $advanced['user_roles'] ) || ! empty( $schedule['toggle_date_from'] ) || ! empty( $schedule['toggle_date_to'] ) ) {
			return true;
		}
		if ( ! isset( $rule['action'] ) || isset( $rule['status'] ) ) {
			if ( self::unreadableGroup( $rule['toggle_user_roles_data'] ?? null ) || self::unreadableGroup( $rule['toggle_scheduling_data'] ?? null ) ) {
				return true;
			}
			$roles = (array) ( $rule['toggle_user_roles_data'] ?? array() );
			$dates = (array) ( $rule['toggle_scheduling_data'] ?? array() );
			return ! empty( $roles['roles'] ) || ! empty( $dates['toggle_date_from'] ) || ! empty( $dates['toggle_date_to'] );
		}
		return false;
	}

	private static function unreadableGroup( $value ): bool {
		return ! is_array( $value ) && ! empty( $value );
	}

	/** A viewport map only controls styles. Gutenberg's boolean false hides the entire block. */
	private static function coreHidden( $attrs ): bool {
		$metadata = is_object( $attrs ) ? $attrs->metadata ?? null : $attrs['metadata'] ?? null;
		return is_object( $metadata ) ? false === ( $metadata->blockVisibility ?? null ) : false === ( $metadata['blockVisibility'] ?? null );
	}

	public static function blockRestricted( $attrs ): bool {
		$attrs = (array) $attrs;
		return self::coreHidden( $attrs ) || self::conditional( $attrs['siteoriginPremium'] ?? null );
	}

	public static function mayHaveRule( string $source ): bool {
		return false !== strpos( $source, 'siteoriginPremium' ) || false !== strpos( $source, 'blockVisibility' ) || false !== strpos( $source, '\u' );
	}

	/** Does flattening a layout or compound widget discard a display condition? */
	public static function contains( $value, int $depth = 0 ): bool {
		if ( $depth > 96 ) {
			return true;
		}
		if ( is_string( $value ) ) {
			if ( self::text( $value ) !== $value ) {
				return true;
			}
			if ( strpos( $value, 'toggle_' ) === false && strpos( $value, 'disable_' ) === false && ! self::mayHaveRule( $value ) ) {
				return false;
			}
			if ( Sources::hasBlocks( $value ) ) {
				return self::markup( $value ) !== $value;
			}
			$value = Layout::decode( $value );
		}
		if ( ! is_array( $value ) && ! ( $value instanceof \stdClass ) ) {
			return false;
		}
		$values = (array) $value;
		if ( self::conditional( $values['style'] ?? null ) || self::blockRestricted( $values ) ) {
			return true;
		}
		foreach ( $values as $item ) {
			if ( self::contains( $item, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/** Discard conditional ranges in a core Block widget without rendering dynamic blocks. */
	public static function markup( string $html ): string {
		if ( ! self::mayHaveRule( $html ) || ! Sources::hasBlocks( $html ) ) {
			return $html;
		}
		$blocks = parse_blocks( $html );
		$public = self::stripBlocks( $blocks );
		return $blocks === $public ? $html : serialize_blocks( $public );
	}

	private static function stripBlocks( array $blocks, int $depth = 0 ): array {
		foreach ( $blocks as $index => $item ) {
			if ( $depth >= 96 || self::blockRestricted( $item['attrs'] ?? null ) ) {
				$blocks[ $index ] = array(
					'blockName'    => null,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array( '' ),
				);
			} elseif ( ! empty( $item['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::stripBlocks( $item['innerBlocks'], $depth + 1 );
			}
		}
		return $blocks;
	}

	/** Work on a validated read-only copy. Preserve original widget indices and row keys. */
	public static function publicLayout( array $data ): array {
		$rows    = array();
		$columns = array();
		foreach ( $data['grids'] as $key => $row ) {
			$rows[ $key ] = self::conditional( $row['style'] ?? null );
			if ( $rows[ $key ] ) {
				$data['grids'][ $key ]['style'] = array();
			}
		}
		foreach ( $data['grid_cells'] as $key => $cell ) {
			$row               = $cell['grid'];
			$hidden            = $rows[ $row ] || self::conditional( $cell['style'] ?? null );
			$columns[ $row ][] = $hidden;
			if ( $hidden ) {
				$data['grid_cells'][ $key ]['style'] = array();
			}
		}
		foreach ( $data['widgets'] as $key => $widget ) {
			$info = Layout::info( $widget );
			if ( $columns[ $info['grid'] ][ $info['cell'] ] || self::conditional( $info['style'] ?? null ) || self::conditional( $widget['siteoriginPremium'] ?? null ) ) {
				unset( $data['widgets'][ $key ] );
			}
		}
		return $data;
	}

	/** Remove whole conditional ranges, including nested and unclosed wrappers. */
	public static function text( string $value ): string {
		$depth = 0;
		return self::outsideShortcodes( $value, $depth );
	}

	private static function outsideShortcodes( string $value, int &$depth ): string {
		if ( stripos( $value, 'toggle_visibility' ) === false ||
			! preg_match_all( '~(?<!\[)\[(/?)toggle_visibility(?=[\s/\]])[^\]]*\]~i', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $depth ? '' : $value;
		}
		$cursor = 0;
		$public = '';
		foreach ( $matches as $match ) {
			list( $tag, $offset ) = $match[0];
			if ( ! $depth ) {
				$public .= substr( $value, $cursor, $offset - $cursor );
			}
			if ( $match[1][0] !== '' ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( substr( $tag, -2 ) !== '/]' ) {
				++$depth;
			}
			$cursor = $offset + strlen( $tag );
		}
		return $depth ? $public : $public . substr( $value, $cursor );
	}

	/** Keep the same pagination and exact public bytes, including object-valued
	 * attributes. A hidden range may open and close on different pages. */
	public static function pages( array $pages ): array {
		return self::project( $pages, false );
	}

	/** An imported excerpt is a single shared fragment. Remove restricted
	 * ranges without rendering blocks or serializing the public neighbors. */
	public static function manual( string $source ): string {
		return self::project( array( $source ), true )[0];
	}

	/** A shortcode can start in a hidden Group and end outside it, or the
	 * reverse. Read all fragments in order but only return the public ones. */
	private static function project( array $pages, bool $manual ): array {
		$depth  = 0;
		$hidden = array();
		foreach ( $pages as $key => $source ) {
			if ( is_string( $source ) && ( $depth || self::mayHaveRule( $source ) ) ) {
				$ranges = self::ranges( $source, $depth, $manual );
				if ( $ranges ) {
					$hidden[ $key ] = $ranges;
				}
			}
		}
		$summary = $manual || doing_filter( 'get_the_excerpt' ) || Seo::indexing() || doing_action( 'wpseo_head' );
		if ( ! $hidden ) {
			return $manual ? array( VisibilityShortcodes::read( $pages[0], true ) ) : VisibilityShortcodes::pages( $pages, $summary );
		}
		$parts        = array();
		$destinations = array();
		foreach ( $pages as $key => $source ) {
			if ( ! is_string( $source ) ) {
				continue;
			}
			$cursor = 0;
			foreach ( $hidden[ $key ] ?? array() as list( $start, $end ) ) {
				if ( $start > $cursor ) {
					$destinations[ count( $parts ) ] = $key;
					$parts[]                         = substr( $source, $cursor, $start - $cursor );
				}
				$parts[] = substr( $source, $start, $end - $start );
				$cursor  = $end;
			}
			$destinations[ count( $parts ) ] = $key;
			$parts[]                         = (string) substr( $source, $cursor );
			$pages[ $key ]                   = '';
		}
		$parts = VisibilityShortcodes::pages( $parts, $summary );
		foreach ( $destinations as $index => $key ) {
			$pages[ $key ] .= $parts[ $index ];
		}
		return $pages;
	}

	/** Return disjoint byte ranges. The open block depth travels between pages. */
	private static function ranges( string $source, int &$depth, bool $shared ): array {
		$scan           = new \WP_Block_Parser();
		$scan->document = $source;
		$scan->offset   = 0;
		$cursor         = 0;
		$hidden         = array();
		while ( $scan->offset < strlen( $source ) ) {
			list( $kind, $name, $attrs, $start, $size ) = $scan->next_token();
			if ( $size <= 0 || $start < $scan->offset ) {
				break;
			}
			$scan->offset = $start + $size;
			if ( $depth ) {
				if ( 'block-opener' === $kind ) {
					++$depth;
				} elseif ( 'block-closer' === $kind && ! --$depth ) {
					$hidden[] = array( $cursor, $scan->offset );
				}
			} elseif ( 'block-closer' !== $kind && ( self::coreHidden( $attrs ) ||
				( $shared ? self::conditional( $attrs['siteoriginPremium'] ?? null ) : ! self::permitted( $name, $attrs['siteoriginPremium'] ?? null ) ) ) ) {
				if ( 'block-opener' === $kind ) {
					$cursor = $start;
					$depth  = 1;
				} else {
					$hidden[] = array( $start, $scan->offset );
				}
			}
		}
		if ( $depth ) {
			$hidden[] = array( $cursor, strlen( $source ) );
		}
		return $hidden;
	}

	/** Preserve dormant block settings on Group, Column and other ancestors. */
	public static function schema( $args ) {
		if ( ! isset( $args['attributes']['siteoriginPremium'] ) && ( ! isset( $args['attributes'] ) || is_array( $args['attributes'] ) ) ) {
			$args['attributes']['siteoriginPremium'] = array( 'type' => 'object' );
		}
		return $args;
	}

	public static function inherited( $parent ): bool {
		return $parent instanceof \WP_Block && ( ! empty( $parent->parsed_block['_so_panels_conditional'] ) ||
			self::blockRestricted( $parent->parsed_block['attrs'] ?? null ) );
	}

	/** A registered provider can still deny access to this particular block. */
	private static function permitted( $name, $settings ): bool {
		if ( ! self::conditional( $settings ) ) {
			return true;
		}
		if ( Seo::indexing() || doing_action( 'wpseo_head' ) || ! has_filter( 'siteorigin_premium_block_visible' ) ) {
			return false;
		}
		$settings = (array) $settings;
		$identity = array(
			'blockName' => $name,
			'attrs'     => array( 'siteoriginPremium' => $settings ),
		);
		return (bool) apply_filters( 'siteorigin_premium_block_visible', true, $settings, $identity );
	}

	private static function withheld( $block ): bool {
		return ! empty( $block['_so_panels_withheld'] ) || self::coreHidden( $block['attrs'] ?? null ) ||
			( ! empty( $block['_so_panels_conditional'] ) && ( Seo::indexing() || doing_action( 'wpseo_head' ) || ! has_filter( 'siteorigin_premium_block_visible' ) ) ) ||
			( ! empty( $block['attrs']['siteoriginPremium'] ) && ! self::permitted( $block['blockName'] ?? '', $block['attrs']['siteoriginPremium'] ) );
	}

	/** Raw attributes and callback attributes can differ after schema validation or bindings. */
	public static function layoutAllowed( $attrs, $block ): bool {
		$parsed = $block->parsed_block ?? array();
		$live   = $attrs['siteoriginPremium'] ?? null;
		return ! self::coreHidden( $attrs ) && ! self::withheld( $parsed ) && ( $live === ( $parsed['attrs']['siteoriginPremium'] ?? null ) || self::permitted( Editor::BLOCK, $live ) );
	}

	/** A direct WP_Block render skips its own pre-render hook. Check its rule
	 * before rendering each child, including cache hits and ordinary paragraphs. */
	public static function beforeBlock( $html, $block, $parent = null ) {
		if ( $html !== '' && ( self::withheld( $block ) || ( $parent instanceof \WP_Block && self::withheld( $parent->parsed_block ) ) ) ) {
			return '';
		}
		return $html;
	}

	/**
	 * A pattern renders inside its host's loop. Look up the actual reference
	 * before its dynamic children run and on direct WP_Block renders.
	 */
	public static function preRenderPattern( $html, $block, $parent = null ) {
		$html = self::beforeBlock( $html, $block, $parent );
		if ( $html === '' || ( $block['blockName'] ?? '' ) !== 'core/block' ) {
			return $html;
		}
		$id      = Layout::positiveInt( $block['attrs']['ref'] ?? null, true );
		$pattern = $id ? get_post( $id ) : null;
		if ( ! $pattern || $pattern->post_type !== 'wp_block' || $pattern->post_status !== 'publish' || $pattern->post_password !== '' ) {
			return '';
		}
		$shared = doing_action( 'wpseo_head' ) || Seo::indexing();
		if ( self::document( $id ) && ( $shared || ! has_filter( 'siteorigin_premium_document_visible' ) ||
			! apply_filters( 'siteorigin_premium_document_visible', true, $pattern ) ) ) {
			return '';
		}
		return $html;
	}

	public static function provider(): bool {
		return has_filter( 'siteorigin_premium_block_visible' ) ||
			( class_exists( 'SiteOrigin_Premium_Plugin_Toggle_Visibility_Page_Builder', false ) && shortcode_exists( 'toggle_visibility' ) );
	}

	/**
	 * Keep both ends of a text field around a visibility shortcode. A compound
	 * Bundle widget can hold another layout, so defer to its own rule reader.
	 */
	public static function widget( string $class, array $values ) {
		if ( self::conditional( $values['siteoriginPremium'] ?? null ) ) {
			return null;
		}
		foreach ( array( 'title', 'content', 'text' ) as $field ) {
			if ( is_string( $values[ $field ] ?? null ) ) {
				$values[ $field ] = self::text( self::markup( $values[ $field ] ) );
			}
		}
		if ( stripos( $class, 'SiteOrigin_Widget_' ) === 0 || stripos( $class, 'SiteOrigin_Widgets_' ) === 0 ) {
			$hidden = is_callable( array( 'SiteOrigin\Widgets\Audience', 'restricted' ) )
				? \SiteOrigin\Widgets\Audience::restricted( $values ) : self::contains( $values );
			if ( $hidden ) {
				return null;
			}
		}
		return $values;
	}
}
