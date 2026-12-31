<?php
namespace SiteOrigin\Panels;

/** Isolate mutable WP_Widget state between editor requests and sibling instances. */
final class Widgets {
	const CALENDARS = array( 'WP_Widget_Calendar', 'WP_Syntex\Polylang\Widgets\Calendar', 'PLL_Widget_Calendar' );

	/** WordPress has used three identity formats for registrations by object. */
	public static function catalogKey( $key, $widget ) {
		// The old factory also received prefixed and regenerated object
		// hashes. Their keys can change on every load, even for one widget.
		if ( is_string( $key ) && strlen( $key ) >= 32 && preg_match( '/[a-f0-9]{32}/', $key ) ) {
			return get_class( $widget );
		}
		if ( function_exists( 'spl_object_id' ) ) {
			$id = spl_object_id( $widget ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.spl_object_idFound -- The function_exists guard handles PHP 7.0 and 7.1.
			if ( $key === $id || $key === 'spl_object_id:' . $id ) {
				return get_class( $widget );
			}
		}
		return $key;
	}

	/** Recognize PHP class spelling for display only. Never autoload a saved name,
	 * replace an exact factory key, or treat a class alias as another widget. */
	public static function displayClass( string $key ): string {
		global $wp_widget_factory;
		if ( isset( $wp_widget_factory->widgets[ $key ] ) ) {
			return $key;
		}
		if ( ! class_exists( $key, false ) ) {
			return MissingWidget::displayClass( $key );
		}
		$name = ( new \ReflectionClass( $key ) )->getName();
		return strcasecmp( $name, $key ) === 0 ? $name : $key;
	}

	public static function registered( $key ) {
		global $wp_widget_factory;
		if ( ( ! is_string( $key ) && ! is_int( $key ) ) || $key === '' ) {
			return null;
		}
		$instances = $wp_widget_factory->widgets ?? array();
		if ( isset( $instances[ $key ] ) && $instances[ $key ] instanceof \WP_Widget ) {
			return $instances[ $key ];
		}
		if ( strcasecmp( (string) $key, 'AMP_Widget_Text' ) === 0 && isset( $instances['WP_Widget_Text'] ) ) {
			// AMP 2 retired its Text subclass. Modern AMP processes core output.
			return $instances['WP_Widget_Text'];
		}
		foreach ( $instances as $instance ) {
			if ( $instance instanceof \WP_Widget && strcasecmp( $key, get_class( $instance ) ) === 0 ) {
				return $instance;
			}
		}
		$declared = self::displayClass( (string) $key );
		if ( in_array( $declared, self::CALENDARS, true ) ) {
			// Polylang unregisters the core widget to supply translated queries.
			// Resolve both directions without changing the stored class.
			foreach ( $instances as $instance ) {
				if ( $instance instanceof \WP_Widget_Calendar && $instance->id_base === 'calendar' ) {
					return $instance;
				}
			}
		}
		// A dormant historic widget can still render stored instances without
		// making it a choice in the picker on a new site.
		return Historic::instance( $declared );
	}

	public static function resolve( $name, array $input = array(), &$resolved = null ) {
		$class = apply_filters( 'siteorigin_panels_widget_class', Layout::widgetClass( $name ) );
		if ( ! is_string( $class ) || $class === '' ) {
			return null;
		}
		$resolved = $class;
		$widget   = apply_filters( 'siteorigin_panels_widget_object', self::registered( $class ), $class, $input );
		return $widget instanceof \WP_Widget ? $widget : null;
	}

	/** The registry uses a single object for many unrelated widget instances. */
	public static function isolated( \WP_Widget $widget, callable $work ) {
		$number  = $widget->number;
		$id      = $widget->id;
		$updated = $widget->updated;
		try {
			return $work();
		} finally {
			$widget->number  = $number;
			$widget->id      = $id;
			$widget->updated = $updated;
		}
	}

	public static function values( array $widget ): array {
		if ( NestedPlacement::hidden( $widget ) ) {
			unset( $widget['info'] );
		}
		unset( $widget['panels_info'] );
		return $widget;
	}

	public static function form( $name, array $values, bool $extensionsOnly = false, bool $providerStatus = false ): array {
		$widget = self::resolve( $name, $values );
		if ( ! $widget ) {
			$notice = sprintf(
				/* translators: %s: Saved widget class. */
				esc_html__( 'Restore the plugin or theme that provides %s to edit this widget again.', 'siteorigin-panels' ),
				'<code>' . esc_html( is_string( $name ) ? $name : '' ) . '</code>'
			);
			$html = '<div class="panels-missing-widget-form"><p>' . $notice . '</p></div>';
			return array(
				'html'   => apply_filters( 'siteorigin_panels_missing_widget_form', $html, $name, $values ),
				'prefix' => '',
			);
		}
		$number = wp_rand( 10000, 9999999 );
		$prefix = 'widget-' . $widget->id_base . '[' . $number . ']';
		$extra  = array();
		if ( $providerStatus && ! $extensionsOnly ) {
			$extra['provider'] = wp_strip_all_tags( (string) $widget->name );
		}
		$html = self::isolated(
			$widget,
			static function () use ( $number, $widget, &$values, $extensionsOnly, &$extra ) {
				$widget->_set( $number );
				$widget->updated = false;
				return Html::capture(
					static function () use ( $widget, &$values, $extensionsOnly, &$extra ) {
						try {
							do_action( 'siteorigin_panels_before_widget_form', $widget, $values );
							$values = apply_filters( 'widget_form_callback', $values, $widget );
							if ( $values !== false ) {
								if ( get_class( $widget ) === 'SiteOrigin_Panels_Widgets_Layout' ) {
									$extra['builderSupports'] = $widget->layout_form( $values, $extensionsOnly );
									$status                   = null;
								} else {
									$status = $extensionsOnly ? null : $widget->form( Compatibility::recentSettings( $widget, $values ) );
								}
								Compatibility::extendForm( $widget, $status, $values );
							}
						} finally {
							do_action( 'siteorigin_panels_after_widget_form', $widget, $values );
						}
					}
				);
			}
		);
		$html = apply_filters( 'siteorigin_panels_widget_form', $html, $name, $values );
		return $extra + array(
			'html'   => $html,
			'prefix' => $prefix,
		);
	}

	/** Recurse through structured input without converting scalar flags to strings. */
	public static function clean( $value, int $level = 0 ) {
		if ( $level > 96 ) {
			throw new \InvalidArgumentException( 'Maximum field depth exceeded.' );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $field => $child ) {
				$value[ $field ] = self::clean( $child, $level + 1 );
			}
			return $value;
		}
		if ( is_string( $value ) ) {
			// A query string is structured data. Running a bare ampersand through
			// KSES here changes the name of the following argument.
			if ( ! preg_match( '/[<>]|&(?:[a-z][a-z0-9]*|#(?:[0-9]+|x[0-9a-f]+));/i', $value ) ) {
				return wp_kses_no_null( $value );
			}
			$clean = wp_kses_post( $value );
			// Some WordPress releases pad decimal entities with zeroes. Preserve
			// their spelling only when padding was the sole change to plain data.
			if ( $clean !== $value && strpos( $value, '&#' ) !== false && strpbrk( $value, '<>' ) === false ) {
				$pattern = '/&#0+([0-9]+);/';
				if ( preg_replace( $pattern, '&#$1;', $clean ) === preg_replace( $pattern, '&#$1;', $value ) ) {
					return $value;
				}
			}
			return $clean;
		}
		if ( is_object( $value ) && get_class( $value ) === 'stdClass' ) {
			return LayoutValues::objectFrom( self::clean( get_object_vars( $value ), $level + 1 ) );
		}
		return is_scalar( $value ) ? $value : null;
	}

