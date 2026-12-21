<?php
namespace SiteOrigin\Panels;

/** A shared registry drives the accessible admin form and the allowlisted option writer. */
final class Preferences {
	private static function control( $label, $type = 'checkbox', $description = '', $options = array() ) {
		return compact( 'type', 'label', 'description', 'options' );
	}

	public static function schema( array $types ): array {
		$general = array(
			'post-types'                         => self::control( __( 'Post types', 'siteorigin-panels' ), 'select_multi', __( 'Choose where to offer Page Builder.', 'siteorigin-panels' ), $types ),
			'use-classic'                        => self::control(
				__( 'Start new posts in the classic editor', 'siteorigin-panels' ),
				'checkbox',
				__( 'Existing Page Builder pages keep their editor until you convert them.', 'siteorigin-panels' )
			),
			'layout-block-default-mode'          => self::control(
				__( 'Layout block opens in', 'siteorigin-panels' ),
				'select',
				'',
				array(
					'preview' => __( 'Preview', 'siteorigin-panels' ),
					'edit'    => __( 'Edit', 'siteorigin-panels' ),
				)
			),
			'layout-block-quick-add'             => self::control( __( 'Quickly add a layout block', 'siteorigin-panels' ) ),
			'live-editor-quick-link'             => self::control( __( 'Show Live Editor in the toolbar', 'siteorigin-panels' ) ),
			'live-editor-quick-link-close-after' => self::control( __( 'Return to the page after saving in Live Editor', 'siteorigin-panels' ) ),
			'admin-post-state'                   => self::control( __( 'Label Page Builder posts in lists', 'siteorigin-panels' ) ),
			'admin-widget-count'                 => self::control( __( 'Show widget counts', 'siteorigin-panels' ) ),
			'load-on-attach'                     => self::control( __( 'Load the builder on attachment', 'siteorigin-panels' ) ),
			'sidebars-emulator'                  => self::control(
				__( 'Expose widgets to themes and plugins', 'siteorigin-panels' ),
				'checkbox',
				__( 'Lets plugins that check active sidebars detect widgets in a layout.', 'siteorigin-panels' )
			),
			'display-teaser'                     => self::control( __( 'Show Premium recommendations', 'siteorigin-panels' ) ),
			'installer'                          => self::control( __( 'Show the SiteOrigin installer', 'siteorigin-panels' ) ),
		);
		$widgets = array(
			'title-html'           => self::control( __( 'Title markup', 'siteorigin-panels' ), 'html', __( 'Use {{title}} where the widget title belongs.', 'siteorigin-panels' ) ),
			'add-widget-class'     => self::control( __( 'Apply theme widget styles', 'siteorigin-panels' ) ),
			'instant-open-widgets' => self::control( __( 'Open new widgets for editing', 'siteorigin-panels' ) ),
			'bundled-widgets'      => self::control( __( 'Offer the original Page Builder widgets', 'siteorigin-panels' ) ),
			'recommended-widgets'  => self::control( __( 'Suggest additional widgets', 'siteorigin-panels' ) ),
		);
		$layout  = array(
			'responsive'                         => self::control( __( 'Stack columns on small screens', 'siteorigin-panels' ) ),
			'mobile-width'                       => self::control( __( 'Mobile breakpoint (px)', 'siteorigin-panels' ), 'number' ),
			'tablet-layout'                      => self::control( __( 'Use a tablet layout', 'siteorigin-panels' ) ),
			'tablet-width'                       => self::control( __( 'Tablet breakpoint (px)', 'siteorigin-panels' ), 'number' ),
			'margin-sides'                       => self::control( __( 'Column gap (px)', 'siteorigin-panels' ), 'number' ),
			'margin-bottom'                      => self::control( __( 'Row and widget spacing (px)', 'siteorigin-panels' ), 'number' ),
			'margin-bottom-last-row'             => self::control( __( 'Keep space after the last row', 'siteorigin-panels' ) ),
			'mobile-cell-margin'                 => self::control( __( 'Mobile column gap (px)', 'siteorigin-panels' ), 'number' ),
			'row-mobile-margin-bottom'           => self::control( __( 'Mobile row spacing (px)', 'siteorigin-panels' ), 'number', __( 'Leave blank to inherit row spacing.', 'siteorigin-panels' ) ),
			'widget-mobile-margin-bottom'        => self::control( __( 'Mobile widget spacing (px)', 'siteorigin-panels' ), 'number', __( 'Leave blank to inherit widget spacing.', 'siteorigin-panels' ) ),
			'display-empty-rows-with-background' => self::control( __( 'Show empty rows with a background', 'siteorigin-panels' ) ),
			'full-width-container'               => self::control( __( 'Full-width container', 'siteorigin-panels' ), 'text', __( 'CSS selector defining the available width for stretched rows.', 'siteorigin-panels' ) ),
			'legacy-layout'                      => self::control(
				__( 'Legacy layout', 'siteorigin-panels' ),
				'select',
				__( 'Use the original float layout for older browsers. Leave this on automatic for Classic flexbox or Modern CSS Grid.', 'siteorigin-panels' ),
				array(
					'auto'   => __( 'Detect automatically', 'siteorigin-panels' ),
					'always' => __( 'Always', 'siteorigin-panels' ),
					'never'  => __( 'Never', 'siteorigin-panels' ),
				)
			),
			'output-css-header'                  => self::control(
				__( 'Print layout styles in', 'siteorigin-panels' ),
				'select',
				'',
				array(
					'auto'   => __( 'Automatic', 'siteorigin-panels' ),
					'header' => __( 'Header', 'siteorigin-panels' ),
					'footer' => __( 'Footer', 'siteorigin-panels' ),
				)
			),
			'inline-styles'                      => self::control( __( 'Use inline style attributes', 'siteorigin-panels' ) ),
		);
		$motion  = array(
			'parallax-type'   => self::control(
				__( 'Parallax effect', 'siteorigin-panels' ),
				'select',
				'',
				array(
					'modern' => __( 'Modern', 'siteorigin-panels' ),
					'legacy' => __( 'Legacy', 'siteorigin-panels' ),
				)
			),
			'parallax-mobile' => self::control( __( 'Disable parallax on mobile', 'siteorigin-panels' ) ),
			'parallax-motion' => self::control( __( 'Legacy motion', 'siteorigin-panels' ), 'float' ),
			'parallax-delay'  => self::control( __( 'Delay', 'siteorigin-panels' ), 'float' ),
			'parallax-scale'  => self::control( __( 'Image scale', 'siteorigin-panels' ), 'float' ),
		);
		$content = array(
			'copy-content' => self::control(
				__( 'Keep a readable copy in post content', 'siteorigin-panels' ),
				'checkbox',
				__( 'When saving a classic layout, also store its content for feeds, search and visitors if Page Builder is deactivated.', 'siteorigin-panels' )
			),
			'copy-styles'  => self::control( __( 'Include layout styles in the copy', 'siteorigin-panels' ) ),
		);
		return array(
			'general' => array(
				'title'  => __( 'General', 'siteorigin-panels' ),
				'fields' => $general,
			),
			'widgets' => array(
				'title'  => __( 'Widgets', 'siteorigin-panels' ),
				'fields' => $widgets,
			),
			'layout'  => array(
				'title'  => __( 'Layout', 'siteorigin-panels' ),
				'fields' => $layout,
			),
			'motion'  => array(
				'title'  => __( 'Motion', 'siteorigin-panels' ),
				'fields' => $motion,
			),
			'content' => array(
				'title'  => __( 'Content', 'siteorigin-panels' ),
				'fields' => $content,
			),
		);
	}

