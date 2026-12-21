<?php
namespace SiteOrigin\Panels;

final class StyleFields {
	use StyleValues;
	use StyleForms;

	public static function single(): self {
		static $fields;
		if ( ! isset( $fields ) ) {
			$fields = new self();
		}
		return $fields;
	}

	/** Apply the extension migration once at the document boundary, never on a preview. */
	public static function forSave( array $document, bool $restrict = false, $report = null ): array {
		$normalized = self::single()->sanitize_all( $document, $report );
		$valid      = Layout::forWrite( $normalized, $document );
		if ( ! $valid ) {
			throw new \InvalidArgumentException( __( 'A style extension returned an incomplete layout. The saved document was kept.', 'siteorigin-panels' ) );
		}
		if ( $valid !== $document && ( $restrict || ! current_user_can( 'unfiltered_html' ) ) ) {
			$valid = self::cleanChanges( $document, $valid );
		}
		if ( $report ) {
			$report->snapshot( $valid );
		}
		return $valid;
	}

	private static function cleanChanges( $before, $after, int $depth = 0 ) {
		if ( ! is_array( $after ) || ! is_array( $before ) || $depth > 64 ) {
			return Widgets::clean( $after );
		}
		foreach ( $after as $key => $value ) {
			if ( $value !== ( $before[ $key ] ?? null ) ) {
				$after[ $key ] = self::cleanChanges( $before[ $key ] ?? null, $value, $depth + 1 );
			}
		}
		return $after;
	}

	public static function register() {
		$controls = self::single();
		add_action( 'wp_ajax_so_panels_style_form', array( $controls, 'action_style_form' ) );
		add_filter( 'siteorigin_panels_data', array( $controls, 'convert_data' ) );
		add_filter( 'siteorigin_panels_prebuilt_layout', array( $controls, 'convert_data' ) );
		add_filter( 'siteorigin_panels_general_current_styles', array( $controls, 'style_migration' ), 10, 4 );
		add_filter( 'siteorigin_panels_data_migration', array( $controls, 'panels_data_migrations' ) );
		foreach ( array( 'row', 'cell', 'widget' ) as $scope ) {
			add_filter(
				"siteorigin_panels_{$scope}_style_fields",
				function ( $fields ) use ( $scope ) {
					return (array) $fields + self::definitions( $scope );
				},
				5
			);
		}
	}

	public static function groups( string $scope, $id, array $args = array() ): array {
		$labels = array(
			'layout'        => __( 'Layout', 'siteorigin-panels' ),
			'design'        => __( 'Design', 'siteorigin-panels' ),
			'tablet_layout' => __( 'Tablet', 'siteorigin-panels' ),
			'mobile_layout' => __( 'Mobile', 'siteorigin-panels' ),
			'attributes'    => __( 'Attributes', 'siteorigin-panels' ),
			'theme'         => __( 'Theme', 'siteorigin-panels' ),
		);
		$result = array();
		foreach ( $labels as $key => $label ) {
			$result[ $key ] = array(
				'name'     => $label,
				'priority' => count( $result ) * 10 + 10,
			);
		}
		$result = apply_filters( "siteorigin_panels_{$scope}_style_groups", $result, $id, $args );
		return (array) apply_filters( 'siteorigin_panels_general_style_groups', $result, $id, $args );
	}