	/**
	 * Call update only when the instance is new or changed. Older instances may
	 * contain data a plugin can display but no longer understands how to edit.
	 */
	public static function update( $class, array $input, array $previous, bool $limit, &$resolved = null, bool $stored = false ): array {
		// The Custom Post Type Builder tracks which instances have diverged from
		// a shared template. Core widgets discard options they do not own.
		$edited = self::templateState( $input );
		unset( $input['cpt_widget_edited'], $previous['cpt_widget_edited'] );
		$widget   = self::resolve( $class, $input, $resolved );
		$edited  += AdvancedFields::take( $widget, $input, $previous );
		$options  = self::widgetOptions( $input, $previous );
		$options += self::language( $input, $previous );
		// A conversion creates a fresh instance. There is no old Text instance
		// for core to carry translations from, and Custom HTML rebuilds its fields.
		$translations = $widget && in_array( get_class( $widget ), array( 'WP_Widget_Text', 'WP_Widget_Custom_HTML' ), true );
		if ( $translations ) {
			$locales = array_key_exists( 'languages', $input ) ? $input['languages'] : ( $previous['languages'] ?? null );
			if ( is_array( $locales ) || $locales instanceof \stdClass ) {
				$options['languages'] = self::clean( $locales );
			}
		}
		if ( $class === 'AMP_Widget_Text' && $widget && get_class( $widget ) === 'WP_Widget_Text' && isset( $input['amp'] ) ) {
			$options['amp'] = self::clean( $input['amp'] );
		}
		if ( $limit ) {
			$input = self::clean( $input );
		}
		if ( ! $widget ) {
			return $edited + $input;
		}
		// WordPress can display saved visual Text without automatic paragraphs,
		// but update() enables them on any edit. Preserve only an existing,
		// unchanged pair. Core still sanitizes the text and extensions can
		// override either setting through widget_update_callback below.
		if (
			get_class( $widget ) === 'WP_Widget_Text' &&
			in_array( $input['visual'] ?? null, array( true, 1, '1' ), true ) &&
			in_array( $input['filter'] ?? null, array( false, 0, '0', '' ), true ) &&
			$input['visual'] === ( $previous['visual'] ?? null ) &&
			$input['filter'] === ( $previous['filter'] ?? null )
		) {
			$options['visual'] = $input['visual'];
			$options['filter'] = $input['filter'];
		}
		$input   = self::coreDefaults( $widget, $input );
		$input   = WidgetControls::formInput( $widget, $input, $stored );
		$changed = self::isolated(
			$widget,
			static function () use ( $widget, $input, $previous, $options, $translations ) {
				$updated = $widget instanceof \WP_Widget_Black_Studio_TinyMCE
					? WidgetControls::blackStudioUpdate( $widget, $input, $previous )
					: $widget->update( Compatibility::recentSettings( $widget, $input ), $previous );
				if ( is_array( $updated ) ) {
					// Text starts with the old instance, while other widgets build a
					// fresh one. Give both the current option set before providers
					// validate it. A provider may intentionally remove a value.
					unset( $updated['extended_widget_opts'], $updated['pll_lang'] );
					if ( $translations ) {
						unset( $updated['languages'] );
					}
					$updated = $options + $updated;
				}
				if ( isset( $input['extended_widget_opts'] ) && class_exists( 'WP_Widget_Options' ) ) {
					// Widget Options distinguishes a layout update from a sidebar by this flag.
					$input['siteorigin'] = true;
				}
				return apply_filters( 'widget_update_callback', $updated, $input, $previous, $widget );
			}
		);
		if ( $changed === false ) {
			throw new \InvalidArgumentException( __( 'The widget declined the update.', 'siteorigin-panels' ) );
		}
		if ( ! is_array( $changed ) ) {
			throw new \InvalidArgumentException( __( 'The widget did not return any settings.', 'siteorigin-panels' ) );
		}
		return $edited + ( $limit ? self::clean( $changed ) : $changed );
	}

