<?php
namespace SiteOrigin\Panels;

final class StyleFields {
	public static function single(): self {
		static $fields;
		return $fields ?? ($fields = new self());
	}

	public static function register() {
		foreach (['row', 'cell', 'widget'] as $scope) {
			add_filter("siteorigin_panels_{$scope}_style_fields", function ($fields) use ($scope) {
				return (array) $fields + self::definitions($scope);
			}, 5);
		}
	}

	public static function groups(string $scope, $id, array $args = []): array {
		$labels = [
			'layout' => __('Layout', 'siteorigin-panels'),
			'design' => __('Design', 'siteorigin-panels'),
			'tablet_layout' => __('Tablet', 'siteorigin-panels'),
			'mobile_layout' => __('Mobile', 'siteorigin-panels'),
			'attributes' => __('Attributes', 'siteorigin-panels'),
			'theme' => __('Theme', 'siteorigin-panels'),
		];
		$result = [];
		foreach ($labels as $key => $label) {
			$result[$key] = ['name' => $label, 'priority' => count($result) * 10 + 10];
		}
		$result = apply_filters("siteorigin_panels_{$scope}_style_groups", $result, $id, $args);
		return (array) apply_filters('siteorigin_panels_general_style_groups', $result, $id, $args);
	}

	public static function fields(string $scope, $id, array $args = []): array {
		$args += ['type' => $scope, 'section' => $scope];
		$fields = apply_filters("siteorigin_panels_{$scope}_style_fields", [], $id, $args);
		$fields = apply_filters('siteorigin_panels_general_style_fields', $fields, $id, $args);
		foreach ((array) $fields as $key => $field) {
			if (!is_array($field)) {
				unset($fields[$key]);
				continue;
			}
			$fields[$key] += ['group' => 'theme','label' => $field['name'] ?? $key, 'type' => 'text'];
		}
		return (array) $fields;
	}

