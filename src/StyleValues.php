<?php
namespace SiteOrigin\Panels;

/**
 * The three public style locations use a flat namespace, including toggle
 * children. Unregistered keys may belong to a temporarily inactive add-on.
 */
trait StyleValues {
	private $migrationObserver;

	public function observe_next_sanitize_all( $observer ) {
		$this->migrationObserver = is_callable( $observer ) ? $observer : null;
	}

	public function measurements_list() {
		return (array) apply_filters(
			'siteorigin_panels_style_get_measurements_list',
			explode( ' ', 'px % in cm mm em ex pt pc rem vw vh vmin vmax ch lh svh lvh dvh svw lvw dvw cqw' )
		);
	}

	/** Visit only style owners. A widget can have its own unrelated "style" option. */
	private function owners( $doc, callable $edit ) {
		if ( ! is_array( $doc ) ) {
			return $doc;
		}
		foreach ( array(
			'grids'      => 'row',
			'grid_cells' => 'cell',
			'widgets'    => 'widget',
		) as $key => $scope ) {
			if ( ! is_array( $doc[ $key ] ?? null ) ) {
				continue;
			}
			foreach ( $doc[ $key ] as $i => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				if ( $scope !== 'widget' ) {
					$doc[ $key ][ $i ] = $edit( $item, $scope );
				} elseif ( is_array( $item['panels_info'] ?? null ) ) {
					$doc[ $key ][ $i ]['panels_info'] = $edit( $item['panels_info'], $scope );
				} elseif ( is_array( $item['info'] ?? null ) && isset( $item['info']['class'], $item['info']['grid'], $item['info']['cell'] ) ) {
					$doc[ $key ][ $i ]['info'] = $edit( $item['info'], $scope );
				}
			}
		}
		return $doc;
	}

	public function remove_invalid_styles( $panels_data ) {
		return $this->owners(
			$panels_data,
			static function ( $owner ) {
				if ( ! is_array( $owner['style'] ?? null ) ) {
					unset( $owner['style'] );
				}
				return $owner;
			}
		);
	}

	public function convert_data( $panels_data ) {
		if ( is_array( $panels_data ) && is_array( $panels_data['grids'] ?? null ) ) {
			foreach ( $panels_data['grids'] as $i => $row ) {
				if ( is_array( $row ) && is_string( $row['style'] ?? null ) && $row['style'] !== '' ) {
					$panels_data['grids'][ $i ]['style'] = array( $row['style'] );
				}
			}
		}
		return $panels_data;
	}

	public function migrate_box_shadow( $color, $opacity ) {
		if ( ! is_numeric( $opacity ) || ! is_string( $color ) || ! preg_match( '/^#?([a-f0-9]{3}|[a-f0-9]{6})\z/i', $color, $parts ) ) {
			return $color;
		}
		$rgb   = Color::hex2rgb( '#' . $parts[1] );
		$alpha = max( 0, min( 1, (float) $opacity / 100 ) );
		return 'rgba(' . implode( ',', $rgb ) . ',' . $alpha . ')';
	}

	public function style_migration( $style, $post_id, $type, $args ) {
		if ( ! is_array( $style ) ) {
			return $style;
		}
		if ( ( $style['background_display'] ?? null ) === 'parallax-original' ) {
			$style['background_display'] = 'parallax';
		}
		foreach ( array( 'box_shadow', 'box_shadow_hover' ) as $base ) {
			$key     = $base . '_color';
			$opacity = $base . '_opacity';
			if ( isset( $style[ $key ], $style[ $opacity ] ) ) {
				$rgba = $this->migrate_box_shadow( $style[ $key ], $style[ $opacity ] );
				if ( $rgba !== $style[ $key ] ) {
					$style[ $key ] = $rgba;
					unset( $style[ $opacity ] );
				}
			}
		}
		if ( in_array( $style['row_stretch'] ?? null, array( 'full-stretched', 'full-stretched-padded' ), true ) ) {
			foreach ( array( 'padding', 'tablet_padding', 'mobile_padding' ) as $field ) {
				Styles::full_width_stretched_legacy_padding( $style, $field );
			}
			$style['row_stretch'] = 'full-width-stretch';
		}
		return $style;
	}

	public function panels_data_migrations( $panels_data ) {
		return $this->owners(
			$panels_data,
			function ( $owner, $type ) {
				if ( is_array( $owner['style'] ?? null ) && $owner['style'] ) {
					$owner['style'] = $this->style_migration( $owner['style'], 0, $type, array() );
				}
				return $owner;
			}
		);
	}

