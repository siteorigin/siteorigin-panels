<?php
namespace SiteOrigin\Panels;

/** Keep the existing option names, including read-through for pre-2.0 sites. */
final class Settings {
	const OPTION = 'siteorigin_panels_settings';
	private $values;

	public static function single(): self {
		static $instance;
		return $instance ?? ($instance = new self());
	}

	public static function defaults(): array {
		return [
			'post-types' => ['page','post'],
			'use-classic' => true,
			'load-on-attach' => false,
			'layout-block-default-mode' => 'preview',
			'layout-block-quick-add' => true,
			'live-editor-quick-link' => true,
			'live-editor-quick-link-close-after' => true,
			'admin-post-state' => true,
			'admin-widget-count' => false,
			'instant-open-widgets' => true,
			'copy-content' => true,
			'copy-styles' => false,
			'home-page' => false,
			'home-page-default' => false,
			'home-template' => 'home-panels.php',
			'title-html' => '<h3 class="widget-title">{{title}}</h3>',
			'add-widget-class' => true,
			'bundled-widgets' => false,
			'recommended-widgets' => true,
			'responsive' => true,
			'legacy-layout' => 'auto',
			'tablet-layout' => false,
			'tablet-width' => 1024,
			'mobile-width' => 780,
			'margin-bottom' => 30,
			'margin-bottom-last-row' => false,
			'margin-sides' => 30,
			'mobile-cell-margin' => 30,
			'widget-mobile-margin-bottom' => '',
			'row-mobile-margin-bottom' => '',
			'display-empty-rows-with-background' => false,
			'full-width-container' => 'body',
			'inline-styles' => false,
			'output-css-header' => 'auto',
			'parallax-type' => 'modern',
			'parallax-mobile' => false,
			'parallax-motion' => '',
			'parallax-delay' => 0.4,
			'parallax-scale' => 1.2,
			'sidebars-emulator' => true,
			'affiliate-id' => false,
			'display-teaser' => true,
			'display-learn' => true,
		];
	}

	public function get($key = '') {
		if ($this->values === null) {
			$options = get_option(self::OPTION, null);
			if (!is_array($options)) {
				$options = (array) get_option('siteorigin_panels_display', []);
				$types = get_option('siteorigin_panels_post_types');
				if (is_array($types) && $types) {
					$options['post-types'] = $types;
				}
			}
			$support = get_theme_support('siteorigin-panels');
			$theme = is_array($support) && is_array($support[0] ?? null) ? $support[0] : [];
			$this->values = self::defaults();
			$base = (array) apply_filters('siteorigin_panels_settings_defaults', $this->values);
			$this->values = array_replace($this->values, $base, $theme, $options);
			$this->values = (array) apply_filters('siteorigin_panels_settings', $this->values) + self::defaults();
		}
		return $key === '' ? $this->values : ($this->values[$key] ?? null);
	}

	public function clear_cache() {
		$this->values = null;
	}

	public function set($key, $value) {
		$this->get();
		$this->values[$key] = $value;
	}

	public function types(): array {
		$types = (array) apply_filters('siteorigin_panels_settings_enabled_post_types', (array) $this->get('post-types'));
		return array_values(array_filter($types, 'post_type_exists'));
	}

	public function settings_defaults($defaults) {
		return (array) $defaults + self::defaults();
	}

	public function get_post_types() {
		return get_post_types(['show_ui' => true], 'objects');
	}

	public static function width(string $device): int {
		$raw = self::single()->get($device . '-width');
		return is_numeric($raw) && $raw > 0 ? min(10000, (int) $raw) : self::defaults()[$device . '-width'];
	}
}
