<?php
namespace SiteOrigin\Panels;

/** Request-scoped delivery of generated styles, including layouts rendered by late theme hooks. */
trait LayoutStyles {
	private $printed   = array();
	private $sequence  = array();
	private $siteStack = array();
	public $inline_css = array();

	/** Float and grid layouts rendered on a single request have one stylesheet and sidebar context. */
	protected function shareOutput( Renderer $owner ) {
		$this->inline_css =& $owner->inline_css;
		$this->printed    =& $owner->printed;
		$this->sequence   =& $owner->sequence;
		$this->siteStack  =& $owner->siteStack;
		$this->area       =& $owner->area;
		$this->preview    =& $owner->preview;
		$this->container  =& $owner->container;
	}

	/** Other sites in a network can have the same layout IDs and different CSS. */
	public function switchSite( $next, $previous, $context ) {
		if ( (int) $next === (int) $previous ) {
			return;
		}
		if ( $context === 'restore' && $this->siteStack ) {
			list( $this->inline_css, $this->printed, $this->sequence, $this->area, $this->preview, $this->container ) = array_pop( $this->siteStack );
			return;
		}
		if ( $context === 'switch' ) {
			$this->siteStack[] = array( $this->inline_css, $this->printed, $this->sequence, $this->area, $this->preview, $this->container );
		}
		$this->inline_css = array();
		$this->printed    = array();
		$this->sequence   = array();
		$this->area       = 0;
		$this->preview    = false;
		$this->container  = array();
	}

	public function enqueue_styles() {
		if ( ! wp_style_is( 'siteorigin-panels-front', 'registered' ) ) {
			wp_register_style( 'siteorigin-panels-front', $this->front_css_url(), array(), Editor::version( 'front.css' ) );
		}
	}

	public function enqueueAssets() {
		$this->enqueue_styles();
		wp_enqueue_style( 'siteorigin-panels-front' );
	}

	/** Return true only when the caller is the last chance to deliver this sheet. */
	public function add_inline_css( $post_id, $css ) {
		if ( ! is_string( $css ) || $css === '' || strpos( $css, '<' ) !== false ) {
			return false;
		}
		$id = $this->canonicalize_layout_id( $post_id );
		if ( ! isset( $this->inline_css[ $id ] ) && ( $this->printed[ $id ] ?? null ) === $css ) {
			// A head pass can print the rules before a late widget or block
			// first asks for the measurement script. Schedule just its assets.
			if ( ! did_action( 'wp_footer' ) || ! self::lateAssetsPending() ) {
				return false;
			}
		} else {
			$this->inline_css[ $id ] = $css;
		}
		if ( doing_action( 'wp_footer' ) ) {
			$priority = $GLOBALS['wp_filter']['wp_footer']->current_priority();
			if ( $priority === PHP_INT_MAX ) {
				return true;
			}
			add_action( 'wp_footer', array( $this, 'print_inline_css' ), $priority + 1 );
			return false;
		}
		return did_action( 'wp_footer' ) > 0;
	}

	private static function lateAssetsPending(): bool {
		$handle = 'siteorigin-panels-front';
		return did_action( 'wp_print_footer_scripts' ) && (
			( ! wp_style_is( $handle, 'done' ) && wp_style_is( $handle, 'enqueued' ) ) ||
			( ! wp_script_is( $handle, 'done' ) && wp_script_is( $handle, 'enqueued' ) )
		);
	}

	/** Raw CSS is useful in editor frames and AJAX responses. Reading it leaves the queue intact. */
	public function pending_css(): string {
		return $this->rawCss( $this->inline_css );
	}

	private function rawCss( array $queue ): string {
		$text = '';
		foreach ( $queue as $id => $styles ) {
			$text .= '/* Layout ' . $this->canonicalize_layout_id( $id ) . ' */ ' . $styles;
		}
		if ( ! $text ) {
			return '';
		}
		$css = apply_filters( 'siteorigin_panels_inline_styles', $text );
		return is_string( $css ) && strpos( $css, '<' ) === false ? $css : '';
	}

	private function takeStyles( string $location, bool $capture, $layout = null ): string {
		$batch            = $layout === null ? $this->inline_css : array_intersect_key( $this->inline_css, array( $layout => true ) );
		$this->inline_css = array_diff_key( $this->inline_css, $batch );
		$css              = $this->rawCss( $batch );
		if ( $css === '' && ( $location !== 'footer' || ! self::lateAssetsPending() ) ) {
			return '';
		}
		$assets = '';
		if ( $location === 'footer' && did_action( 'wp_print_footer_scripts' ) ) {
			// A returned string can be discarded. Only a real print can consume a global asset.
			$assets = Html::capture(
				static function () use ( $capture ) {
					$handle = 'siteorigin-panels-front';
					if ( ! wp_style_is( $handle, 'done' ) ) {
						if ( $capture ) {
							wp_styles()->do_item( $handle );
						} else {
							wp_print_styles( $handle );
						}
					}
					if ( function_exists( 'wp_script_is' ) && wp_script_is( $handle, 'enqueued' ) && ! wp_script_is( $handle, 'done' ) ) {
						if ( $capture ) {
							wp_scripts()->do_item( $handle, 1 );
						} else {
							wp_scripts()->do_items( array( $handle ), 1 );
						}
					}
				}
			);
		}
		if ( $css === '' ) {
			return $assets;
		}
		$number                      = ( $this->sequence[ $location ] ?? 0 ) + 1;
		$this->sequence[ $location ] = $number;
		$id                          = 'siteorigin-panels-layouts-' . $location . ( $number > 1 ? '-' . $number : '' );
		$markup                      = '<style media="all" id="' . esc_attr( $id ) . '">' . $css . '</style>';
		if ( ! $capture ) {
			$this->printed = $batch + $this->printed;
		}
		return $assets . $markup;
	}

	/** The public API returns complete HTML when requested and drains the queue. */
	public function print_inline_css( $return_css = false ) {
		$hook = (string) current_filter();
		if ( $hook === 'wp_head' && in_array( siteorigin_panels_setting( 'output-css-header' ), array( 'footer', 'never' ), true ) ) {
			return '';
		}
		$label = array(
			'wp_head'   => 'head',
			'wp_footer' => 'footer',
		)[ $hook ] ?? Layout::identifier( $hook );
		$html  = $this->takeStyles( $label, (bool) $return_css );
		if ( $return_css ) {
			return $html;
		}
		echo $html;
		return '';
	}
}