	/** Retain an existing language when the provider omits its admin-only selector. */
	private static function language( array &$input, array $previous ): array {
		$language = $input['pll_lang'] ?? $previous['pll_lang'] ?? '';
		if ( ! is_string( $language ) || $language === '0' || $language === '' ) {
			unset( $input['pll_lang'] );
			return array();
		}
		if ( function_exists( 'pll_languages_list' ) && $language !== ( $previous['pll_lang'] ?? '' ) &&
			! in_array( $language, (array) pll_languages_list( array( 'fields' => 'slug' ) ), true ) ) {
			unset( $input['pll_lang'] );
			return array();
		}
		$input['pll_lang'] = sanitize_key( $language );
		return array( 'pll_lang' => $input['pll_lang'] );
	}

	/** Core widget updates omit extension fields when a provider is inactive. */
	private static function widgetOptions( array &$input, array $previous ): array {
		$old    = $previous['extended_widget_opts'] ?? null;
		$values = $input['extended_widget_opts'] ?? $old;
		if ( ! is_array( $values ) ) {
			unset( $input['extended_widget_opts'] );
			return array();
		}
		if ( is_array( $values['class'] ?? null ) ) {
			// Never introduce legacy display code from an imported widget form.
			unset( $values['class']['logic'] );
			if ( ! current_user_can( 'edit_theme_options' ) ) {
				unset( $values['class']['logic_snippet_id'] );
				if ( isset( $old['class']['logic_snippet_id'] ) ) {
					$values['class']['logic_snippet_id'] = $old['class']['logic_snippet_id'];
				}
			}
		}
		$input['extended_widget_opts'] = self::clean( $values );
		return array( 'extended_widget_opts' => $input['extended_widget_opts'] );
	}

