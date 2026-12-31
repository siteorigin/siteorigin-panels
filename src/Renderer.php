<?php
namespace SiteOrigin\Panels;

/**
 * Render against the WordPress widget registry. The renderer does not mutate the
 * saved layout or share widget state between instances, posts or nested layouts.
 */
class Renderer {
	use LayoutStyles;

	private static $depth = 0;
	private static $site  = null;
	private $area         = 0;
	private $preview      = false;
	private $defaultTitle;
	private $stylePair;
	public $container = array();

	public function __construct() {
		// Both layout engines share one sidebar depth counter.
		if ( ! $this instanceof LegacyRenderer ) {
			add_action( 'dynamic_sidebar_before', array( $this, 'enter_widget_area' ), 10, 0 );
			add_action( 'dynamic_sidebar_after', array( $this, 'leave_widget_area' ), 10, 0 );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ), 1 );
		}
	}

	public static function single() {
		static $renderers = array();
		$class            = static::class;
		if ( ! isset( $renderers[ $class ] ) ) {
			$renderers[ $class ] = new static();
		}
		return $renderers[ $class ];
	}

	public function canonicalize_layout_id( $id ) {
		if ( is_int( $id ) || ( is_string( $id ) && preg_match( '/^[a-z0-9_-]{1,200}\z/i', $id ) ) ) {
			return $id;
		}
		$text = is_string( $id ) ? $id : json_encode( $id );
		return 'gb_c' . substr( hash( 'sha256', gettype( $id ) . '|' . $text ), 0, 20 );
	}

	public function enter_widget_area() {
		++$this->area;
	}

	public function leave_widget_area() {
		$this->area = max( 0, $this->area - 1 );
	}

	public function get_panels_layout_data( $panels_data ) {
		$data = Layout::forDisplay( $panels_data );
		return $data ? Layout::tree( $data ) : array();
	}

	public function generate_css( $post_id, $panels_data = false, $layout_data = false ) {
		return $this->stylesheet( $post_id, $panels_data, $layout_data, null );
	}

	/**
	 * Only two queued copies can share work. A standalone API call always compiles.
	 *
	 * @internal
	 */
	public function queueStyles( $id, $data, $layout = false ) {
		$pair = get_class( $this ) === self::class && ! $this->preview && ! $this->area && ! is_admin() && ! Seo::indexing();
		$css  = $pair ? $this->stylesheet( $id, $data, $layout, $layout === false ) : $this->generate_css( $id, $data, $layout );
		return $this->add_inline_css( $id, $css );
	}

	private function stylesheet( $post_id, $panels_data, $layout_data, $header ) {
		// A caller may already have applied siteorigin_panels_data. Only
		// run that transform when fetching the source for this stylesheet.
		$prepared = is_array( $layout_data ) && $layout_data;
		if ( empty( $panels_data ) ) {
			$data = Layout::get( $post_id );
		} else {
			$data = $prepared && is_array( $panels_data ) ? $panels_data : Layout::forDisplay( $panels_data );
		}
		if ( ! $data ) {
			return '';
		}
		$rows = $prepared ? $layout_data : apply_filters( 'siteorigin_panels_layout_data', Layout::tree( $data ), $post_id );
		if ( ! is_array( $rows ) || ! $rows ) {
			return '';
		}
		$id    = $this->canonicalize_layout_id( $post_id );
		$theme = ThemeContainer::fromRows( $rows, $this->container, $id, $this->area > 0 );
		return CssMode::forLayout(
			$id,
			function () use ( $id, $data, $rows, $theme, $header ) {
				if ( $header !== null && ! $theme ) {
					if ( ! $this->stylePair ) {
						$this->stylePair = new StylePair();
					}
					return $this->stylePair->compile( $id, $data, $rows, $header );
				}
				return Grid::compile( $id, $data, $rows, $theme, $this instanceof LegacyRenderer );
			}
		);
	}

	protected function modify_row_cells( $cells, $row ) {
		return $cells;
	}

	public function render( $post_id = false, $enqueue_css = true, $panels_data = false, &$layout_data = array(), $is_preview = false ) {
		if ( self::$depth >= Layout::MAX_DEPTH ) {
			return '';
		}
		if ( in_array( $post_id, array( false, null, '', 0, '0' ), true ) ) {
			$shop = Shop::archiveId();
			if ( $shop && $panels_data === false && ! Shop::readablePage( $shop ) ) {
				return '';
			}
			$post_id = $shop ?: get_the_ID();
		}
		$previous  = $GLOBALS['siteorigin_panels_current_post'] ?? null;
		$site      = get_current_blog_id();
		$priorSite = self::$site;
		if ( $previous === $post_id && ( $priorSite === null || $priorSite === $site ) && apply_filters( 'siteorigin_panels_renderer_current_post_check', true ) ) {
			return '';
		}
		self::$site                                = $site;
		$oldPreview                                = $this->preview;
		$oldTitle                                  = $this->defaultTitle;
		$this->defaultTitle                        = array();
		$this->preview                             = $oldPreview || $is_preview;
		$GLOBALS['siteorigin_panels_current_post'] = $post_id;
		++self::$depth;
		$ownIds = false;
		try {
			if ( is_numeric( $post_id ) && ( ! $this->preview || Seo::indexing() ) && ! DocumentAccess::layout( (int) $post_id ) ) {
				return '';
			}
			$data = Layout::get( $post_id, $panels_data );
			if ( ! $data || ! $data['grids'] ) {
				return '';
			}
			$id     = $this->canonicalize_layout_id( $post_id );
			$ownIds = BlockStyles::beginLayout( $id );
			do_action( 'siteorigin_panels_ai_layout_loaded', $data, $post_id );
			if ( empty( $layout_data ) ) {
				$layout_data = apply_filters( 'siteorigin_panels_layout_data', Layout::tree( $data ), $post_id );
			}
			if ( ! is_array( $layout_data ) || ! $layout_data ) {
				return '';
			}
			return CssMode::forLayout(
				$id,
				function () use ( $id, $post_id, $data, $layout_data, $enqueue_css ) {
					return $this->outputLayout( $id, $post_id, $data, $layout_data, $enqueue_css );
				}
			);
		} finally {
			if ( $ownIds ) {
				BlockStyles::close( null );
			}
			--self::$depth;
			self::$site                                = $priorSite;
			$this->preview                             = $oldPreview;
			$this->defaultTitle                        = $oldTitle;
			$GLOBALS['siteorigin_panels_current_post'] = $previous;
		}
	}

	private function outputLayout( $id, $post_id, array $data, array $layout_data, $enqueue_css ) {
		MediaCache::prime( $layout_data );
		$theme   = ThemeContainer::fromRows( $layout_data, $this->container, $id, $this->area > 0 );
		$classes = $theme ? array( 'panel-layout', 'so-panels-css-width' ) : array( 'panel-layout' );
		$classes = apply_filters( 'siteorigin_panels_layout_classes', $classes, $post_id, $data );
		if ( is_rtl() ) {
			$classes   = (array) $classes;
			$classes[] = 'panel-is-rtl';
		}
		$attrs = array(
			'id'    => 'pl-' . $id,
			'class' => Html::tokens( $classes ),
		);
		if ( CssMode::current() === 'legacy' ) {
			// Float rows keep Classic media sizing without opting into flex rows.
			$attrs['data-so-layout'] = $this instanceof LegacyRenderer ? 'classic-float' : 'classic';
		}
		if ( $this->area > 0 ) {
			$attrs['data-so-widget-area'] = '1';
		}
		$attrs = apply_filters( 'siteorigin_panels_layout_attributes', $attrs, $post_id, $data );

		$html = Html::capture(
			function () use ( $attrs, $layout_data, $id, $data, $theme ) {
				echo Html::div( $attrs );
				echo apply_filters( 'siteorigin_panels_before_content', '', $data, $id );
				$remaining = count( $layout_data );
				foreach ( $layout_data as $index => $row ) {
					--$remaining;
					if ( ! is_array( $row ) || ( Audience::conditional( $row['style'] ?? null ) && $this->publicOnly() ) ) {
						continue;
					}
					if ( apply_filters( 'siteorigin_panels_output_row', true, $row, $index, $data, $id ) ) {
						$this->row( $row, $index, $id, $data, $theme, $remaining === 0 );
					}
				}
				echo apply_filters( 'siteorigin_panels_after_content', '', $data, $id );
				echo '</div>';
				do_action( 'siteorigin_panels_after_render', $data, $id );
			}
		);

		if ( $enqueue_css ) {
			$this->enqueueAssets();
			if ( $this->queueStyles( $id, $data, $layout_data ) ) {
				$html = $this->takeStyles( 'footer', true, $id ) . $html;
			}
		}
		return apply_filters( 'siteorigin_panels_render', WidgetShortcode::rendered( $html ), $post_id, $GLOBALS['post'] ?? null );
	}

	private function publicOnly(): bool {
		return Seo::indexing() || ( ! $this->preview && ! Audience::provider() );
	}

	private function row( array $row, $index, $id, array $data, $theme, $last ) {
		$key     = $id . '-' . Layout::identifier( $index );
		$style   = (array) ( $row['style'] ?? array() );
		$wrapper = Styles::wrapper( 'row', $style, $key );
		$classes = array( 'panel-grid', $wrapper ? 'panel-has-style' : 'panel-no-style' );
		if ( $this instanceof LegacyRenderer ) {
			$classes[] = 'panel-legacy-grid';
		}
		$allEmpty = ! array_filter( array_column( $row['cells'] ?? array(), 'widgets' ) );
		if ( $allEmpty && siteorigin_panels_setting( 'display-empty-rows-with-background' ) &&
			( ! empty( $style['background'] ) || ! empty( $style['background_image_attachment'] ) ) ) {
			$classes[] = 'panel-empty-row-has-background';
		}
		if ( Styles::has_overlay( $row ) ) {
			$classes[] = 'panel-has-overlay';
		}
		$attrs = array(
			'id'          => 'pg-' . $key,
			'data-so-row' => $index,
			'class'       => Html::tokens( apply_filters( 'siteorigin_panels_row_classes', $classes, $row ) ),
		);
		if ( siteorigin_panels_setting( 'inline-styles' ) ) {
			$margin = Styles::rowMargin( $row, $index, $data, $id, $last );
			if ( $margin !== '' ) {
				$attrs['style'] = 'margin-bottom:' . $margin;
			}
		}
		$attrs = apply_filters( 'siteorigin_panels_row_attributes', $attrs, $row );
		echo apply_filters( 'siteorigin_panels_before_row', '', $row, $attrs );
		echo Html::div( $attrs ), $wrapper;
		$inner = $theme && ( $style['row_stretch'] ?? '' ) === 'full';
		if ( $inner ) {
			echo '<div class="so-panels-full-wrapper">';
		}
		echo apply_filters( 'siteorigin_panels_inside_row_before', '', $row );
		$cells       = $this->modify_row_cells( $row['cells'] ?? array(), $row );
		$beforeEmpty = count( $cells ) - 2;
		foreach ( $cells as $column => $cell ) {
			if ( ! is_array( $cell ) || ( Audience::conditional( $cell['style'] ?? null ) && ( $this->publicOnly() ||
				( ! $this->preview && ! apply_filters( 'siteorigin_premium_block_visible', true, $cell['style'], array() ) ) ) ) ) {
				continue;
			}
			if ( empty( $cell['style']['class'] ) && ! empty( $style['cell_class'] ) ) {
				$cell['style']['class'] = $style['cell_class'];
			}
			$this->cell( $cell, $index, $column, $id, $data, $column === $beforeEmpty && empty( $cells[ $beforeEmpty + 1 ]['widgets'] ) );
		}
		echo apply_filters( 'siteorigin_panels_inside_row_after', '', $row );
		if ( $inner ) {
			echo '</div>';
		}
		echo $wrapper ? '</div></div>' : '</div>';
		echo apply_filters( 'siteorigin_panels_after_row', '', $row, $attrs );
	}

	private function cell( array $cell, $row, $column, $id, array $data, bool $mobileLast ) {
		$key     = $id . '-' . Layout::identifier( $row ) . '-' . Layout::identifier( $column );
		$classes = array( 'panel-grid-cell' );
		if ( empty( $cell['widgets'] ) ) {
			$classes[] = 'panel-grid-cell-empty';
		}
		if ( $mobileLast ) {
			$classes[] = 'panel-grid-cell-mobile-last';
		}
		if ( Styles::has_overlay( $cell ) ) {
			$classes[] = 'panel-has-overlay';
		}
		$classes = apply_filters( 'siteorigin_panels_cell_classes', $classes, $cell );
		$classes = apply_filters( 'siteorigin_panels_row_cell_classes', $classes, $data, $cell );
		$attrs   = array(
			'id'           => 'pgc-' . $key,
			'class'        => Html::tokens( $classes ),
			'data-so-cell' => $column,
		);
		$attrs   = apply_filters( 'siteorigin_panels_cell_attributes', $attrs, $cell );
		$attrs   = apply_filters( 'siteorigin_panels_row_cell_attributes', $attrs, $data, $cell );
		$wrapper = Styles::wrapper( 'cell', (array) ( $cell['style'] ?? array() ), $key );
		echo apply_filters( 'siteorigin_panels_before_cell', '', $cell, $attrs );
		echo Html::div( $attrs ), $wrapper;
		echo apply_filters( 'siteorigin_panels_inside_cell_before', '', $cell );
		$widgets = (array) ( $cell['widgets'] ?? array() );
		$count   = count( $widgets );
		$offset  = 0;
		foreach ( $widgets as $index => $widget ) {
			$first = $offset++ === 0;
			if ( ! is_array( $widget ) || ( Audience::conditional( $widget['panels_info']['style'] ?? null ) && $this->publicOnly() ) ||
				! apply_filters( 'siteorigin_panels_output_widget', true, $widget, $row, $column, $index, $data, $id ) ) {
				continue;
			}
			$position = Layout::info( $widget );
			$decor    = Styles::wrapper( 'widget', (array) ( $position['style'] ?? array() ), $key . '-' . Layout::identifier( $index ) );
			$this->the_widget( $position, $widget, $row, $column, $index, $first, $offset === $count, $id, $decor );
		}
		echo apply_filters( 'siteorigin_panels_inside_cell_after', '', $cell );
		echo $wrapper ? '</div></div>' : '</div>';
		echo apply_filters( 'siteorigin_panels_after_cell', '', $cell, $attrs );
	}

	/** Unknown KSES filters may change the title policy between adjacent widgets. */
	private static function standardTitlePolicy(): bool {
		global $wp_filter, $allowedposttags;
		if ( isset( $wp_filter['all'] ) || ( $allowedposttags['h3']['class'] ?? null ) !== true ) {
			return false;
		}
		foreach ( array(
			'pre_kses'                    => array( 'wp_pre_kses_less_than', 'wp_pre_kses_block_attributes' ),
			'wp_kses_allowed_html'        => array( '_wp_kses_allow_note_mention_span' ),
			'wp_kses_force_legacy_parser' => array( '__return_false', '__return_true' ),
		) as $hook => $core ) {
			foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! in_array( $callback['function'] ?? null, $core, true ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	private function titleParts(): array {
		$source = (string) siteorigin_panels_setting( 'title-html' );
		// Reuse only the built-in literal that WordPress already accepted unchanged
		// for this layout. Custom markup and standalone widgets always go through KSES.
		$standard = $source === Settings::TITLE_HTML && $this->defaultTitle !== null &&
			self::$site === get_current_blog_id() && self::standardTitlePolicy();
		if ( $standard && $this->defaultTitle ) {
			return $this->defaultTitle;
		}
		$clean = wp_kses_post( $source );
		$parts = explode( '{{title}}', $clean, 2 );
		if ( $standard && $clean === $source ) {
			$this->defaultTitle = $parts;
		}
		return $parts;
	}

	public function the_widget( $widget_info, $instance, $grid_index, $cell_index, $widget_index, $is_first, $is_last, $post_id = false, $style_wrapper = '' ) {
		// Direct callers can supply the position separately. Render hooks,
		// including Premium's video background, expect it in both arguments.
		$instance                = (array) $instance;
		$instance['panels_info'] = (array) $widget_info;
		$class                   = Layout::widgetClass( $widget_info['class'] ?? '' );
		// A widget may evaluate shortcodes before Excerpts::more sees the
		// rendered layout. Separate the two halves while the marker is intact.
		if ( ! $this->preview ) {
			foreach ( array( 'text', 'content' ) as $field ) {
				if ( is_string( $instance[ $field ] ?? null ) && false !== strpos( $instance[ $field ], '<!--more' ) ) {
					$instance[ $field ] = VisibilityShortcodes::read( $instance[ $field ], Seo::indexing() );
				}
			}
		}
		if ( $this->publicOnly() ) {
			$instance = Audience::widget( $class, $instance );
			if ( $instance === null || Audience::conditional( $widget_info['style'] ?? null ) ) {
				return;
			}
		}
		$object   = Widgets::resolve( $class, $instance, $class );
		$instance = apply_filters( 'siteorigin_panels_widget_instance', $instance, $object, $class );
		if ( ! is_array( $instance ) ) {
			return;
		}
		$position = implode( '-', array_map( array( Layout::class, 'identifier' ), array( $grid_index, $cell_index, $widget_index ) ) );
		$key      = 'panel-' . $this->canonicalize_layout_id( $post_id === false ? Plugin::single()->get_post_id() : $post_id ) . '-' . $position;
		$classes  = array( 'so-panel' );
		if ( siteorigin_panels_setting( 'add-widget-class' ) ) {
			$classes[] = 'widget';
		}
		if ( $object ) {
			$classes[] = 'widget_' . $object->id_base;
			$classes[] = $object->widget_options['classname'] ?? '';
		}
		if ( $is_first ) {
			$classes[] = 'panel-first-child';
		}
		if ( $is_last ) {
			$classes[] = 'panel-last-child';
		}
		if ( Styles::has_overlay( $widget_info ) ) {
			$classes[] = 'panel-has-overlay';
		}
		$classes    = apply_filters( 'siteorigin_panels_widget_classes', $classes, $class, $instance, $widget_info );
		$attributes = array(
			'id'         => $key,
			'class'      => Html::tokens( $classes ),
			'data-index' => $widget_info['widget_index'] ?? $widget_info['id'] ?? $widget_index,
		);
		if ( siteorigin_panels_setting( 'inline-styles' ) ) {
			$margin  = Styles::length( $widget_info['style']['margin'] ?? null );
			$classic = CssMode::current() === 'legacy';
			if ( $margin !== '' && ( ! $classic || $margin !== '0' ) ) {
				$attributes['style'] = 'margin:' . $margin;
			} elseif ( ! $is_last ) {
				$gap   = Styles::length( siteorigin_panels_setting( 'margin-bottom' ), '30px' );
				$space = Styles::length( apply_filters( 'siteorigin_panels_css_cell_margin_bottom', $gap, false, false, array(), $post_id ) );
				if ( $space !== '' && ( ! $classic || ( '0px' !== $space && '0' !== $space ) ) ) {
					$attributes['style'] = 'margin-bottom:' . ( $classic ? $space : 'var(--so-widget-gap,' . $space . ')' );
				}
			}
		}
		$attributes             = apply_filters( 'siteorigin_panels_widget_attributes', $attributes, $widget_info );
		$parts                  = $this->titleParts();
		$args                   = apply_filters(
			'siteorigin_panels_widget_args',
			array(
				'widget_id'     => 'widget-' . $position,
				'before_widget' => Html::div( $attributes ),
				'after_widget'  => '</div>',
				'before_title'  => count( $parts ) === 2 ? $parts[0] : '<h3 class="widget-title">',
				'after_title'   => $parts[1] ?? '</h3>',
			)
		);
		$args['before_widget'] .= $style_wrapper . apply_filters( 'siteorigin_panels_inside_widget_before', '', $widget_info );
		$args['after_widget']   = apply_filters( 'siteorigin_panels_inside_widget_after', '', $widget_info ) . ( $style_wrapper ? '</div>' : '' ) . $args['after_widget'];
		if ( $class === NestedPlacement::class ) {
			// A parked child occupies the old slot. It's not a missing plugin.
			echo $args['before_widget'], $args['after_widget'];
			return;
		}
		$replacement = apply_filters( 'siteorigin_panels_the_widget_html', '', $object, $args, $instance );
		if ( is_string( $replacement ) && $replacement !== '' ) {
			echo $args['before_widget'], $replacement, $args['after_widget'];
		} elseif ( $object ) {
			// Keep a secondary query or a form widget from changing the outer loop.
			echo Html::capture(
				function () use ( $object, $args, $instance ) {
					Widgets::isolated(
						$object,
						static function () use ( $object, $args, $instance ) {
							Compatibility::display( $object, $args, $instance );
						}
					);
				}
			);
		} else {
			$fallback = $args['before_widget'] . Portable::widget( $class, $instance ) . $args['after_widget'];
			echo apply_filters( 'siteorigin_panels_missing_widget', $fallback, $class, $args, $instance );
		}
	}

	public function front_css_url() {
		return siteorigin_panels_url( 'assets/front.css' );
	}

	public function sanitize_attribute_key( $attr = null ) {
		return Html::key( $attr );
	}
}