	public static function fields( string $scope, $id, array $args = array() ): array {
		$args  += array(
			'type'    => $scope,
			'section' => $scope,
		);
		$fields = apply_filters( "siteorigin_panels_{$scope}_style_fields", array(), $id, $args );
		$fields = apply_filters( 'siteorigin_panels_general_style_fields', $fields, $id, $args );
		foreach ( (array) $fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				unset( $fields[ $key ] );
				continue;
			}
			$fields[ $key ] += array(
				'group' => 'theme',
				'label' => $field['name'] ?? $key,
				'type'  => 'text',
			);
		}
		return (array) $fields;
	}

	public static function definitions( string $scope ): array {
		$result = array();
		$put    = function ( $id, $label, $group, $type = 'measurement', $more = array() ) use ( &$result ) {
			$result[ $id ] = $more + array(
				'name'     => $label,
				'label'    => $label,
				'type'     => $type,
				'group'    => $group,
				'priority' => 5 * count( $result ) + 5,
			);
		};
		$box    = array( 'multiple' => true );
		$align  = array(
			'flex-start' => __( 'Top', 'siteorigin-panels' ),
			'center'     => __( 'Center', 'siteorigin-panels' ),
			'flex-end'   => __( 'Bottom', 'siteorigin-panels' ),
			'stretch'    => __( 'Stretch', 'siteorigin-panels' ),
		);
		if ( $scope === 'row' ) {
			$put( 'gutter', __( 'Column gap', 'siteorigin-panels' ), 'layout' );
			$put( 'bottom_margin', __( 'Bottom margin', 'siteorigin-panels' ), 'layout' );
			if ( siteorigin_panels_setting( 'legacy-layout' ) !== 'always' ) {
				$put( 'cell_alignment', __( 'Column alignment', 'siteorigin-panels' ), 'layout', 'select', array( 'options' => array( '' => __( 'Default', 'siteorigin-panels' ) ) + $align ) );
			}
			$put(
				'row_stretch',
				__( 'Row width', 'siteorigin-panels' ),
				'layout',
				'select',
				array(
					'options' => array(
						''                   => __( 'Standard', 'siteorigin-panels' ),
						'full'               => __( 'Full width background', 'siteorigin-panels' ),
						'full-width-stretch' => __( 'Full width content', 'siteorigin-panels' ),
					),
				)
			);
			$put( 'full_height', __( 'Full height', 'siteorigin-panels' ), 'layout', 'checkbox' );
			$put( 'cell_class', __( 'Column CSS class', 'siteorigin-panels' ), 'attributes', 'text' );
			$put(
				'collapse_behaviour',
				__( 'Stack columns', 'siteorigin-panels' ),
				'mobile_layout',
				'select',
				array(
					'options' => array(
						''            => __( 'Automatically', 'siteorigin-panels' ),
						'no_collapse' => __( 'Keep columns side by side', 'siteorigin-panels' ),
					),
				)
			);
			$put(
				'collapse_order',
				__( 'Column order', 'siteorigin-panels' ),
				'mobile_layout',
				'select',
				array(
					'options' => array(
						''          => __( 'Default', 'siteorigin-panels' ),
						'left-top'  => __( 'Left first', 'siteorigin-panels' ),
						'right-top' => __( 'Right first', 'siteorigin-panels' ),
					),
				)
			);
			$put( 'mobile_cell_margin', __( 'Column gap', 'siteorigin-panels' ), 'mobile_layout' );
			$put( 'mobile_bottom_margin', __( 'Bottom margin', 'siteorigin-panels' ), 'mobile_layout' );
			$put( 'tablet_bottom_margin', __( 'Bottom margin', 'siteorigin-panels' ), 'tablet_layout' );
		}
		if ( $scope === 'cell' ) {
			if ( siteorigin_panels_setting( 'legacy-layout' ) !== 'always' ) {
				$put( 'vertical_alignment', __( 'Vertical alignment', 'siteorigin-panels' ), 'layout', 'select', array( 'options' => array( 'auto' => __( 'Auto', 'siteorigin-panels' ) ) + $align ) );
			}
		}
		foreach ( array(
			''        => 'layout',
			'tablet_' => 'tablet_layout',
			'mobile_' => 'mobile_layout',
		) as $prefix => $group ) {
			$put( $prefix . 'padding', __( 'Padding', 'siteorigin-panels' ), $group, 'measurement', $box );
			if ( $scope === 'widget' ) {
				$put( $prefix . 'margin', __( 'Margin', 'siteorigin-panels' ), $group, 'measurement', $box );
			}
		}
		foreach ( array(
			'background'       => __( 'Background color', 'siteorigin-panels' ),
			'font_color'       => __( 'Text color', 'siteorigin-panels' ),
			'link_color'       => __( 'Link color', 'siteorigin-panels' ),
			'link_color_hover' => __( 'Link hover color', 'siteorigin-panels' ),
			'border_color'     => __( 'Border color', 'siteorigin-panels' ),
		) as $key => $name ) {
			$put( $key, $name, 'design', 'color' );
		}
		if ( $scope !== 'row' ) {
			$result['link_color_hover']['priority'] = 17;
			$result['heading_color']                = array(
				'name'     => __( 'Heading Color', 'siteorigin-panels' ),
				'type'     => 'color',
				'group'    => 'design',
				'priority' => 18,
			);
		}
		$put( 'background_image_attachment', __( 'Background image', 'siteorigin-panels' ), 'design', 'image' );
		$put( 'background_image_alt', __( 'Image description', 'siteorigin-panels' ), 'design', 'text' );
		$put( 'background_image_size', __( 'Image size', 'siteorigin-panels' ), 'design', 'image_size', array( 'options' => self::sizeLabels() ) );
		$put(
			'background_display',
			__( 'Image position', 'siteorigin-panels' ),
			'design',
			'select',
			array(
				'options' => array(
					'tile'     => __( 'Tile', 'siteorigin-panels' ),
					'cover'    => __( 'Cover', 'siteorigin-panels' ),
					'contain'  => __( 'Contain', 'siteorigin-panels' ),
					'center'   => __( 'Center', 'siteorigin-panels' ),
					'fixed'    => __( 'Fixed', 'siteorigin-panels' ),
					'parallax' => __( 'Parallax', 'siteorigin-panels' ),
				),
			)
		);
		$put(
			'background_image_opacity',
			__( 'Image opacity', 'siteorigin-panels' ),
			'design',
			'slider',
			array(
				'min'     => 0,
				'max'     => 100,
				'default' => 100,
			)
		);
		$put( 'border_thickness', __( 'Border width', 'siteorigin-panels' ), 'design', 'measurement', $box );
		$put( 'border_radius', __( 'Corner radius', 'siteorigin-panels' ), 'design', 'measurement', $box );
		foreach ( array(
			'box_shadow'       => __( 'Shadow', 'siteorigin-panels' ),
			'box_shadow_hover' => __( 'Hover shadow', 'siteorigin-panels' ),
		) as $key => $name ) {
			$put(
				$key,
				$name,
				'design',
				'toggle',
				array(
					'fields' => array(
						'color'             => array(
							'type'  => 'color',
							'label' => __( 'Color', 'siteorigin-panels' ),
						),
						'inset'             => array(
							'type'  => 'checkbox',
							'label' => __( 'Inset', 'siteorigin-panels' ),
						),
						'offset_horizontal' => array(
							'type'  => 'measurement',
							'label' => __( 'Horizontal offset', 'siteorigin-panels' ),
						),
						'offset_vertical'   => array(
							'type'  => 'measurement',
							'label' => __( 'Vertical offset', 'siteorigin-panels' ),
						),
						'blur'              => array(
							'type'  => 'measurement',
							'label' => __( 'Blur', 'siteorigin-panels' ),
						),
						'spread'            => array(
							'type'  => 'measurement',
							'label' => __( 'Spread', 'siteorigin-panels' ),
						),
					),
				)
			);
		}
		$put( 'id', __( 'HTML ID', 'siteorigin-panels' ), 'attributes', 'text' );
		$put( 'class', __( 'CSS classes', 'siteorigin-panels' ), 'attributes', 'text' );
		$put( $scope . '_css', __( 'CSS declarations', 'siteorigin-panels' ), 'attributes', 'code' );
		$put( 'mobile_css', __( 'Mobile CSS', 'siteorigin-panels' ), 'attributes', 'code' );
		return $result;
	}
}