	public static function definitions(string $scope): array {
		$result = [];
		$put = function ($id, $label, $group, $type = 'measurement', $more = []) use (&$result) {
			$result[$id] = $more + [
				'name' => $label, 'label' => $label, 'type' => $type, 'group' => $group,
				'priority' => 5 * count($result) + 5,
			];
		};
		$box = ['multiple' => true];
		$align = [
			'flex-start' => __('Top', 'siteorigin-panels'),
			'center' => __('Center', 'siteorigin-panels'),
			'flex-end' => __('Bottom', 'siteorigin-panels'),
			'stretch' => __('Stretch', 'siteorigin-panels'),
		];
		if ($scope === 'row') {
			$put('gutter', __('Column gap', 'siteorigin-panels'), 'layout');
			$put('bottom_margin', __('Bottom margin', 'siteorigin-panels'), 'layout');
			$put('cell_alignment', __('Column alignment', 'siteorigin-panels'), 'layout', 'select', ['options' => ['' => __('Default', 'siteorigin-panels')] + $align]);
			$put('row_stretch', __('Row width', 'siteorigin-panels'), 'layout', 'select', ['options' => [
				'' => __('Standard', 'siteorigin-panels'), 'full' => __('Full width background', 'siteorigin-panels'),
				'full-width-stretch' => __('Full width content', 'siteorigin-panels'),
			]]);
			$put('full_height', __('Full height', 'siteorigin-panels'), 'layout', 'checkbox');
			$put('cell_class', __('Column CSS class', 'siteorigin-panels'), 'attributes', 'text');
			$put('collapse_behaviour', __('Stack columns', 'siteorigin-panels'), 'mobile_layout', 'select', ['options' => [
				'' => __('Automatically', 'siteorigin-panels'), 'no_collapse' => __('Keep columns side by side', 'siteorigin-panels'),
			]]);
			$put('collapse_order', __('Column order', 'siteorigin-panels'), 'mobile_layout', 'select', ['options' => [
				'' => __('Default', 'siteorigin-panels'), 'left-top' => __('Left first', 'siteorigin-panels'), 'right-top' => __('Right first', 'siteorigin-panels'),
			]]);
			$put('mobile_cell_margin', __('Column gap', 'siteorigin-panels'), 'mobile_layout');
			$put('mobile_bottom_margin', __('Bottom margin', 'siteorigin-panels'), 'mobile_layout');
			$put('tablet_bottom_margin', __('Bottom margin', 'siteorigin-panels'), 'tablet_layout');
		}
		if ($scope === 'cell') {
			$put('vertical_alignment', __('Vertical alignment', 'siteorigin-panels'), 'layout', 'select', ['options' => ['auto' => __('Auto', 'siteorigin-panels')] + $align]);
		}
		foreach (['' => 'layout','tablet_' => 'tablet_layout','mobile_' => 'mobile_layout'] as $prefix => $group) {
			$put($prefix . 'padding', __('Padding', 'siteorigin-panels'), $group, 'measurement', $box);
			if ($scope === 'widget') {
				$put($prefix . 'margin', __('Margin', 'siteorigin-panels'), $group, 'measurement', $box);
			}
		}
		foreach ([
			'background' => __('Background color', 'siteorigin-panels'),
			'font_color' => __('Text color', 'siteorigin-panels'),
			'heading_color' => __('Heading color', 'siteorigin-panels'),
			'link_color' => __('Link color', 'siteorigin-panels'),
			'link_color_hover' => __('Link hover color', 'siteorigin-panels'),
			'border_color' => __('Border color', 'siteorigin-panels'),
		] as $key => $name) {
			$put($key, $name, 'design', 'color');
		}
		$put('background_image_attachment', __('Background image', 'siteorigin-panels'), 'design', 'image');
		$put('background_image_alt', __('Image description', 'siteorigin-panels'), 'design', 'text');
		$sizes = array_unique(array_merge(['full'], get_intermediate_image_sizes()));
		$put('background_image_size', __('Image size', 'siteorigin-panels'), 'design', 'select', ['options' => ['full' => __('Full', 'siteorigin-panels')] + array_combine($sizes, $sizes)]);
		$put('background_display', __('Image position', 'siteorigin-panels'), 'design', 'select', ['options' => [
			'tile' => __('Tile', 'siteorigin-panels'), 'cover' => __('Cover', 'siteorigin-panels'), 'contain' => __('Contain', 'siteorigin-panels'),
			'center' => __('Center', 'siteorigin-panels'), 'fixed' => __('Fixed', 'siteorigin-panels'), 'parallax' => __('Parallax', 'siteorigin-panels'),
		]]);
		$put('background_image_opacity', __('Image opacity', 'siteorigin-panels'), 'design', 'slider', ['min' => 0, 'max' => 100, 'default' => 100]);
		$put('border_thickness', __('Border width', 'siteorigin-panels'), 'design', 'measurement', $box);
		$put('border_radius', __('Corner radius', 'siteorigin-panels'), 'design', 'measurement', $box);
		foreach (['box_shadow' => __('Shadow', 'siteorigin-panels'), 'box_shadow_hover' => __('Hover shadow', 'siteorigin-panels')] as $key => $name) {
			$put($key, $name, 'design', 'toggle', ['fields' => [
				'color' => ['type' => 'color', 'label' => __('Color', 'siteorigin-panels')],
				'inset' => ['type' => 'checkbox', 'label' => __('Inset', 'siteorigin-panels')],
				'offset_horizontal' => ['type' => 'measurement', 'label' => __('Horizontal offset', 'siteorigin-panels')],
				'offset_vertical' => ['type' => 'measurement', 'label' => __('Vertical offset', 'siteorigin-panels')],
				'blur' => ['type' => 'measurement', 'label' => __('Blur', 'siteorigin-panels')],
				'spread' => ['type' => 'measurement', 'label' => __('Spread', 'siteorigin-panels')],
			]]);
		}
		$put('id', __('HTML ID', 'siteorigin-panels'), 'attributes', 'text');
		$put('class', __('CSS classes', 'siteorigin-panels'), 'attributes', 'text');
		$put($scope . '_css', __('CSS declarations', 'siteorigin-panels'), 'attributes', 'code');
		$put('mobile_css', __('Mobile CSS', 'siteorigin-panels'), 'attributes', 'code');
		return $result;
	}
}