	public static function clean( array $input, array $groups, array $stored ): array {
		foreach ( $groups as $group ) {
			foreach ( $group['fields'] ?? array() as $key => $field ) {
				// Hidden inputs distinguish cleared switches from missing or truncated form fields.
				if ( ! array_key_exists( $key, $input ) ) {
					continue;
				}
				$value   = $input[ $key ];
				$kind    = $field['type'] ?? '';
				$options = (array) ( $field['options'] ?? array() );
				if ( $kind === 'select_multi' && is_array( $value ) ) {
					$stored[ $key ] = array_keys( array_intersect_key( $options, array_filter( $value ) ) );
					continue;
				}
				if ( ! is_scalar( $value ) ) {
					continue;
				}
				switch ( $kind ) {
					case 'checkbox':
						$stored[ $key ] = rest_sanitize_boolean( $value );
						break;
					case 'select':
						if ( array_key_exists( $value, $options ) ) {
							$stored[ $key ] = (string) $value;
						}
						break;
					case 'text':
						$stored[ $key ] = sanitize_text_field( $value );
						break;
					case 'html':
						$stored[ $key ] = force_balance_tags( wp_kses_post( $value ) );
						break;
					case 'number':
					case 'float':
						if ( $value === '' && ( $field['allow_empty'] ?? ( Settings::defaults()[ $key ] ?? '' ) === '' ) ) {
							$stored[ $key ] = '';
						} elseif ( is_numeric( $value ) && is_finite( (float) $value ) ) {
							$numeric = $kind === 'number' ? (int) $value : (float) $value;
							if ( in_array( $key, array( 'mobile-width', 'tablet-width' ), true ) ) {
								$numeric = max( 320, min( 10000, $numeric ) );
							}
							$stored[ $key ] = $numeric;
						}
						break;
				}
			}
		}
		return $stored;
	}

