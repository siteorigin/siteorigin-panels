<?php
namespace SiteOrigin\Panels;

/**
 * A complete WordPress export can have historical keys and no existing post.
 * Only the importer can create this per-insert context. It supplies ordering,
 * never trusted widget settings. Ordinary edits still need a saved source.
 */
final class LayoutImport {
	const BACKUP = '_so_panels_import_source';
	const FIELD  = '_so_panels_wxr';
	const ACTION = 'so_panels_import_download';

	private $source;
	private $post;
	private $site;
	private $restricted;
	private $issues   = array();
	private $ranges   = array();
	private $index    = 0;
	private $document = false;

	public static function register() {
		add_action( 'import_start', array( ImportedMedia::class, 'register' ) );
		add_filter( 'wp_import_post_data_processed', array( self::class, 'start' ), 99, 2 );
		add_action( 'wp_import_insert_post', array( self::class, 'finish' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	private function __construct( int $post, string $source, bool $restricted ) {
		$this->source     = $source;
		$this->post       = $post;
		$this->site       = get_current_blog_id();
		$this->restricted = $restricted;
	}

	/** Never generate a public copy while waiting for import_post_meta. */
	private static function withheld( $metadata ): bool {
		foreach ( (array) $metadata as $entry ) {
			if ( ! is_array( $entry ) || 'siteorigin_premium_meta' !== ( $entry['key'] ?? null ) ) {
				continue;
			}
			$value = $entry['value'] ?? null;
			if ( is_string( $value ) && is_serialized( $value ) ) {
				// The export holds database values. Only inspect plain settings.
				$value = @unserialize( trim( $value ), array( 'allowed_classes' => false ) );
			}
			if ( $value === null || $value === '' ) {
				continue;
			}
			if ( ! is_array( $value ) || ( ! empty( $value['toggle_visibility'] ) && ! is_array( $value['toggle_visibility'] ) ) ||
				Audience::documentSettings( $value ) ) {
				return true;
			}
		}
		return false;
	}

	public function restricted(): bool {
		return $this->restricted;
	}

	/** Core can supply an inferred closing delimiter during HTML filtering. */
	public function inspect() {
		$this->ranges = iterator_to_array( BlockSpans::ranges( $this->source ) );
		$this->index  = 0;
	}

	/** A blank Layout is valid. A saved copy without its settings needs review. */
	public function missingSettings( array $node ): bool {
		$range = $this->ranges[ $this->index++ ] ?? null;
		if ( ! $range ) {
			throw new \InvalidArgumentException( __( 'Unable to identify all Layout blocks. The original page was kept.', 'siteorigin-panels' ) );
		}
		if ( isset( $node['attrs']['panelsData'] ) && array() !== $node['attrs']['panelsData'] ) {
			return false;
		}
		list( $at, $size, $close ) = $range;
		$start                     = $at + $size;
		if ( null !== $close && $close > $start && strspn( $this->source, " \t\n\r", $start, $close - $start ) !== $close - $start ) {
			return true;
		}
		$header = substr( $this->source, $at, $size );
		$first  = strpos( $header, '{' );
		if ( false === $first ) {
			return false;
		}
		$attrs = json_decode( substr( $header, $first, strrpos( $header, '}' ) - $first + 1 ), true );
		if ( ! is_array( $attrs ) || ( isset( $attrs['panelsData'] ) && array() !== $attrs['panelsData'] ) ) {
			return true;
		}
		foreach ( array( 'contentPreview', 'soFallback' ) as $key ) {
			if ( isset( $attrs[ $key ] ) && ( ! is_string( $attrs[ $key ] ) || '' !== trim( $attrs[ $key ] ) ) ) {
				return true;
			}
		}
		return false;
	}

	public function complete() {
		if ( ! $this->ranges || $this->index !== count( $this->ranges ) ) {
			throw new \InvalidArgumentException( __( 'Unable to identify all Layout blocks. The original page was kept.', 'siteorigin-panels' ) );
		}
	}

	public function retainDocument( string $reason ) {
		$this->document = true;
		$this->issues[] = $reason;
	}

	public static function start( $fields, $item = array() ) {
		$source = $fields['post_content'] ?? null;
		$id     = (int) ( $fields['import_id'] ?? 0 );
		if ( $id > 0 && empty( $fields['ID'] ) && is_string( $source ) && Sources::hasLayout( $source ) ) {
			$fields[ self::FIELD ] = new self( $id, $source, self::withheld( $item['postmeta'] ?? array() ) );
		}
		return $fields;
	}

	public static function context( $fields, string $body ) {
		$entry = $fields[ self::FIELD ] ?? null;
		if ( $entry instanceof self && $entry->source === $body && empty( $fields['ID'] ) &&
			(int) ( $fields['import_id'] ?? 0 ) === $entry->post && $entry->site === get_current_blog_id() ) {
			return $entry;
		}
		return null;
	}

	/** A damaged node must neither execute nor erase the rest of the page. */
	public function retain( string $reason ): array {
		$this->issues[] = $reason;
		return Blocks::block( Layout::emptyLayout(), array(), true );
	}

	public function needsReview(): bool {
		return ! empty( $this->issues );
	}

	public static function finish( $post, $old, $fields ) {
		$entry = $fields[ self::FIELD ] ?? null;
		if ( ! $entry instanceof self || (int) $old !== $entry->post || $entry->site !== get_current_blog_id() ||
			is_wp_error( $post ) || ! $post || ! $entry->needsReview() ) {
			return;
		}
		$record = array(
			'content' => $entry->source,
			'issues'  => $entry->issues,
		);
		if ( $entry->document ) {
			$record['document'] = true;
		}
		$saved   = add_post_meta( $post, self::BACKUP, wp_slash( $record ), true );
		$message = $saved
			? __( 'The imported layout needs repair. The original content is available from the draft editor.', 'siteorigin-panels' )
			: __( 'The imported layout needs repair. Keep the original WordPress export. The backup could not be saved.', 'siteorigin-panels' );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::warning( '#' . (int) $post . ' ' . $message );
		} else {
			Admin::notice( $message );
		}
	}

	private static function record( int $id ) {
		if ( $id <= 0 || ! current_user_can( 'import' ) || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		$data = get_post_meta( $id, self::BACKUP, true );
		return is_array( $data ) && is_string( $data['content'] ?? null ) && ! empty( $data['issues'] ) ? $data : null;
	}

	public static function notice() {
		global $pagenow;
		if ( $pagenow !== 'post.php' ) {
			return;
		}
		$id     = (int) get_the_ID();
		$record = self::record( $id );
		if ( ! $record ) {
			return;
		}
		$url     = add_query_arg(
			array(
				'action'   => self::ACTION,
				'post'     => $id,
				'_wpnonce' => wp_create_nonce( self::ACTION . $id ),
			),
			admin_url( 'admin-post.php' )
		);
		$message = ! empty( $record['document'] )
			? __( 'WordPress could not separate the Layout blocks in this import. Download the original content or use your WordPress export to rebuild the draft before publishing.', 'siteorigin-panels' )
			: __( 'WordPress imported this document with incomplete SiteOrigin layouts. Review the empty Layout blocks before publishing.', 'siteorigin-panels' );
		$label   = __( 'Download the original block content', 'siteorigin-panels' );
		if ( Editor::isBlock() ) {
			// The block editor hides the normal admin notice area.
			$notice = wp_json_encode(
				array(
					'warning',
					$message,
					array(
						'id'      => 'siteorigin-import-review',
						'actions' => array(
							array(
								'label' => $label,
								'url'   => $url,
							),
						),
					),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			);
			if ( $notice && wp_add_inline_script( 'wp-edit-post', 'wp.domReady(function(){wp.data.dispatch("core/notices").createNotice(...' . $notice . ');});' ) ) {
				return;
			}
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html( $message ), ' <a href="', esc_url( $url ), '">', esc_html( $label );
		echo '</a></p></div>';
	}

	public static function download() {
		$id = absint( $_GET['post'] ?? 0 );
		check_admin_referer( self::ACTION . $id );
		$record = self::record( $id );
		if ( ! $record ) {
			wp_die( esc_html__( 'The original document is unavailable.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="siteorigin-import-' . (int) $id . '.txt"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Original bytes of a plain text download.
		echo $record['content'];
		exit;
	}
}