	/**
	 * Imports often omit the empty fields that a WordPress widget form would
	 * send. Fill only fields read directly by an exact core widget class.
	 */
	private static function coreDefaults( \WP_Widget $widget, array $values ): array {
		$title    = array( 'title' => '' );
		$defaults = array(
			'WP_Widget_Custom_HTML'     => $title + array( 'content' => '' ),
			'WP_Widget_Block'           => array( 'content' => '' ),
			'WP_Widget_Text'            => $title + array( 'text' => '' ),
			'WP_Widget_Archives'        => $title + array(
				'count'    => 0,
				'dropdown' => 0,
			),
			'WP_Widget_Categories'      => $title,
			'WP_Widget_Calendar'        => $title,
			'WP_Widget_Links'           => array(
				'orderby'  => 'name',
				'category' => 0,
			),
			'WP_Widget_Meta'            => $title,
			'WP_Widget_Pages'           => $title + array(
				'sortby'  => 'post_title',
				'exclude' => '',
			),
			'WP_Widget_Recent_Comments' => $title + array( 'number' => 5 ),
			'WP_Widget_Recent_Posts'    => $title + array( 'number' => 5 ),
			'WP_Widget_Search'          => $title,
			'WP_Widget_Tag_Cloud'       => $title + array( 'taxonomy' => 'post_tag' ),
			'WP_Nav_Menu_Widget'        => $title + array( 'nav_menu' => 0 ),
		);
		$class    = get_class( $widget );
		if ( in_array( $class, self::CALENDARS, true ) ) {
			$class = 'WP_Widget_Calendar';
		}
		foreach ( $defaults[ $class ] ?? array() as $key => $empty ) {
			$value = $values[ $key ] ?? $empty;
			if ( ! is_scalar( $value ) ) {
				throw new \InvalidArgumentException( __( 'An imported WordPress widget contains an invalid field.', 'siteorigin-panels' ) );
			}
			$values[ $key ] = is_string( $empty ) ? (string) $value : $value;
		}
		return $values;
	}

	private static function templateState( array $settings ): array {
		if ( ! array_key_exists( 'cpt_widget_edited', $settings ) ) {
			return array();
		}
		return array( 'cpt_widget_edited' => in_array( $settings['cpt_widget_edited'], array( true, 1, '1', 'true' ), true ) );
	}

	/** An extension may supply a full replacement. Only update changed instances. */
	public static function fromFilter( $data, array $prior ): array {
		return self::clean( self::prepare( self::clean( $data ), $prior ) );
	}

	/** Styles are validated separately. Even a save without an author edit
	 * can change an extension's numeric style from 0.0 in PHP to 0 in JSON. */
	private static function sameInstance( array $input, array $stored ): bool {
		$key = isset( $input['panels_info'] ) ? 'panels_info' : 'info';
		if ( ! is_array( $stored[ $key ] ?? null ) ) {
			return false;
		}
		$after  = $input[ $key ];
		$before = $stored[ $key ];
		unset( $after['style'], $before['style'], $input[ $key ], $stored[ $key ] );
		return $after === $before && $input === $stored;
	}

	/**
	 * Gutenberg can keep sending the attributes of a newly inserted block
	 * until reload. Reuse the ID assigned on its first save if the same
	 * widget is still present. A copy must not take an explicit ID that
	 * occurs later in the document, or claim the same ID a second time.
	 */
	private static function nestedId( array $widgets, array $saved, &$taken ): string {
		if ( null === $taken ) {
			$taken = array();
			foreach ( $widgets as $widget ) {
				$key = Layout::identifier( $widget['builder_id'] ?? '' );
				if ( $key !== '' ) {
					$taken[ $key ] = true;
				}
			}
		}
		$id = $saved['builder_id'] ?? '';
		if ( ! is_string( $id ) || ! $id || $id !== Layout::identifier( $id ) || isset( $taken[ $id ] ) ) {
			do {
				$id = wp_unique_id( 'layout-' ) . '-' . wp_rand();
			} while ( isset( $taken[ $id ] ) );
		}
		$taken[ $id ] = true;
		return $id;
	}