	public static function links( $links ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}
		unset( $links['edit'] );
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift(
				$links,
				'<a href="' . esc_url( admin_url( 'options-general.php?page=siteorigin_panels' ) ) . '">' .
				esc_html__( 'Settings', 'siteorigin-panels' ) . '</a>'
			);
		}
		$links[] = '<a href="https://siteorigin.com/thread/">' . esc_html__( 'Support', 'siteorigin-panels' ) . '</a>';
		if ( Plugin::display_premium_teaser() ) {
			$links[] = '<a href="' . esc_url( Plugin::premium_url() ) . '">' . esc_html__( 'Premium add-ons', 'siteorigin-panels' ) . '</a>';
		}
		return $links;
	}

	public static function assets() {
		wp_enqueue_style( 'so-panels-preferences', siteorigin_panels_url( 'assets/preferences.css' ), array(), SITEORIGIN_PANELS_VERSION );
		wp_enqueue_script( 'so-panels-preferences', siteorigin_panels_url( 'assets/preferences.js' ), array(), SITEORIGIN_PANELS_VERSION, true );
	}

	public static function render( Settings $settings ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$groups = array_filter(
			$settings->fields,
			static function ( $group ) {
				return ! empty( $group['fields'] );
			}
		);
		echo '<div class="wrap so-preferences" data-so-preferences><header class="so-pref-heading"><h1 class="wp-heading-inline">',
			esc_html__( 'Page Builder settings', 'siteorigin-panels' ), '</h1><input hidden type="search" aria-label="',
			esc_attr__( 'Search settings', 'siteorigin-panels' ), '" placeholder="', esc_attr__( 'Search settings', 'siteorigin-panels' ),
			'"></header><hr class="wp-header-end">';
		if ( $settings->settings_saved ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>', esc_html__( 'Settings saved.', 'siteorigin-panels' ), '</p></div>';
		}
		echo '<div class="so-pref-main"><nav aria-label="', esc_attr__( 'Settings sections', 'siteorigin-panels' ), '">';
		foreach ( $groups as $id => $group ) {
			echo '<a href="#so-', esc_attr( sanitize_title( $id ) ), '">', esc_html( $group['title'] ?? $id ), '</a>';
		}
		echo '</nav><form method="post">';
		wp_nonce_field( 'panels-settings' );
		foreach ( $groups as $id => $group ) {
			echo '<section id="so-', esc_attr( sanitize_title( $id ) ), '"><h2 tabindex="-1">', esc_html( $group['title'] ?? $id ), '</h2>';
			if ( $id === 'layout' ) {
				CssMode::field();
			}
			foreach ( $group['fields'] as $key => $field ) {
				$settings->display_field( $key, $field );
			}
			echo '</section>';
		}
		echo '<div role="status" hidden data-no-results><p>', esc_html__( 'No matching settings. Try another search.', 'siteorigin-panels' ),
			'</p></div><div class="so-pref-footer">';
		submit_button( __( 'Save changes', 'siteorigin-panels' ), 'primary', 'submit', false );
		echo '</div></form></div></div>';
	}

	public static function field( $key, array $field, $current ) {
		$id          = 'so-pref-' . sanitize_html_class( $key );
		$name        = 'panels_setting[' . $key . ']';
		$type        = $field['type'] ?? 'text';
		$label       = $field['label'] ?? $key;
		$description = $field['description'] ?? '';
		$extra       = $description ? ' aria-describedby="' . esc_attr( $id . '-hint' ) . '"' : '';
		if ( $key === 'installer' ) {
			$current = get_option( 'siteorigin_installer', true );
		}
		$current = $current ?? ( $field['default'] ?? '' );
		echo '<div class="so-pref-row" data-field="', esc_attr( $key ), '">';
		if ( $type === 'select_multi' ) {
			echo '<span id="', esc_attr( $id ), '">', esc_html( $label ), '</span><fieldset aria-labelledby="', esc_attr( $id ), '"', $extra, '>';
			echo '<input type="hidden" name="', esc_attr( $name ), '[_empty]" value="">';
			foreach ( $field['options'] as $value => $title ) {
				echo '<label><input type="checkbox" value="1" name="', esc_attr( $name . '[' . $value . ']' ), '"',
					checked( in_array( $value, (array) $current, true ), true, false ), '> ', esc_html( $title ), '</label>';
			}
			echo '</fieldset>';
		} else {
			$common  = ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $extra;
			$current = is_scalar( $current ) ? $current : '';
			echo '<label for="', esc_attr( $id ), '">', esc_html( $label ), '</label>';
			if ( $type === 'select' ) {
				echo '<select', $common, '>';
				foreach ( $field['options'] as $value => $title ) {
					echo '<option value="', esc_attr( $value ), '"', selected( $current, $value, false ), '>', esc_html( $title ), '</option>';
				}
				echo '</select>';
			} elseif ( $type === 'checkbox' ) {
				echo '<div><input type="hidden" name="', esc_attr( $name ), '" value="0"><input type="checkbox" value="1"', $common,
					checked( (bool) $current, true, false ), '></div>';
			} else {
				$kind = in_array( $type, array( 'float', 'number' ), true ) ? 'number' : 'text';
				echo '<input type="', $kind, '"', $common, $type === 'float' ? ' step="any"' : '', ' value="', esc_attr( $current ), '">';
			}
		}
		if ( $description ) {
			echo '<p id="', esc_attr( $id . '-hint' ), '" class="description">', wp_kses_post( $description ), '</p>';
		}
		echo '</div>';
	}
}