	public function sanitize_all( $panels_data ) {
		$report                  = func_get_args()[1] ?? null;
		$watch                   = $this->migrationObserver;
		$this->migrationObserver = null;
		$migrated                = apply_filters( 'siteorigin_panels_data_migration', $panels_data );
		if ( $report ) {
			$report->snapshot( $migrated );
		}
		if ( $watch ) {
			$watch( $migrated );
		}
		$registry = array();
		return $this->owners(
			$migrated,
			function ( $owner, $scope ) use ( &$registry ) {
				if ( is_string( $owner['label'] ?? null ) ) {
					$owner['label'] = sanitize_text_field( $owner['label'] );
				}
				if ( ! is_array( $owner['style'] ?? null ) ) {
					unset( $owner['style'] );
				} elseif ( $owner['style'] ) {
					if ( ! isset( $registry[ $scope ] ) ) {
						$registry[ $scope ] = self::registry( $scope );
					}
					$owner['style'] = $this->values( $owner['style'], $registry[ $scope ] );
				}
				return $owner;
			}
		);
	}

	/** Loading the field registry may itself enqueue editor assets. Do it at most once per section and save. */
	private static function registry( string $section ): array {
		$fields = apply_filters( "siteorigin_panels_{$section}_style_fields", array(), false, false );
		return (array) apply_filters( 'siteorigin_panels_general_style_fields', $fields, false, false );
	}

	public function sanitize_style_fields( $section, $styles, $sub_field = array() ) {
		if ( ! is_array( $styles ) ) {
			return array();
		}
		$fields = $sub_field ?: self::registry( $section );
		return $this->values( $styles, (array) $fields, $sub_field ? $section . '_' : '' );
	}

	private function values( array $styles, array $fields, string $prefix = '', int $depth = 0 ): array {
		$next = $styles;
		if ( $depth > 16 ) {
			return $next;
		}
		foreach ( $fields as $name => $definition ) {
			$key  = $prefix . $name;
			$type = $definition['type'] ?? '';
			if ( ! is_string( $type ) || $type === '' ) {
				continue;
			}
			if ( $type === 'toggle' && is_array( $definition['fields'] ?? null ) ) {
				$next = $this->values( $next, $definition['fields'], $key . '_', $depth + 1 );
			}
			if ( $type === 'image' && isset( $styles[ $key . '_fallback' ] ) ) {
				$url = $styles[ $key . '_fallback' ];
				// The former editor used the literal "false" for a missing URL.
				if ( $key === 'background_image_attachment' && ( $url === 'false' || $url === '0' ) ) {
					$url = '';
				}
				$next[ $key . '_fallback' ] = is_string( $url ) && $url !== '' ? esc_url_raw( $url ) : false;
			}
			if ( ! isset( $styles[ $key ] ) || $styles[ $key ] === '' ) {
				continue;
			}
			$value = $styles[ $key ];
			switch ( $type ) {
				case 'number':
				case 'slider':
					if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
						unset( $next[ $key ] );
						break;
					}
					$lower        = (float) ( $definition['min'] ?? -INF );
					$upper        = (float) ( $definition['max'] ?? INF );
					$next[ $key ] = max( $lower, min( $upper, $value + 0 ) );
					break;
				case 'checkbox':
				case 'toggle':
					$next[ $key ] = ! empty( $value ) && $value !== 'false' ? true : '';
					break;
				case 'measurement':
					$clean = Styles::length( $value );
					if ( $clean === '' && is_string( $value ) && preg_match( '/^(-?\d+(?:\.\d+)?)\s*([a-z%]+)\z/i', $value, $pieces ) && in_array( $pieces[2], $this->measurements_list(), true ) ) {
						$clean = $pieces[1] . $pieces[2];
					}
					$next[ $key ] = $clean;
					break;
				case 'color':
					$next[ $key ] = Styles::color( $value );
					break;
				case 'url':
					$next[ $key ] = is_string( $value ) ? esc_url_raw( $value ) : '';
					break;
				case 'image':
					// Text sanitization strips percent escapes from an encoded path.
					if ( $key === 'background_image_attachment' && Styles::externalImage( $value ) ) {
						$next[ $key ] = $value;
						break;
					}
					$next[ $key ] = is_int( $value ) ? $value : ( is_string( $value ) ? sanitize_text_field( $value ) : false );
					break;
				case 'multi-select':
					$selected = array();
					foreach ( (array) $value as $item ) {
						if ( ( is_string( $item ) || is_int( $item ) ) && isset( $definition['options'][ $item ] ) ) {
							$selected[ $item ] = $item;
						}
					}
					$next[ $key ] = $selected;
					break;
				case 'radio':
				case 'select':
					if ( ! is_scalar( $value ) || ( ! empty( $definition['options'] ) && ! array_key_exists( (string) $value, $definition['options'] ) ) ) {
						unset( $next[ $key ] );
					}
					break;
				default:
					$next[ $key ] = apply_filters( 'siteorigin_panels_style_field_sanitize_' . $type, $value, $key, $definition, $styles, $prefix !== '' ? $fields : array() );
					$result       = apply_filters( 'siteorigin_panels_style_field_sanitize_all_' . $type, $next, $next[ $key ], $key, $definition, $styles );
					if ( is_array( $result ) ) {
						$next = $result;
					}
			}
		}
		return $next;
	}
}