	public static function prepare( $data, $old = null, bool $restrict = false, int $depth = 0, array $unchanged = array(), $report = null, $orderSource = null ): array {
		$old = Layout::decode( $old );
		$doc = Layout::forWrite( $data, $old ?? $orderSource );
		if ( $doc === null || $depth > Layout::MAX_DEPTH ) {
			throw new \InvalidArgumentException( __( 'This layout is incomplete. The last saved layout has been kept.', 'siteorigin-panels' ) );
		}
		$limit   = $restrict || ! current_user_can( 'unfiltered_html' );
		$before  = (array) ( $old['widgets'] ?? array() );
		$history = new WidgetHistory( $before );
		$taken   = null;
		$copies  = $orderSource ? new WidgetHistory( (array) ( $orderSource['widgets'] ?? array() ) ) : null;
		if ( $limit ) {
			// Layout and style fields also belong to extensions.
			$structure = $doc;
			unset( $structure['widgets'] );
			$doc = self::clean( $structure ) + array( 'widgets' => $doc['widgets'] );
		}
		foreach ( $doc['widgets'] as $i => $widget ) {
			if ( isset( $unchanged[ $i ] ) && ( $unchanged[ $i ] === $widget || WidgetSnapshots::same( $unchanged[ $i ], $widget ) ) ) {
				continue;
			}
			$meta  = Layout::info( $widget );
			$class = Layout::widgetClass( $meta['class'] );
			$prior = $history->previous( $i, $widget );
			if ( $prior && $prior === $widget && ! $restrict ) {
				continue;
			}
			// An old page can repeat one widget_id across several instances.
			// Keep only an identical instance at its original storage key.
			// Never pass an ambiguous baseline to a provider's update method.
			$slot = ! $prior && ! $orderSource && is_array( $before[ $i ] ?? null ) ? $before[ $i ] : null;
			if ( $slot && ! $limit && empty( $meta['raw'] ) && self::sameInstance( $widget, $slot ) ) {
				continue;
			}
			$values = self::values( $widget );
			$saved  = self::values( $prior );
			$state  = self::templateState( $values );
			unset( $values['cpt_widget_edited'], $saved['cpt_widget_edited'] );
			if ( Layout::isBuilderWidget( $class ) ) {
				$state     += AdvancedFields::take( self::registered( $class ), $values, $saved );
				$state     += self::widgetOptions( $values, $saved );
				$state     += self::language( $values, $saved );
				$original   = $saved['panels_data'] ?? null;
				$childOrder = $copies ? Layout::decode( $copies->previous( $i, $widget )['panels_data'] ?? null ) : null;
				$nested     = Layout::nested( $values['panels_data'] ?? null, $original );
				// Moving a widget or renaming it must not repair or erase a historical
				// payload that the nested editor cannot read. Never accept altered bytes.
				$opaque = array_key_exists( 'panels_data', $values ) && array_key_exists( 'panels_data', $saved )
					&& $values['panels_data'] === $original && ! Layout::validate( $nested, true );
				unset( $values['panels_data'] );
				if ( empty( $values['builder_id'] ) || ! is_string( $values['builder_id'] ) ) {
					$previous             = array_key_exists( 'builder_id', $values ) ? array() : $saved;
					$values['builder_id'] = self::nestedId( $doc['widgets'], $previous, $taken );
				}
				if ( $limit ) {
					$values = self::clean( $values );
				}
				$values['panels_data'] = $opaque ? $original :
					StyleFields::forSave( self::prepare( $nested, Layout::decode( $original ), $limit, 1 + $depth, array(), null, $childOrder ), $limit );
			} elseif ( ! $prior || $values !== $saved || $restrict ) {
				// The origin flag describes the input shape only. Stored and
				// raw instances both pass through the widget's update callback.
				$resolved = null;
				$values   = self::update( $class, $values, $saved, $limit, $resolved, empty( $meta['raw'] ) );
			}
			$values        = $state + $values;
			$meta['class'] = $class;
			unset( $meta['raw'] );
			// Editing the surrounding layout must not publish previously dormant children.
			$hidden = $depth && ( NestedPlacement::hidden( $widget ) || NestedPlacement::hidden( $prior ) );
			if ( $depth && ! $hidden && $slot && NestedPlacement::hidden( $slot ) ) {
				// A provider may have renamed a dormant child's metadata to
				// panels_info. Compare only to retain visibility, after update.
				$normalized = array( 'panels_info' => $slot['info'] ) + self::values( $slot );
				$hidden     = self::sameInstance( $widget, $normalized );
			}
			$placement            = $hidden ? 'info' : 'panels_info';
			$values[ $placement ] = $limit ? self::clean( $meta ) : $meta;
			// Preserve the original order of surviving options. An order change
			// alone can mark an imported block dirty every time it is opened.
			$doc['widgets'][ $i ] = array_replace( array_intersect_key( $widget, $values ), $values );
			if ( $report ) {
				$report->widget( $i, $doc['widgets'][ $i ] );
			}
		}
		return $doc;
	}
}
