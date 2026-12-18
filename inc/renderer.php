<?php

class SiteOrigin_Panels_Renderer {
	private $inline_css;
	private $footer_css_count = 0;
	private $printed_footer_css = array();
	private $container;
	private $side = array( 'top', 'right', 'bottom', 'left' );

	/**
	 * How many widget areas are printing now. See enter_widget_area().
	 *
	 * @var int
	 */
	private $widget_area_depth = 0;

	/**
	 * Whether a layout's CSS has added the CSS container breaker's override.
	 *
	 * @var bool
	 */
	private $container_override_added = false;

	/**
	 * The container breaker rules in the CSS render() queued for each layout, by layout ID:
	 * 'override' when it has the container override, 'rows' when it has only the row rules.
	 *
	 * @var array
	 */
	private $container_css = array();

	/**
	 * The container breaker rules in the CSS generate_css() returned last: 'override', 'rows'
	 * or null. render() records them for the layout when it queues that CSS.
	 *
	 * @var string|null
	 */
	private $generated_container_css = null;

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ), 1 );
		add_action( 'dynamic_sidebar_before', array( $this, 'enter_widget_area' ) );
		add_action( 'dynamic_sidebar_after', array( $this, 'leave_widget_area' ) );
		$this->inline_css = null;
	}

	/**
	 * A widget area starts printing. A layout in a widget area may use the CSS container
	 * breaker's override on every page type, so the renderer tracks when one is printing.
	 */
	public function enter_widget_area() {
		++$this->widget_area_depth;
	}

	/**
	 * A widget area has finished printing.
	 */
	public function leave_widget_area() {
		$this->widget_area_depth = max( 0, $this->widget_area_depth - 1 );
	}

	/**
	 * Canonicalise the layout render identifier before it is concatenated into
	 * HTML ids and CSS selectors.
	 *
	 * The identifier (the first argument to render()/generate_css()) is a post ID
	 * for classic layouts, or a Layout Block's builder_id — which a Contributor
	 * can set to arbitrary text. It is concatenated raw into `#pl-`/`#pg-`/`#pgc-`
	 * CSS selectors (inc/css-builder.php) and into element ids, so CSS-significant
	 * characters allow arbitrary CSS-rule injection into any page carrying a
	 * layout. Canonicalising here, at the single entry point every render/CSS path
	 * flows through, closes that without touching the many producers.
	 *
	 * Contract (see docs — grammar is the same one the block save-path already
	 * accepts):
	 * - A value already matching /^[A-Za-z0-9_-]+$/ within a sane length is
	 *   returned BYTE-IDENTICAL. Every real generated id (integer post id,
	 *   uniqid('gb'...), md5 fallback, 'w'+id, 'gbp'+uniqid) already matches, so
	 *   existing ids and the customer stylesheets / Live Editor selectors that
	 *   target them are unchanged. Leading digits are intentionally allowed: a
	 *   classic id like `42` is only ever used prefixed (`pl-42`), never as a bare
	 *   CSS ident start.
	 * - Anything else (unsafe character, empty, over-long, or non-scalar) becomes a
	 *   DETERMINISTIC token in the reserved `gb_c` namespace. `gb_c` cannot collide
	 *   with any generator's output: none emits an underscore in its token. It is
	 *   deterministic (not uniqid()) so output does not vary per render, and it is
	 *   itself in the safe grammar so re-applying is a no-op (idempotent).
	 *
	 * @param mixed $id The raw identifier.
	 * @return string A CSS/HTML-selector-safe identifier, never empty.
	 */
	public function canonicalize_layout_id( $id ) {
		if ( is_string( $id ) || is_int( $id ) ) {
			// A value already in the safe grammar is returned UNCHANGED (and, for
			// an int, keeps its int type) so every real id — integer post ids and
			// every generated builder_id, including any starting `gb_c` — is
			// byte-identical, and customer stylesheets / editor selectors that
			// target it keep working. Only genuinely unsafe values are rewritten.
			$s = (string) $id;
			if ( $s !== '' && strlen( $s ) <= 200 && preg_match( '/^[A-Za-z0-9_-]+$/', $s ) ) {
				return $id;
			}
			$seed = 'string|' . $s;
		} else {
			// Non-scalar: not a legitimate identifier. Distinguish supported values
			// by a stable, non-sensitive shape (type + JSON) rather than a single
			// constant token or serialize()-ing arbitrary objects. Plain
			// json_encode() (a PHP builtin) so this method stays dependency-free.
			$json = json_encode( $id );
			$seed = gettype( $id ) . '|' . ( is_string( $json ) ? $json : '' );
		}

		// Deterministic reserved-namespace token for unsafe input. `gb_c` is not the
		// output of any id generator (none emits an underscore in its token), so a
		// canonicalised unsafe value does not collide with a GENERATED id.
		//
		// Accepted tradeoff (not a preimage-resistant guarantee): because a safe
		// `gb_c…` value passes through unchanged, an author CAN construct a
		// collision within their OWN content — set one block's builder_id to a
		// genuinely unsafe value V and another block's to this function's token for
		// V — making those two blocks share a selector id on that author's own
		// page. This is a self-inflicted styling quirk, not a cross-content or
		// cross-user issue (colliding with a DIFFERENT author's id still needs a
		// sha256 preimage), so it is not rewritten: rewriting safe `gb_c…` values
		// would break legitimate ids for no security benefit.
		return 'gb_c' . substr( hash( 'sha256', $seed ), 0, 20 );
	}

	public static function single() {
		static $single;

		return empty( $single ) ? $single = new self() : $single;
	}

	/**
	 * Determine whether the current row contains no widgets.
	 *
	 * @param array $row The row data.
	 *
	 * @return bool
	 */
	private function is_empty_row( $row ) {
		if ( empty( $row['cells'] ) || ! is_array( $row['cells'] ) ) {
			return true;
		}

		foreach ( $row['cells'] as $cell ) {
			if ( ! empty( $cell['widgets'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Determine whether the current row has a background style set.
	 *
	 * @param array $row The row data.
	 *
	 * @return bool
	 */
	private function row_has_background( $row ) {
		if ( empty( $row['style'] ) || ! is_array( $row['style'] ) ) {
			return false;
		}

		return (
			! empty( $row['style']['background'] ) ||
			! empty( $row['style']['background_image_attachment'] ) ||
			! empty( $row['style']['background_image_attachment_fallback'] )
		);
	}

	/**
	 * Determine whether an empty row with a background should remain visible.
	 *
	 * @param array $row The row data.
	 *
	 * @return bool
	 */
	private function should_display_empty_background_row( $row ) {
		return (
			siteorigin_panels_setting( 'display-empty-rows-with-background' ) &&
			$this->is_empty_row( $row ) &&
			$this->row_has_background( $row )
		);
	}

	/**
	 * Add CSS that needs to go inline.
	 *
	 * @return bool True when no later wp_footer priority can print the CSS, so the caller must
	 *              return it with the layout.
	 */
	public function add_inline_css( $post_id, $css ) {
		// A layout that the footer already printed with this exact CSS, rendered again by a later
		// wp_footer callback, doesn't need its CSS again. Changed CSS is still printed, and so is
		// CSS that replaces a queued version, so the latest CSS for a layout always prints last.
		if (
			doing_action( 'wp_footer' ) &&
			! isset( $this->inline_css[ $post_id ] ) &&
			isset( $this->printed_footer_css[ $post_id ] ) &&
			$this->printed_footer_css[ $post_id ] === $css
		) {
			return false;
		}

		if ( is_null( $this->inline_css ) ) {
			// Initialize the inline CSS array and add actions to handle printing.
			$this->inline_css = array();
			$css_output_set = false;
			$output_css = siteorigin_panels_setting( 'output-css-header' );

			if ( is_admin() || SiteOrigin_Panels_Admin::is_block_editor() || $output_css == 'auto' ) {
				add_action( 'wp_head', array( $this, 'print_inline_css' ), 12 );
				add_action( 'wp_footer', array( $this, 'print_inline_css' ) );
				$css_output_set = true;
			}

			// The CSS can only be output in the header if the page is powered by the Classic Editor.
			// $post_id won't be a number if the current page is powered by the Block Editor.
			// CSS queued after the head prints, such as an archive's layouts, prints in the footer.
			// The head print empties the queue, so the footer prints only what the head missed.
			if ( ! $css_output_set && $output_css == 'header' && is_numeric( $post_id ) ) {
				add_action( 'wp_head', array( $this, 'print_inline_css' ), 12 );
				add_action( 'wp_footer', array( $this, 'print_inline_css' ) );
				$css_output_set = true;
			}

			if ( ! $css_output_set ) {
				add_action( 'wp_footer', array( $this, 'print_inline_css' ) );
			}
		}

		// A layout first rendered by a wp_footer callback comes after wp_head, and possibly
		// after the default wp_footer priority has run. Print its CSS at a priority still to come.
		$with_layout = false;
		if ( doing_action( 'wp_footer' ) && isset( $GLOBALS['wp_filter']['wp_footer'] ) ) {
			$priority = $GLOBALS['wp_filter']['wp_footer']->current_priority();

			if ( $priority === false || $priority < 10 ) {
				add_action( 'wp_footer', array( $this, 'print_inline_css' ), 10 );
			} elseif ( $priority < PHP_INT_MAX ) {
				add_action( 'wp_footer', array( $this, 'print_inline_css' ), $priority + 1 );
			} else {
				// No later priority exists, so the CSS is returned with the layout.
				$with_layout = true;
			}
		}

		$this->inline_css[ $post_id ] = $css;

		// Enqueue the front styles, if they haven't already been enqueued
		if ( ! wp_style_is( 'siteorigin-panels-front', 'enqueued' ) ) {
			wp_enqueue_style( 'siteorigin-panels-front' );
		}

		return $with_layout;
	}

	/**
	 * Generate the CSS for the page layout.
	 *
	 * @return string
	 */
	public function generate_css( $post_id, $panels_data = false, $layout_data = false ) {
		// Exit if we don't have panels data
		if ( empty( $panels_data ) ) {
			$panels_data = get_post_meta( $post_id, 'panels_data', true );
			$panels_data = apply_filters( 'siteorigin_panels_data', $panels_data, $post_id );

			if ( empty( $panels_data ) ) {
				return '';
			}
		}

		if ( empty( $layout_data ) ) {
			$layout_data = $this->get_panels_layout_data( $panels_data );
			$layout_data = apply_filters( 'siteorigin_panels_layout_data', $layout_data, $post_id );
		}

		if ( empty( $this->container ) ) {
			$this->container = SiteOrigin_Panels::container_settings();
		}

		// Get some of the default settings
		$settings = siteorigin_panels_setting();
		$panels_tablet_width = $settings['tablet-width'];
		$panels_mobile_width = $settings['mobile-width'];
		$panels_margin_bottom_last_row = $settings['margin-bottom-last-row'];

		// $post_id here is the RENDER IDENTIFIER (a builder_id string for Layout
		// Blocks), not necessarily a post ID. Canonicalise it before it is
		// concatenated into CSS selectors below (passed to the CSS builder as the
		// layout id). A no-op for safe ids; neutralises a CSS-injecting builder_id.
		// The data lookups and filters ABOVE deliberately used the original value;
		// this line changes the value only for an unsafe id, the case being fixed.
		$layout_id = $post_id;
		$post_id = $this->canonicalize_layout_id( $post_id );

		$css = new SiteOrigin_Panels_Css_Builder();

		// Does this layout have a stretched row? Each layout answers for itself.
		$stretched = false;

		$ci = 0;

		foreach ( $layout_data as $ri => $row ) {
			// Filter the bottom margin for this row with the arguments
			$panels_margin_bottom = apply_filters( 'siteorigin_panels_css_row_margin_bottom', $settings['margin-bottom'] . 'px', $row, $ri, $panels_data, $post_id );
			$panels_mobile_margin_bottom = apply_filters( 'siteorigin_panels_css_row_mobile_margin_bottom', $settings['row-mobile-margin-bottom'] . 'px', $row, $ri, $panels_data, $post_id );
			$display_empty_background_row = $this->should_display_empty_background_row( $row );

			if ( SiteOrigin_Panels_Styles::single()->has_overlay( $row ) ) {
				$css->add_row_css( $post_id, $ri, array(
					'.panel-has-style > .panel-row-style',
				), array(
					'position' => 'relative',
				) );

				// Prevent display issue with fixed backgrounds on iOS.
				if ( $row['style']['background_display'] === 'fixed' ) {
					$css->add_row_css( $post_id, $ri, array(
						'.panel-has-overlay > .panel-row-style > .panel-background-overlay',
					), array(
						'background-attachment' => 'scroll !important',
					), $panels_tablet_width );
				}
			}

			// A stretched row counts even when it has no cells: render_row() still prints its wrapper.
			if (
				! empty( $row['style']['row_stretch'] ) &&
				in_array( $row['style']['row_stretch'], array( 'full', 'full-width-stretch', 'full-stretched', 'full-stretched-padded' ) )
			) {
				$stretched = true;
			}

			if ( empty( $row['cells'] ) ) {
				continue;
			}

			// Let other themes and plugins change the gutter.
			$gutter = apply_filters( 'siteorigin_panels_css_row_gutter', $settings['margin-sides'] . 'px', $row, $ri, $panels_data );
			preg_match( '/([0-9\.,]+)(.*)/', $gutter, $gutter_parts );

			$cell_count = count( $row['cells'] );

			// If the CSS Container Breaker is enabled, and this row is using it,
			// we need to remove the cell widths on mobile.
			$css_container_cutoff = $this->container['css_override'] && isset( $row['style']['row_stretch'] ) && $row['style']['row_stretch'] == 'full' ? ':' . ( $panels_mobile_width + 1 ) : 1920;

			// Add the cell sizing
			foreach ( $row['cells'] as $ci => $cell ) {
				$weight = apply_filters( 'siteorigin_panels_css_cell_weight', $cell['weight'], $row, $ri, $cell, $ci - 1, $panels_data, $post_id );
				$rounded_width = round( $weight * 100, 4 ) . '%';
				$calc_width = 'calc(' . $rounded_width . ' - ( ' . ( 1 - $weight ) . ' * ' . $gutter . ' ) )';

				// Add the width and ensure we have correct formatting for CSS.
				$css->add_cell_css( $post_id, $ri, $ci, '', array(
					'width' => array(
						// For some locales PHP uses ',' for decimal separation.
						// This seems to happen when a plugin calls `setlocale(LC_ALL, 'de_DE');` or `setlocale(LC_NUMERIC, 'de_DE');`
						// This should prevent issues with column sizes in these cases.
						str_replace( ',', '.', $rounded_width ),
						str_replace( ',', '.', (int) $gutter ? $calc_width : '' ), // Exclude if there's a zero gutter
					),
				), $css_container_cutoff );

				if ( SiteOrigin_Panels_Styles::single()->has_overlay( $cell ) ) {
					$css->add_cell_css( $post_id, $ri, $ci, '', array(
						'position' => 'relative',
					) );

						// Prevent display issue with fixed backgrounds on iOS.
					if ( $cell['style']['background_display'] === 'fixed' ) {
						$css->add_cell_css( $post_id, $ri, $ci, array(
							'.panel-has-overlay > .panel-cell-style > .panel-background-overlay',
						), array(
							'background-attachment' => 'scroll !important',
						), $panels_tablet_width );
					}
				}

				// Add in any widget specific CSS
				foreach ( $cell['widgets'] as $wi => $widget ) {
					$widget_style_data = ! empty( $widget['panels_info']['style'] ) ? $widget['panels_info']['style'] : array();
					$widget_css = apply_filters(
						'siteorigin_panels_css_widget_css',
						array(),
						$widget_style_data,
						$row,
						$ri,
						$cell,
						$ci - 1,
						$widget,
						$wi,
						$panels_data,
						$post_id
					);

					$css->add_widget_css(
						$post_id,
						$ri,
						$ci,
						$wi,
						'',
						$widget_css,
						1920,
						true
					);

					$panels_tablet_widget_tablet_margin = apply_filters(
						'siteorigin_panels_css_tablet_mobile_margin',
						! empty( $widget['panels_info']['style']['tablet_margin'] ) ? $widget['panels_info']['style']['tablet_margin'] : false,
						$widget,
						$wi,
						$panels_data,
						$post_id
					);

					if ( ! empty( $panels_tablet_widget_tablet_margin ) ) {
						$css->add_widget_css(
							$post_id,
							$ri,
							$ci,
							$wi,
							'',
							array(
								'margin' => $panels_tablet_widget_tablet_margin . ( siteorigin_panels_setting( 'inline-styles' ) ? ' !important' : '' ),
							),
							$panels_tablet_width . ':' . ( $panels_mobile_width + 1 ),
							true
						);
					}

					$panels_mobile_widget_mobile_margin = apply_filters(
						'siteorigin_panels_css_widget_mobile_margin',
						! empty( $widget['panels_info']['style']['mobile_margin'] ) ? $widget['panels_info']['style']['mobile_margin'] : false,
						$widget,
						$wi,
						$panels_data,
						$post_id
					);

					if ( empty( $panels_mobile_widget_mobile_margin ) && ! empty( $settings['widget-mobile-margin-bottom'] ) ) {
						$panels_mobile_widget_mobile_margin = '0 0 ' . $settings[ 'widget-mobile-margin-bottom'] . 'px';
					}

					if ( ! empty( $panels_mobile_widget_mobile_margin ) ) {
						$css->add_widget_css(
							$post_id,
							$ri,
							$ci,
							$wi,
							'',
							array(
								'margin' => $panels_mobile_widget_mobile_margin . ( siteorigin_panels_setting( 'inline-styles' ) ? ' !important' : '' ),
							),
							$panels_mobile_width,
							true
						);
					}

					if ( SiteOrigin_Panels_Styles::single()->has_overlay( $widget['panels_info'] ) ) {
						$css->add_widget_css(
							$post_id,
							$ri,
							$ci,
							$wi,
							'',
							array(
								'position' => 'relative',
							)
						);

						// Prevent display issue with fixed backgrounds on iOS.
						if ( $widget['panels_info']['style']['background_display'] === 'fixed' ) {
							$css->add_widget_css(
								$post_id,
								$ri,
								$ci,
								$wi,
								'.panel-has-overlay > .panel-widget-style > .panel-background-overlay',
								array(
									'background-attachment' => 'scroll !important',
								),
								$panels_tablet_width
							);
						}
					}
				}
			}

			if ( ! siteorigin_panels_setting( 'inline-styles' ) ) {
				if (
					$ri != count( $layout_data ) - 1 ||
					! empty( $row['style']['bottom_margin'] ) ||
					! empty( $panels_margin_bottom_last_row )
				) {
					$css->add_row_css( $post_id, $ri, '', array(
						'margin-bottom' => $panels_margin_bottom,
					) );
				}
			}

			$collapse_order = ! empty( $row['style']['collapse_order'] ) ? $row['style']['collapse_order'] : ( ! is_rtl() ? 'left-top' : 'right-top' );

			// Let other themes and plugins change the row collapse point.
			$collapse_point = apply_filters( 'siteorigin_panels_css_row_collapse_point', '', $row, $ri, $panels_data );

			if ( $settings['responsive'] && empty( $row['style']['collapse_behaviour'] ) ) {
				// The default collapse behaviour
				if (
					$settings['tablet-layout'] &&
					$cell_count >= 3 &&
					$panels_tablet_width > $panels_mobile_width &&
					empty( $collapse_point )
				) {
					// Tablet responsive css for the row

					$css->add_row_css( $post_id, $ri, array(
						'.panel-no-style',
						'.panel-has-style > .panel-row-style',
					), array(
						'-ms-flex-wrap'     => $collapse_order == 'left-top' ? 'wrap' : 'wrap-reverse',
						'-webkit-flex-wrap' => $collapse_order == 'left-top' ? 'wrap' : 'wrap-reverse',
						'flex-wrap'         => $collapse_order == 'left-top' ? 'wrap' : 'wrap-reverse',
					), $panels_tablet_width . ':' . ( $panels_mobile_width + 1 ) );

					$css->add_cell_css( $post_id, $ri, false, '', array(
						'-ms-flex'      => '0 1 50%',
						'-webkit-flex'  => '0 1 50%',
						'flex'          => '0 1 50%',
						'margin-right'  => '0',
						'margin-bottom' => $panels_margin_bottom,
					), $panels_tablet_width . ':' . ( $panels_mobile_width + 1 ) );

					$remove_bottom_margin = ':nth-';

					if ( $collapse_order == 'left-top' ) {
						$remove_bottom_margin .= 'last-child(' . ( count( $row['cells'] ) % 2 == 0 ? '-n+2' : '1' ) . ')';
					} else {
						$remove_bottom_margin .= 'child(-n+2)';
					}

					if ( ! empty( $gutter_parts[1] ) ) {
						// Tablet responsive css for cells

						$css->add_cell_css( $post_id, $ri, false, ':nth-child(even)', array(
							'padding-left' => ( (float) $gutter_parts[1] / 2 . $gutter_parts[2] ),
						), $panels_tablet_width . ':' . ( $panels_mobile_width + 1 ) );

						$css->add_cell_css( $post_id, $ri, false, ':nth-child(odd)', array(
							'padding-right' => ( (float) $gutter_parts[1] / 2 . $gutter_parts[2] ),
						), $panels_tablet_width . ':' . ( $panels_mobile_width + 1 ) );
					}
				}

				// Mobile Responsive
				$collapse_point = ! empty( $collapse_point ) ? $collapse_point : $panels_mobile_width;
				// Uses rows custom collapse point or sets mobile collapse point set on settings page.
				$css->add_row_css( $post_id, $ri, array(
					'.panel-no-style',
					'.panel-has-style > .panel-row-style',
					// When CSS override is enabled, a full width row has a special wrapper so need to account for that.
					$this->container['css_override'] && isset( $row['style']['row_stretch'] ) && $row['style']['row_stretch'] == 'full' ? ' .so-panels-full-wrapper' : '',
				), array(
					'-webkit-flex-direction' => $collapse_order == 'left-top' ? 'column' : 'column-reverse',
					'-ms-flex-direction'     => $collapse_order == 'left-top' ? 'column' : 'column-reverse',
					'flex-direction'         => $collapse_order == 'left-top' ? 'column' : 'column-reverse',
				), $collapse_point );

				// Uses rows custom collapse point or sets mobile collapse point set on settings page.
				$css->add_cell_css( $post_id, $ri, false, '', array(
					'width' => '100%',
					'margin-right' => 0,
				), $collapse_point );

				foreach ( $row['cells'] as $ci => $cell ) {
					if ( ( $collapse_order == 'left-top' && $ci != $cell_count - 1 ) || ( $collapse_order == 'right-top' && $ci !== 0 ) ) {
						$css->add_cell_css( $post_id, $ri, $ci, '', array(
							'margin-bottom' => apply_filters(
								'siteorigin_panels_css_cell_mobile_margin_bottom',
								$settings['mobile-cell-margin'] . 'px',
								$cell,
								$ci,
								$row,
								$ri,
								$panels_data,
								$post_id
							),
						), $collapse_point );
					}
				}

				if (
					$settings['tablet-layout'] &&
					$panels_tablet_width > $collapse_point &&
					! empty( $row['style']['tablet_bottom_margin'] )
				) {
					$tablet_bottom_margin = $row['style']['tablet_bottom_margin'];
					if ( siteorigin_panels_setting( 'inline-styles' ) ) {
						$tablet_bottom_margin .= ' !important';
					}

					$css->add_row_css( $post_id, $ri, '', array(
						'margin-bottom' => $tablet_bottom_margin,
					), "$panels_tablet_width:$collapse_point" );
				}

				if ( $panels_mobile_margin_bottom != $panels_margin_bottom && ! empty( $panels_mobile_margin_bottom ) ) {
					$css->add_row_css( $post_id, $ri, '', array(
						'margin-bottom' => $panels_mobile_margin_bottom,
					), $collapse_point );
				}
			} // End of responsive code
		}

		// Add the bottom margins.
		if ( ! siteorigin_panels_setting( 'inline-styles' ) ) {
			$css->add_widget_css( $post_id, false, false, false, '', array(
				'margin-bottom' => apply_filters( 'siteorigin_panels_css_cell_margin_bottom', $settings['margin-bottom'] . 'px', false, false, $panels_data, $post_id ),
			) );
			$css->add_widget_css( $post_id, false, false, false, ':last-of-type', array(
				'margin-bottom' => apply_filters( 'siteorigin_panels_css_cell_last_margin_bottom', '0px', false, false, $panels_data, $post_id ),
			) );
		}

		if ( $settings['responsive'] ) {
			$css->add_cell_css( $post_id, false, false, '', array(
				'padding' => 0,
			), $panels_mobile_width );

			// Hide empty columns on mobile unless "Display Empty Columns With Background" is enabled.
			if ( ! siteorigin_panels_setting( 'display-empty-rows-with-background' ) ) {
				foreach ( $layout_data as $ri => $row ) {
					$css->add_row_css( $post_id, $ri, ' .panel-grid-cell-empty', array(
						'display' => 'none',
					), $panels_mobile_width );
				}
			}

			// Hide empty cells on mobile
			$css->add_row_css( $post_id, false, ' .panel-grid-cell-mobile-last', array(
				'margin-bottom' => '0px',
			), $panels_mobile_width );
		}

		$container_css = $this->add_container_css( $css, $layout_id, $stretched );

		// Let other plugins and components filter the CSS object.
		$css = apply_filters( 'siteorigin_panels_css_object', $css, $panels_data, $post_id, $layout_data );

		// Set after the filter, which may generate another layout's CSS.
		$this->generated_container_css = $container_css;

		return $css->get_css();
	}

	/**
	 * Add the CSS container breaker's rules to a layout's CSS.
	 *
	 * A theme turns the breaker on by naming its content container and width. A layout with a
	 * stretched row then gets the row rules, which hold rows at the theme's width and lay out
	 * the .so-panels-full-wrapper that render_row() prints. render_row() prints that wrapper on
	 * every page, so every such layout gets the row rules with its own CSS.
	 *
	 * The container override removes the theme container's width so stretched rows reach the
	 * window's edges. It is one rule for the whole page, so only a layout that owns its container
	 * adds it: see may_override_container(). Every such layout adds it with its own CSS, so CSS
	 * that is generated and never printed can't leave a later layout without it.
	 *
	 * @param SiteOrigin_Panels_Css_Builder $css       The layout's CSS.
	 * @param string|int                    $layout_id The layout ID render() and generate_css() were given.
	 * @param bool                          $stretched Whether the layout has a stretched row.
	 *
	 * @return string|null 'override' when the rules include the container override, 'rows' when
	 *                     they are only the row rules, null when there are none.
	 */
	private function add_container_css( $css, $layout_id, $stretched ) {
		if ( empty( $this->container['css_override'] ) || ! $stretched ) {
			return null;
		}

		// A theme that defines this constant before any layout adds the override opts out of these rules.
		if ( defined( 'siteorigin_css_override' ) && ! $this->container_override_added ) {
			return null;
		}

		if ( $this->may_override_container( $layout_id ) ) {
			$css->add_css(
				// Keep combinators such as > in the selector. Only tags and braces are unsafe here.
				str_replace( array( '{', '}' ), '', wp_strip_all_tags( $this->container['selector'] ) ),
				array(
					// Themes such as Bootstrap set width rather than max-width on the container.
					'width' => 'auto',
					'max-width' => 'none',
					// Clear horizontal spacing from container to prevent any indents.
					'padding-right' => '0',
					'padding-left' => '0',
					'margin-right' => '0',
					'margin-left' => '0',
				),
				1920
			);

			$this->container_override_added = true;
			$added = 'override';

			if ( ! defined( 'siteorigin_css_override' ) ) {
				define( 'siteorigin_css_override', true );
			}
		} else {
			$added = 'rows';
		}

		$css->add_css(
			'.so-panels-full-wrapper, .panel-grid.panel-no-style, .panel-row-style:not([data-stretch-type])',
			array(
				'max-width' => esc_attr( $this->container['width'] ),
				'margin' => '0 auto',
			),
			1920
		);

		// Allow .so-panels-full-wrapper to handle columns correctly.
		$css->add_css(
			'.so-panels-full-wrapper',
			array(
				'display' => 'flex',
				'flex-wrap' => 'nowrap',
				'justify-content' => 'space-between',
				'align-items' => 'flex-start',
				'width' => '100%',
			),
			1920
		);

		// Ensure cells inside of .so-panels-full-wrapper are full width when collapsed.
		$css->add_css(
			'.so-panels-full-wrapper .panel-grid-cell',
			array(
				'width' => '100%',
			),
			siteorigin_panels_setting( 'mobile-width' )
		);

		return $added;
	}

	/**
	 * May the layout rendering now add the CSS container breaker's page-wide override?
	 *
	 * Only a layout that owns its container may: the page's own content on a singular page,
	 * the legacy home layout, the WooCommerce shop page's own layout, and a layout in a widget
	 * area, on every page type. A post shown as a search or archive result never does, whether
	 * its content filter or the theme renders it, so it can't widen the results container (#1443).
	 *
	 * @param string|int $layout_id The layout ID.
	 *
	 * @return bool
	 */
	private function may_override_container( $layout_id ) {
		return is_singular() ||
			$layout_id === 'home' ||
			$this->widget_area_depth > 0 ||
			SiteOrigin_Panels_Compat_WooCommerce::is_shop_description_context();
	}

	/**
	 * Does a layout's queued CSS need generating again to add the container override?
	 *
	 * render() generates a layout's CSS once. A layout first rendered as a result, with only the
	 * row rules, can render again where it owns its container, such as in a Post Content widget,
	 * while that CSS is still queued. CSS generated and never queued doesn't count.
	 *
	 * @param string|int $layout_id The layout ID.
	 *
	 * @return bool
	 */
	private function needs_container_css_refresh( $layout_id ) {
		return isset( $this->inline_css[ $layout_id ], $this->container_css[ $layout_id ] ) &&
			$this->container_css[ $layout_id ] === 'rows' &&
			$this->may_override_container( $layout_id );
	}

	/**
	 * Render the panels.
	 *
	 * @param int|string|bool $post_id     The Post ID or 'home'.
	 * @param bool            $enqueue_css Should we also enqueue the layout CSS.
	 * @param array|bool      $panels_data Existing panels data. By default load from settings or post meta.
	 * @param array           $layout_data Reformatted panels_data that includes data about the render.
	 *
	 * @return string
	 */
	public function render( $post_id = false, $enqueue_css = true, $panels_data = false, & $layout_data = array(), $is_preview = false ) {
		if ( empty( $post_id ) ) {
			$post_id = get_the_ID();

			if ( SiteOrigin_Panels_Compat_WooCommerce::should_use_shop_page_id() ) {
				$post_id = wc_get_page_id( 'shop' );
			}
		}

		// $post_id here is the RENDER IDENTIFIER, not necessarily a post ID: for a
		// Layout Block it is the block's builder_id string (a third-party filter
		// that compares it to a real post ID is already wrong for Layout Blocks,
		// independent of this line). Canonicalise it before it is concatenated into
		// element ids and CSS selectors. This is a NO-OP for every already-valid
		// value (integer post ids and all generated builder_ids), so the cache key,
		// lookups and filter context are byte-identical; the value changes ONLY for
		// an unsafe id (a CSS-injecting builder_id) — the case being fixed — and it
		// then changes consistently everywhere, including the cache key, so state
		// stays coherent.
		$post_id = $this->canonicalize_layout_id( $post_id );

		global $siteorigin_panels_current_post;
		// If $panels_data is empty, and the current post being processed is the same as the last one, don't process it.
		if (
			empty( $panels_data ) &&
			! empty( $siteorigin_panels_current_post ) &&
			apply_filters( 'siteorigin_panels_renderer_current_post_check', true ) &&
			$siteorigin_panels_current_post == $post_id
		) {
			trigger_error( __( 'Prevented SiteOrigin layout from repeated rendering.', 'siteorigin-panels' ) );

			return;
		}

		$old_current_post = $siteorigin_panels_current_post;
		$siteorigin_panels_current_post = $post_id;

		// Try get the cached panel from in memory cache.
		global $siteorigin_panels_cache;

		if ( ! empty( $siteorigin_panels_cache ) && ! empty( $siteorigin_panels_cache[ $post_id ] ) ) {
			return $siteorigin_panels_cache[ $post_id ];
		}

		if ( empty( $panels_data ) ) {
			$panels_data = $this->get_panels_data_for_post( $post_id );

			if ( $panels_data === false ) {
				return false;
			}
		} elseif ( is_string( $panels_data ) ) {
			// If $panels_data is a string, it's likely json, try decoding it.
			$panels_data = json_decode( $panels_data, true );
		}

		$panels_data = apply_filters( 'siteorigin_panels_data', $panels_data, $post_id );

		/**
		 * Fires when a canonical panels_data layout has been loaded for rendering.
		 *
		 * Public API — premium-addon-facing. AI consumers may read this layout to
		 * understand the page being rendered. Read-only; do not mutate $panels_data here
		 * (use the `siteorigin_panels_data` filter for transforms).
		 *
		 * @since 2.36.0
		 * @api
		 *
		 * @param array      $panels_data Canonical panels_data (grids, grid_cells, widgets).
		 * @param int|string $post_id     Post ID, or a string context token (e.g. 'home').
		 */
		do_action( 'siteorigin_panels_ai_layout_loaded', $panels_data, $post_id );

		if ( empty( $panels_data ) || empty( $panels_data['grids'] ) ) {
			return '';
		}

		if ( empty( $this->container ) ) {
			$this->container = SiteOrigin_Panels::container_settings();
		}

		if ( $is_preview ) {
			$GLOBALS[ 'SITEORIGIN_PANELS_PREVIEW_RENDER' ] = true;
		}

		if ( empty( $layout_data ) ) {
			$layout_data = $this->get_panels_layout_data( $panels_data );
			$layout_data = apply_filters( 'siteorigin_panels_layout_data', $layout_data, $post_id );
		}

		ob_start();

		// Add the panel layout wrapper
		$layout_classes = apply_filters( 'siteorigin_panels_layout_classes', array( 'panel-layout' ), $post_id, $panels_data );

		if ( is_rtl() ) {
			$layout_classes[] = 'panel-is-rtl';
		}


		$layout_attributes = apply_filters( 'siteorigin_panels_layout_attributes', array(
			'id'    => 'pl-' . $post_id,
			'class' => implode( ' ', $layout_classes ),
		), $post_id, $panels_data );

		$this->render_element( 'div', $layout_attributes );

		echo apply_filters( 'siteorigin_panels_before_content', '', $panels_data, $post_id );

		foreach ( $layout_data as $ri => & $row ) {
			if ( apply_filters( 'siteorigin_panels_output_row', true, $row, $ri, $panels_data, $post_id ) ) {
				$this->render_row( $post_id, $ri, $row, $panels_data );
			}
		}

		echo apply_filters( 'siteorigin_panels_after_content', '', $panels_data, $post_id );

		echo '</div>';

		do_action( 'siteorigin_panels_after_render', $panels_data, $post_id );

		$html = ob_get_clean();

		$css_with_layout = false;
		if (
			$enqueue_css &&
			( ! isset( $this->inline_css[ $post_id ] ) || $this->needs_container_css_refresh( $post_id ) )
		) {
			wp_enqueue_style( 'siteorigin-panels-front' );
			$layout_css = $this->generate_css( $post_id, $panels_data, $layout_data );
			$this->container_css[ $post_id ] = $this->generated_container_css;
			$css_with_layout = $this->add_inline_css( $post_id, $layout_css );
		}

		// Reset the current post
		$siteorigin_panels_current_post = $old_current_post;

		$rendered_layout = apply_filters( 'siteorigin_panels_render', $html, $post_id, ! empty( $post ) ? $post : null );

		if ( $css_with_layout ) {
			// Rendered at the last wp_footer priority: this layout's CSS goes wherever the layout
			// goes. Other layouts' queued CSS stays for its own print.
			$rendered_layout = $this->output_inline_css( true, 'wp_footer', false, $post_id ) . $rendered_layout;
		}

		if ( $is_preview ) {
			$widget_css = '@import url(' . esc_url( SiteOrigin_Panels::front_css_url() ) . '); ';
			$widget_css .= SiteOrigin_Panels::renderer()->generate_css( $post_id, $panels_data, $layout_data );
			$widget_css = preg_replace( '/\s+/', ' ', $widget_css );
			$type_attr = current_theme_supports( 'html5', 'style' ) ? '' : ' type="text/css"';
			$rendered_layout .= "\n\n" .
								"<style$type_attr class='panels-style' data-panels-style-for-post='" . esc_attr( $post_id ) . "'>" .
								$widget_css .
								'</style>';
		}

		unset( $GLOBALS[ 'SITEORIGIN_PANELS_PREVIEW_RENDER' ] );

		return $rendered_layout;
	}

	/**
	 * Echo the style wrapper and return if there was a wrapper
	 *
	 * @param string      $name  The name of the style wrapper
	 * @param array       $style The style wrapper args. Used as an argument for siteorigin_panels_{$name}_style_attributes
	 * @param string|bool $for   An identifier of what this style wrapper is for
	 *
	 * @return bool Is there a style wrapper
	 */
	private function start_style_wrapper( $name, $style = array(), $for = false ) {
		$attributes = array();

		if ( empty( $attributes['class'] ) ) {
			$attributes['class'] = array();
		}

		if ( empty( $attributes['style'] ) ) {
			$attributes['style'] = '';
		}

		// Check if Page Builder is set to output certain styles inline and if it is, do so.
		if ( siteorigin_panels_setting( 'inline-styles' ) ) {
			if ( ! empty( $style['padding'] ) ) {
				SiteOrigin_Panels_Styles::single()->full_width_stretched_legacy_padding( $style, 'padding' );
				$attributes['style'] .= 'padding: ' . $style['padding'] . ';';
			}

			if ( $name !== 'widget' && ! empty( $style['margin'] ) ) {
				$attributes['style'] .= 'margin: ' . $style['margin'] . ';';
			}

			if ( ! empty( $style['border_color'] ) ) {
				$border_thickness = ! empty( $style['border_thickness'] ) ? $style['border_thickness'] : '1px 1px 1px 1px';

				// Does this have legacy border thickness?
				if ( strpos( $border_thickness, ' ' ) === false ) {
					$attributes['style'] .= 'border: ' . $border_thickness . ' solid ' . $style['border_color'] . ';';
				} else {
					$border_thickness_split = explode( ' ', $border_thickness );
					foreach ( $border_thickness_split as $i => $border_thickness_part ) {
						$attributes['style'] .= 'border-' . $this->side[ $i ] . ': ' . $border_thickness_part . ' solid ' . $style['border_color'] .';';
					}
				}
			}
		}

		// Get everything related to the style wrapper
		$attributes = apply_filters( 'siteorigin_panels_' . $name . '_style_attributes', $attributes, $style );
		$attributes = apply_filters( 'siteorigin_panels_general_style_attributes', $attributes, $style );

		$standard_css = array();
		$standard_css = apply_filters( 'siteorigin_panels_' . $name . '_style_css', $standard_css, $style );
		$standard_css = apply_filters( 'siteorigin_panels_general_style_css', $standard_css, $style );

		$tablet_css = array();
		$tablet_css = siteorigin_panels_setting( 'tablet-layout' ) ? apply_filters( 'siteorigin_panels_' . $name . '_style_tablet_css', $tablet_css, $style ) : '';
		$tablet_css = apply_filters( 'siteorigin_panels_general_style_tablet_css', $tablet_css, $style );

		$mobile_css = array();
		$mobile_css = apply_filters( 'siteorigin_panels_' . $name . '_style_mobile_css', $mobile_css, $style );
		$mobile_css = apply_filters( 'siteorigin_panels_general_style_mobile_css', $mobile_css, $style );

		// Remove anything we didn't actually use
		if ( empty( $attributes['class'] ) ) {
			unset( $attributes['class'] );
		}

		if ( empty( $attributes['style'] ) ) {
			unset( $attributes['style'] );
		}

		$style_wrapper = '';

		if ( ! empty( $attributes ) || ! empty( $standard_css ) || ! empty( $tablet_css ) || ! empty( $mobile_css ) ) {
			if ( empty( $attributes['class'] ) ) {
				$attributes['class'] = array();
			}
			$attributes['class'][] = 'panel-' . $name . '-style';

			if ( ! empty( $for ) ) {
				$attributes['class'][] = 'panel-' . $name . '-style-for-' . sanitize_html_class( $for );
			}
			$attributes['class'] = array_unique( $attributes['class'] );

			// Filter and sanitize the classes
			$attributes['class'] = apply_filters( 'siteorigin_panels_' . $name . '_style_classes', $attributes['class'], $attributes, $style );
			$attributes['class'] = array_map( 'sanitize_html_class', $attributes['class'] );

			$style_wrapper = '<div ';

			foreach ( $attributes as $name => $value ) {
				// Attributes start with _ are used for internal communication between filters, so are not added to the HTML
				// We don't make use of this in our styling, so its left as a mechanism for other plugins.
				if ( substr( $name, 0, 1 ) === '_' ) {
					continue;
				}

				if ( is_array( $value ) ) {
					$style_wrapper .= $this->sanitize_attribute_key( $name ) . '="' . esc_attr( implode( ' ', array_unique( $value ) ) ) . '" ';
				} else {
					$style_wrapper .= $this->sanitize_attribute_key( $name ) . '="' . esc_attr( $value ) . '" ';
				}
			}
			$style_wrapper .= '>';

			return $style_wrapper;
		}

		return $style_wrapper;
	}

	/**
	 * Render the widget.
	 *
	 * @param array  $widget_info   The widget info.
	 * @param array  $instance      The widget instance
	 * @param int    $grid_index    The grid index.
	 * @param int    $cell_index    The cell index.
	 * @param int    $widget_index  The index of this widget.
	 * @param bool   $is_first      Is this the first widget in the cell.
	 * @param bool   $is_last       Is this the last widget in the cell.
	 * @param bool   $post_id
	 * @param string $style_wrapper The start of the style wrapper
	 */
	public function the_widget( $widget_info, $instance, $grid_index, $cell_index, $widget_index, $is_first, $is_last, $post_id = false, $style_wrapper = '' ) {
		// Set widget class to $widget
		$widget_class = $widget_info['class'];
		$widget_class = apply_filters( 'siteorigin_panels_widget_class', $widget_class );

		// Load the widget from the widget factory and give themes and plugins a chance to provide their own
		$the_widget = SiteOrigin_Panels::get_widget_instance( $widget_class );
		$the_widget = apply_filters( 'siteorigin_panels_widget_object', $the_widget, $widget_class, $instance );

		// Allow other themes/plugins to override the instance.
		$instance = apply_filters( 'siteorigin_panels_widget_instance', $instance, $the_widget, $widget_class );

		if ( empty( $post_id ) ) {
			$post_id = get_the_ID();

			if ( SiteOrigin_Panels_Compat_WooCommerce::should_use_shop_page_id() ) {
				$post_id = wc_get_page_id( 'shop' );
			}
		}

		$classes = array( 'so-panel' );

		if ( siteorigin_panels_setting( 'add-widget-class' ) ) {
			$classes[] = 'widget';
		}

		if ( ! empty( $the_widget ) && ! empty( $the_widget->id_base ) ) {
			$classes[] = 'widget_' . $the_widget->id_base;
		}

		if ( ! empty( $the_widget ) && is_array( $the_widget->widget_options ) && ! empty( $the_widget->widget_options['classname'] ) ) {
			$classes[] = $the_widget->widget_options['classname'];
		}

		if ( $is_first ) {
			$classes[] = 'panel-first-child';
		}

		if ( $is_last ) {
			$classes[] = 'panel-last-child';
		}

		if ( SiteOrigin_Panels_Styles::single()->has_overlay( $widget_info ) ) {
			$classes[] = 'panel-has-overlay';
		}

		$id = 'panel-' . $post_id . '-' . $grid_index . '-' . $cell_index . '-' . $widget_index;

		// Filter and sanitize the classes
		$classes = apply_filters( 'siteorigin_panels_widget_classes', $classes, $widget_class, $instance, $widget_info );
		$classes = explode( ' ', implode( ' ', $classes ) );
		$classes = array_filter( $classes );
		$classes = array_unique( $classes );
		$classes = array_map( 'sanitize_html_class', $classes );

		$title_html = siteorigin_panels_setting( 'title-html' );

		if ( strpos( $title_html, '{{title}}' ) !== false ) {
			list( $before_title, $after_title ) = explode( '{{title}}', $title_html, 2 );
		} else {
			$before_title = '<h3 class="widget-title">';
			$after_title = '</h3>';
		}

		// Attributes of the widget wrapper.
		$attributes = array(
			'id'         => $id,
			'class'      => implode( ' ', $classes ),
			'data-index' => $widget_info['widget_index'],
		);

		if ( siteorigin_panels_setting( 'inline-styles' ) ) {
			$attributes['style'] = '';
			if ( ! empty( $widget_info['style']['margin'] ) ) {
				$attributes['style'] .= 'margin: ' . esc_attr( $widget_info['style']['margin'] ) . ';';
			}

			if (
				! $is_last &&
				empty( $widget_info['style']['margin'] )
			) {
				$widget_bottom_margin = apply_filters(
					'siteorigin_panels_css_cell_margin_bottom',
					siteorigin_panels_setting( 'margin-bottom' ) . 'px',
					false,
					false,
					array(),
					$post_id
				);

				if (
					! empty( $widget_bottom_margin ) &&
					$widget_bottom_margin !== '0px'
				) {
					$attributes['style'] .= 'margin-bottom: ' . $widget_bottom_margin;
				}
			}

			if ( empty( $attributes['style'] ) ) {
				unset( $attributes['style'] );
			}
		}

		$attributes = apply_filters( 'siteorigin_panels_widget_attributes', $attributes, $widget_info );

		$before_widget = '<div ';

		foreach ( $attributes as $k => $v ) {
			$before_widget .= $this->sanitize_attribute_key( $k ) . '="' . esc_attr( $v ) . '" ';
		}
		$before_widget .= '>';

		$args = array(
			'before_widget' => $before_widget,
			'after_widget'  => '</div>',
			'before_title'  => $before_title,
			'after_title'   => $after_title,
			'widget_id'     => 'widget-' . $grid_index . '-' . $cell_index . '-' . $widget_index,
		);

		// Let other themes and plugins change the arguments that go to the widget class.
		$args = apply_filters( 'siteorigin_panels_widget_args', $args );

		// If there is a style wrapper, add it.
		if ( ! empty( $style_wrapper ) ) {
			$args['before_widget'] = $args['before_widget'] . $style_wrapper;
			$args['after_widget'] = '</div>' . $args['after_widget'];
		}

		// This allows other themes and plugins to add HTML inside of the widget before and after the contents.
		$args['before_widget'] .= apply_filters( 'siteorigin_panels_inside_widget_before', '', $widget_info );
		$args['after_widget'] = apply_filters( 'siteorigin_panels_inside_widget_after', '', $widget_info ) . $args['after_widget'];

		// This gives other plugins the chance to take over rendering of widgets
		$widget_html = apply_filters( 'siteorigin_panels_the_widget_html', '', $the_widget, $args, $instance );

		if ( ! empty( $widget_html ) ) {
			echo $args['before_widget'];
			echo $widget_html;
			echo $args['after_widget'];
		} elseif ( ! empty( $the_widget ) && is_a( $the_widget, 'WP_Widget' ) ) {
			$the_widget->widget( $args, $instance );
		} else {
			// This gives themes a chance to display some sort of placeholder for missing widgets
			echo apply_filters( 'siteorigin_panels_missing_widget', $args['before_widget'] . $args['after_widget'], $widget_class, $args, $instance );
		}
	}

	/**
	 * Print inline CSS in the header and footer.
	 */
	public function print_inline_css( $return_css = false ) {
		// Only a footer print the hook makes is known to reach the page.
		$remember = ! $return_css && current_filter() === 'wp_footer';

		return $this->output_inline_css( $return_css, current_filter(), $remember );
	}

	/**
	 * Print or return the inline CSS, with an ID for the hook it belongs to.
	 *
	 * @param bool   $return_css Return the CSS instead of printing it.
	 * @param string $hook       The hook the CSS is printed for.
	 * @param bool   $remember   Remember the printed footer CSS, so an identical repeat isn't printed again.
	 * @param string $only       Print only this layout's CSS and keep the rest queued. Default all.
	 */
	private function output_inline_css( $return_css, $hook, $remember = false, $only = null ) {
		if ( ! empty( $this->inline_css ) ) {
			$the_css = '';
			$printed = $only === null ? $this->inline_css : array_intersect_key( $this->inline_css, array( $only => true ) );

			foreach ( $printed as $post_id => $css ) {
				if ( empty( $css ) ) {
					continue;
				}
				$the_css .= '/* Layout ' . esc_attr( $post_id ) . ' */ ';
				$the_css .= $css;
			}

			// Reset the inline CSS, or take out only the CSS printed now.
			$this->inline_css = $only === null ? null : array_diff_key( $this->inline_css, $printed );
			if ( empty( $this->inline_css ) ) {
				$this->inline_css = null;
			}

			switch ( $hook ) {
				case 'wp_head':
					$css_id = 'head';
					break;

				case 'wp_footer':
					$css_id = 'footer';
					break;

				default:
					$css_id = sanitize_html_class( $hook );
					break;
			}

			// Allow third party developers to change the inline styles or remove them completely.
			$the_css = apply_filters( 'siteorigin_panels_inline_styles', $the_css );

			if ( ! empty( $the_css ) ) {
				if ( $return_css ) {
					ob_start();
				}

				// Late styles print with the footer scripts, so a layout rendered after them
				// needs the front stylesheet printed here.
				if (
					$css_id === 'footer' &&
					did_action( 'wp_print_footer_scripts' ) &&
					! wp_style_is( 'siteorigin-panels-front', 'done' )
				) {
					if ( $return_css ) {
						// Returned CSS may never reach the page, so the stylesheet isn't marked as printed.
						wp_styles()->do_item( 'siteorigin-panels-front' );
					} else {
						wp_print_styles( 'siteorigin-panels-front' );
					}
				}

				// A layout rendered by a late wp_footer callback prints a second footer block.
				// Keep the first ID and number the others, so each ID stays unique.
				if ( $css_id === 'footer' && ++$this->footer_css_count > 1 ) {
					$css_id .= '-' . $this->footer_css_count;
				}

				printf( '<style media="all" id="siteorigin-panels-layouts-%s">%s</style>', esc_attr( $css_id ), $the_css );

				if ( $remember ) {
					$this->printed_footer_css = array_replace( $this->printed_footer_css, $printed );
				}

				if ( $return_css ) {
					return ob_get_clean();
				}
			}
		}
	}

	/**
	 * Enqueue the required styles
	 */
	public function enqueue_styles() {
		// Register the style to support possible lazy loading
		wp_register_style(
			'siteorigin-panels-front',
			esc_url( SiteOrigin_Panels::front_css_url() ),
			array(),
			SITEORIGIN_PANELS_VERSION
		);
	}

	/**
	 * Retrieve panels data for a post or a prebuilt layout or the home page layout.
	 *
	 * @param string $post_id
	 *
	 * @return array
	 */
	private function get_panels_data_for_post( $post_id ) {
		if ( SiteOrigin_Panels::is_live_editor() ) {
			if (
				current_user_can( 'edit_post', $post_id ) &&
				! empty( $_POST['live_editor_panels_data'] ) &&
				$_POST['live_editor_post_ID'] == $post_id
			) {
				$panels_data = json_decode( wp_unslash( $_POST['live_editor_panels_data'] ), true );

				if ( ! empty( $panels_data['widgets'] ) ) {
					$panels_data['widgets'] = SiteOrigin_Panels_Admin::single()->process_raw_widgets( $panels_data['widgets'] );
				}
			}
		} elseif ( strpos( $post_id, 'prebuilt:' ) === 0 ) {
			list( $null, $prebuilt_id ) = explode( ':', $post_id, 2 );
			$layouts = apply_filters( 'siteorigin_panels_prebuilt_layouts', array() );
			$panels_data = ! empty( $layouts[ $prebuilt_id ] ) ? $layouts[ $prebuilt_id ] : array();
		} elseif ( $post_id == 'home' ) {
			$page_id = get_option( 'page_on_front' );

			if ( empty( $page_id ) ) {
				$page_id = get_option( 'siteorigin_panels_home_page_id' );
			}

			$panels_data = ! empty( $page_id ) ? get_post_meta( $page_id, 'panels_data', true ) : null;

			if ( is_null( $panels_data ) ) {
				// Load the default layout
				$layouts = apply_filters( 'siteorigin_panels_prebuilt_layouts', array() );
				$prebuilt_id = siteorigin_panels_setting( 'home-page-default' ) ? siteorigin_panels_setting( 'home-page-default' ) : 'home';

				$panels_data = ! empty( $layouts[ $prebuilt_id ] ) ? $layouts[ $prebuilt_id ] : current( $layouts );
			}
		}

		if ( ! empty( $post_id ) && empty( $panels_data ) ) {
			if ( post_password_required( $post_id ) ) {
				return false;
			}
			$panels_data = get_post_meta( $post_id, 'panels_data', true );
		}

		return $panels_data;
	}

	/**
	 * Transform flat panels data into a hierarchical structure.
	 *
	 * @param array $panels_data Flat panels data containing `grids`, `grid_cells`, and `widgets`.
	 *
	 * @return array Hierarchical structure of rows => cells => widgets.
	 */
	public function get_panels_layout_data( $panels_data ) {
		$layout_data = array();

		foreach ( $panels_data['grids'] as $grid ) {
			$layout_data[] = array(
				'style'           => ! empty( $grid['style'] ) ? $grid['style'] : array(),
				'ratio'           => ! empty( $grid['ratio'] ) ? $grid['ratio'] : '',
				'ratio_direction' => ! empty( $grid['ratio_direction'] ) ? $grid['ratio_direction'] : '',
				'color_label'     => ! empty( $grid['color_label'] ) ? $grid['color_label'] : '',
				'label'           => ! empty( $grid['label'] ) ? $grid['label'] : '',
				'cells'           => array(),
			);
		}

		foreach ( $panels_data['grid_cells'] as $cell ) {
			$layout_data[ $cell['grid'] ]['cells'][] = array(
				'widgets' => array(),
				'style'   => ! empty( $cell['style'] ) ? $cell['style'] : array(),
				'weight'  => (float) $cell['weight'],
			);
		}

		foreach ( $panels_data['widgets'] as $i => $widget ) {
			$widget['panels_info']['widget_index'] = $i;
			$row_index = (int) $widget['panels_info']['grid'];
			$cell_index = (int) $widget['panels_info']['cell'];
			$layout_data[ $row_index ]['cells'][ $cell_index ]['widgets'][] = $widget;
		}

		return $layout_data;
	}

	/**
	 * Outputs the given HTML tag with the given attributes.
	 *
	 * @param string $tag        The HTML element to render.
	 * @param array  $attributes The attributes for the HTML element.
	 */
	private function render_element( $tag, $attributes ) {
		echo '<' . esc_html( $tag );

		foreach ( $attributes as $name => $value ) {
			if ( $value ) {
				echo ' ' . $this->sanitize_attribute_key( $name ) . '="' . esc_attr( $value ) . '" ';
			}
		}
		echo '>';
	}

	/**
	 * Render everything for the given row, including:
	 *  - filters before and after row,
	 *  - row style wrapper,
	 *  - row element wrapper with attributes,
	 *  - child cells
	 *
	 * @param string $post_id     The ID of the post containing this layout.
	 * @param int    $ri          The index of this row.
	 * @param array  $row         The model containing this row's data and child cells.
	 * @param array  $panels_data A copy of panels_data for filters.
	 */
	private function render_row( $post_id, $ri, & $row, & $panels_data ) {
		$row_style_wrapper = $this->start_style_wrapper( 'row', ! empty( $row['style'] ) ? $row['style'] : array(), $post_id . '-' . $ri );

		$row_classes = array( 'panel-grid' );
		$row_classes[] = ! empty( $row_style_wrapper ) ? 'panel-has-style' : 'panel-no-style';
		if ( $this->should_display_empty_background_row( $row ) ) {
			$row_classes[] = 'panel-empty-row-has-background';
		}

		if ( SiteOrigin_Panels_Styles::single()->has_overlay( $row ) ) {
			$row_classes[] = 'panel-has-overlay';
		}

		$row_classes = apply_filters( 'siteorigin_panels_row_classes', $row_classes, $row );

		$row_attributes = array(
			'id'    => 'pg-' . $post_id . '-' . $ri,
			'class' => implode( ' ', $row_classes ),
		);

		if ( siteorigin_panels_setting( 'inline-styles' ) ) {
			$panels_margin_bottom = apply_filters( 'siteorigin_panels_css_row_margin_bottom', siteorigin_panels_setting( 'margin-bottom' ) . 'px', $row, $ri, $panels_data, $post_id );

			if (
				! empty( $row['style']['bottom_margin'] ) ||
				$ri != count( $panels_data['grids'] ) - 1 ||
				! empty( siteorigin_panels_setting( 'margin-bottom-last-row' ) )
			) {
				$row_attributes['style'] = 'margin-bottom: ' . $panels_margin_bottom;
			}
		}

		$row_attributes = apply_filters( 'siteorigin_panels_row_attributes', $row_attributes, $row );

		// This allows other themes and plugins to add html before the row
		echo apply_filters( 'siteorigin_panels_before_row', '', $row, $row_attributes );

		$this->render_element( 'div', $row_attributes );

		if ( ! empty( $row_style_wrapper ) ) {
			echo $row_style_wrapper;
		}

		if (
			$this->container['css_override'] &&
			isset( $row['style']['row_stretch'] ) &&
			$row['style']['row_stretch'] == 'full'
		) {
			$this->render_element( 'div', array(
				'class' => 'so-panels-full-wrapper',
			) );
		}

		// This allows other themes and plugins to add HTML inside of the row before the row contents.
		echo apply_filters( 'siteorigin_panels_inside_row_before', '', $row );

		if ( method_exists( $this, 'modify_row_cells' ) ) {
			// This gives other renderers a chance to change the cell order
			$row['cells'] = $cells = $this->modify_row_cells( $row['cells'], $row );
		}

		foreach ( $row['cells'] as $ci => & $cell ) {
			$this->render_cell( $post_id, $ri, $ci, $cell, $row['cells'], $panels_data );
		}

		// This allows other themes and plugins to add HTML inside of the row after the row contents.
		echo apply_filters( 'siteorigin_panels_inside_row_after', '', $row );

		if (
			$this->container['css_override'] &&
			isset( $row['style']['row_stretch'] ) &&
			$row['style']['row_stretch'] == 'full'
		) {
			echo '</div>';
		}

		// Close the style wrapper
		if ( ! empty( $row_style_wrapper ) ) {
			echo '</div>';
		}

		echo '</div>';

		// This allows other themes and plugins to add html after the row
		echo apply_filters( 'siteorigin_panels_after_row', '', $row, $row_attributes );
	}

	/**
	 * Render everything for the given cell, including:
	 *  - filters before and after cell,
	 *  - cell element wrapper with attributes,
	 *  - style wrapper,
	 *  - child widgets
	 *
	 * @param string $post_id     The ID of the post containing this layout.
	 * @param int    $ri          The index of this cell's parent row.
	 * @param int    $ci          The index of this cell.
	 * @param array  $cell        The model containing this cell's data and child widgets.
	 * @param array  $cells       The array of cells containing this cell.
	 * @param array  $panels_data A copy of panels_data for filters
	 */
	private function render_cell( $post_id, $ri, $ci, & $cell, $cells, & $panels_data ) {
		$cell_classes = array( 'panel-grid-cell' );

		if ( empty( $cell['widgets'] ) ) {
			$cell_classes[] = 'panel-grid-cell-empty';
		}

		if ( $ci == count( $cells ) - 2 && count( $cells[ $ci + 1 ]['widgets'] ) == 0 ) {
			$cell_classes[] = 'panel-grid-cell-mobile-last';
		}

		// Themes can add their own styles to cells
		$cell_classes = apply_filters( 'siteorigin_panels_cell_classes', $cell_classes, $cell );

		if ( SiteOrigin_Panels_Styles::single()->has_overlay( $cell ) ) {
			$cell_classes[] = 'panel-has-overlay';
		}

		// Legacy filter, use `siteorigin_panels_cell_classes` instead
		$cell_classes = apply_filters( 'siteorigin_panels_row_cell_classes', $cell_classes, $panels_data, $cell );

		$cell_attributes = apply_filters( 'siteorigin_panels_cell_attributes', array(
			'id'    => 'pgc-' . $post_id . '-' . $ri . '-' . $ci,
			'class' => implode( ' ', $cell_classes ),
		), $cell );

		// Legacy filter, use `siteorigin_panels_cell_attributes` instead
		$cell_attributes = apply_filters( 'siteorigin_panels_row_cell_attributes', $cell_attributes, $panels_data, $cell );

		echo apply_filters( 'siteorigin_panels_before_cell', '', $cell, $cell_attributes );

		$this->render_element( 'div', $cell_attributes );

		$grid = $panels_data['grids'][ $ri ];

		if ( empty( $cell['style']['class'] ) && ! empty( $grid['style']['cell_class'] ) ) {
			$cell['style']['class'] = $grid['style']['cell_class'];
		}

		$cell_style = ! empty( $cell['style'] ) ? $cell['style'] : array();
		$cell_style_wrapper = $this->start_style_wrapper( 'cell', $cell_style, $post_id . '-' . $ri . '-' . $ci );

		if ( ! empty( $cell_style_wrapper ) ) {
			echo $cell_style_wrapper;
		}
		// This allows other themes and plugins to add HTML inside of the cell before its contents.
		echo apply_filters( 'siteorigin_panels_inside_cell_before', '', $cell );

		foreach ( $cell['widgets'] as $wi => & $widget ) {
			$is_last = ( $wi == count( $cell['widgets'] ) - 1 );

			if ( apply_filters( 'siteorigin_panels_output_widget', true, $widget, $ri, $ci, $wi, $panels_data, $post_id ) ) {
				$this->render_widget( $post_id, $ri, $ci, $wi, $widget, $is_last );
			}
		}

		// This allows other themes and plugins to add HTML inside of the cell after its contents.
		echo apply_filters( 'siteorigin_panels_inside_cell_after', '', $cell );

		if ( ! empty( $cell_style_wrapper ) ) {
			echo '</div>';
		}
		echo '</div>';

		echo apply_filters( 'siteorigin_panels_after_cell', '', $cell, $cell_attributes );
	}

	/**
	 * Gets the style wrapper for this widget and passes it through to `the_widget` along with other required parameters.
	 *
	 * @param string $post_id The ID of the post containing this layout.
	 * @param int    $ri      The index of this widget's ancestor row.
	 * @param int    $ci      The index of this widget's parent cell.
	 * @param int    $wi      The index of this widget.
	 * @param array  $widget  The model containing this widget's data.
	 * @param bool   $is_last Whether this is the last widget in the parent cell.
	 */
	private function render_widget( $post_id, $ri, $ci, $wi, & $widget, $is_last ) {
		$widget_style_wrapper = $this->start_style_wrapper(
			'widget',
			! empty( $widget['panels_info']['style'] ) ? $widget['panels_info']['style'] : array(),
			$post_id . '-' . $ri . '-' . $ci . '-' . $wi
		);

		$this->the_widget(
			$widget['panels_info'],
			$widget,
			$ri,
			$ci,
			$wi,
			$wi == 0,
			$is_last,
			$post_id,
			$widget_style_wrapper
		);
	}

	public function front_css_url() {
		return siteorigin_panels_url( 'css/front-flex' . SITEORIGIN_PANELS_CSS_SUFFIX . '.css' );
	}

	function sanitize_attribute_key( $attr = null ) {
		if ( empty( $attr ) ) {
			return 'invalid-attribute';
		}

		$attr = sanitize_key( strtolower( $attr ) );

		// "On" prefixed attributes are too risky to allow.
		if (
			empty( $attr ) ||
			strpos( $attr, 'on' ) === 0
		) {
			return 'invalid-attribute';
		};

		return $attr;
	}
}
