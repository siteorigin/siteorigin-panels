<?php
/**
 * These public class names are persisted in panels_data and in third-party exports.
 */
defined( 'ABSPATH' ) || exit;

use SiteOrigin\Panels\BlockStyles;
use SiteOrigin\Panels\DocumentAccess;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\LoopTemplates;
use SiteOrigin\Panels\LoopQuery;
use SiteOrigin\Panels\NestedPlacement;
use SiteOrigin\Panels\PostPreview;
use SiteOrigin\Panels\StyleFields;
use SiteOrigin\Panels\Widgets;

class SiteOrigin_Panels_Widgets_Layout extends WP_Widget {
	public function __construct() {
		parent::__construct(
			'siteorigin-panels-builder',
			__( 'Layout Builder', 'siteorigin-panels' ),
			array(
				'description'  => __( 'Nest a responsive layout inside a widget.', 'siteorigin-panels' ),
				'panels_title' => false,
			)
		);
	}

	public function form( $instance ) {
		$this->layout_form( $instance );
	}

	/** Both WordPress and the embedded editor need permissions for this child only. */
	public function layout_form( $instance, $extensions_only = false ) {
		$data    = $instance['panels_data'] ?? Layout::emptyLayout();
		$json    = is_string( $data ) ? $data : wp_json_encode( $data );
		$rules   = apply_filters( 'siteorigin_panels_layout_builder_supports', array(), $json === false ? 'null' : $json );
		$options = is_array( $rules ) || is_object( $rules ) ? (object) $rules : (object) array();
		if ( ! $extensions_only ) {
			Editor::mount( $this->get_field_name( 'panels_data' ), $data, 'data-so-nested', $options );
		}
		return $options;
	}

	public function update( $new, $old ) {
		if ( ! is_array( $new ) ) {
			return $old;
		}
		try {
			$saved = is_array( $old ) ? $old : array();
			// A locked child field is absent. Preserve it exactly while
			// accepting changes to the surrounding widget's settings.
			if ( array_key_exists( 'panels_data', $new ) ) {
				$prior                = $saved['panels_data'] ?? null;
				$data                 = Widgets::prepare( Layout::nested( $new['panels_data'], $prior ), Layout::decode( $prior ), false, 1 );
				$saved['panels_data'] = StyleFields::forSave( $data );
			} elseif ( ! array_key_exists( 'panels_data', $saved ) ) {
				$saved['panels_data'] = array();
			}
			unset( $new['panels_data'], $new['builder_id'], $new['sanitize_signature'] );
			$saved['builder_id'] = wp_generate_uuid4();
			return array_replace( $saved, Widgets::clean( $new ) );
		} catch ( InvalidArgumentException $error ) {
			return $old;
		}
	}

	public function widget( $args, $instance ) {
		$layout = Layout::displaySource( $instance['panels_data'] ?? null );
		if ( ! $layout || empty( $layout['grids'] ) || empty( $layout['widgets'] ) ) {
			return;
		}
		$key  = Layout::identifier( $instance['builder_id'] ?? '' ) ?: wp_unique_id( 'layout-' );
		$body = siteorigin_panels_render( BlockStyles::forWidget( $key ), true, NestedPlacement::display( $layout ) );
		if ( $body !== '' ) {
			echo $args['before_widget'] ?? '', $body, $args['after_widget'] ?? '';
		}
	}
}

class SiteOrigin_Panels_Widgets_PostContent extends WP_Widget {
	private static $active = false;

	public function __construct() {
		parent::__construct(
			'siteorigin-panels-post-content',
			__( 'Post Content', 'siteorigin-panels' ),
			array(
				'description' => __( 'Display the current title, featured image or content.', 'siteorigin-panels' ),
			)
		);
	}

	private function choices(): array {
		return (array) apply_filters(
			'siteorigin_panels_widget_post_content_types',
			array(
				''             => __( 'None', 'siteorigin-panels' ),
				'title'        => __( 'Title', 'siteorigin-panels' ),
				'featured'     => __( 'Featured image', 'siteorigin-panels' ),
				'post_content' => __( 'Content', 'siteorigin-panels' ),
			)
		);
	}

	public function default_content( $type ) {
		$post = get_post();
		if ( ! is_string( $type ) || ! $post || ! SiteOrigin_Panels_Widgets_PostLoop::viewer_can_read( $post ) ) {
			return '';
		}
		switch ( $type ) {
			case 'title':
				// The current post can hold a translated title with inline emphasis.
				return sprintf( '<h1 class="entry-title">%s</h1>', wp_kses_post( $post->post_title ) );
			case 'featured':
				return has_post_thumbnail( $post ) ? '<div class="featured-image">' . get_the_post_thumbnail( $post ) . '</div>' : '';
			case 'post_content':
				if ( ! self::$active && ! in_the_loop() ) {
					self::$active = true;
					try {
						// A theme may disable normal content replacement here. Keep the
						// active layout independent of the older copy in post_content.
						$layout = PostPreview::layout( $post->ID );
						$body   = $layout ? siteorigin_panels_render( $post->ID, true, $layout ) : wp_kses_post( apply_filters( 'the_content', $post->post_content ) );
						return '<div class="entry-content">' . $body . '</div>';
					} finally {
						self::$active = false;
					}
				}
		}
		return '';
	}

	public function form( $instance ) {
		$choices = $this->choices();
		$type    = $instance['type'] ?? '';
		$type    = is_string( $type ) || is_int( $type ) ? (string) $type : '';
		if ( $type !== '' && ! isset( $choices[ $type ] ) ) {
			/* translators: %s: saved display option from an unavailable widget extension. */
			$choices[ $type ] = sprintf( __( 'Unavailable (%s)', 'siteorigin-panels' ), $type );
		}
		echo '<div class="siteorigin-widget-content"><p><label>', esc_html__( 'Display', 'siteorigin-panels' ), '<select class="widefat siteorigin-widget-field" id="', esc_attr( $this->get_field_id( 'type' ) ), '" name="', esc_attr( $this->get_field_name( 'type' ) ), '">';
		foreach ( $choices as $key => $name ) {
			if ( is_scalar( $name ) ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $type, $key, false ), esc_html( $name ) );
			}
		}
		echo '</select></label></p></div>';
	}

	public function widget( $args, $instance ) {
		$body = apply_filters( 'siteorigin_panels_widget_post_content', $this->default_content( $instance['type'] ?? '' ), $instance );
		echo $args['before_widget'] ?? '', wp_kses_post( $body ), $args['after_widget'] ?? '';
	}

	public function update( $new, $old ) {
		$previous = is_array( $old ) ? $old : array();
		if ( ! is_array( $new ) ) {
			return $previous;
		}
		// These are extension-defined option keys, not WordPress slugs. Never
		// turn an unknown value into a built-in action by normalizing it.
		$selection = $new['type'] ?? null;
		if ( ( is_string( $selection ) || is_int( $selection ) ) && isset( $this->choices()[ $selection ] ) ) {
			$previous['type'] = (string) $selection;
		}
		unset( $new['type'] );
		return array_replace( $previous, Widgets::clean( $new ) ) + array( 'type' => '' );
	}
}

class SiteOrigin_Panels_Widgets_PostLoop extends WP_Widget {
	/** Theme templates can read the active loop directly or through its getters. */
	// Extensions can distinguish the first query from a completed loop.
	public static $rendering_loop;
	public static $current_loop_template;
	public static $current_loop_instance;
	public static $current_pagination_id;
	private static $running = false;

	public function __construct() {
		parent::__construct(
			'siteorigin-panels-postloop',
			__( 'Post Loop', 'siteorigin-panels' ),
			array(
				'description' => __( 'Show a list of posts using a template from this theme.', 'siteorigin-panels' ),
			)
		);
	}

	public static function viewer_can_read( $post ) {
		return self::readablePost( $post ) !== null;
	}

	/** Resolve one record for both the visibility decision and the loop. */
	private static function readablePost( $post ) {
		$id     = Layout::positiveInt( is_object( $post ) ? ( $post->ID ?? 0 ) : $post, true );
		$stored = $id ? get_post( $id ) : null;
		if ( ! $stored ) {
			return null;
		}
		if ( ! DocumentAccess::visible( $stored ) ) {
			return null;
		}
		if ( 'attachment' === $stored->post_type && $stored->post_parent ) {
			$parent = get_post( $stored->post_parent );
			if ( $parent && ! DocumentAccess::visible( $parent ) ) {
				return null;
			}
		}
		// Translation plugins may have replaced the displayed title or body.
		return $post instanceof WP_Post ? $post : $stored;
	}

	public static function is_rendering_loop() {
		return self::$rendering_loop;
	}

	public static function get_current_loop_instance() {
		return self::$current_loop_instance;
	}

	public static function get_current_loop_template() {
		return self::$current_loop_template;
	}

	public static function get_current_pagination_id() {
		return self::$current_pagination_id;
	}

	public function get_loop_templates() {
		return array_keys( LoopTemplates::available() );
	}

	public function validate_template_file( $filename ) {
		return is_string( $filename ) && LoopTemplates::find( $filename ) !== '';
	}

	public static function locate_template( $template_names, $load = false, $require_once = true ) {
		$file = LoopTemplates::find( $template_names );
		if ( $file && $load ) {
			load_template( $file, $require_once );
		}
		return $file;
	}

	public function form( $instance ) {
		echo '<p><label>', esc_html__( 'Template', 'siteorigin-panels' ), '<select class="widefat" name="', esc_attr( $this->get_field_name( 'template' ) ), '">';
		echo '<option value="">', esc_html__( 'Title and excerpt', 'siteorigin-panels' ), '</option>';
		foreach ( LoopTemplates::labels() as $template => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $template ), selected( $instance['template'] ?? '', $template, false ), esc_html( $label ) );
		}
		echo '</select></label></p>';
		foreach ( array(
			'title'      => __( 'Title', 'siteorigin-panels' ),
			'posts'      => __( 'Posts query', 'siteorigin-panels' ),
			'additional' => __( 'Additional query arguments', 'siteorigin-panels' ),
		) as $key => $label ) {
			$value = $instance[ $key ] ?? '';
			printf(
				'<p><label>%s<input class="widefat" name="%s" value="%s"></label></p>',
				esc_html( $label ),
				esc_attr( $this->get_field_name( $key ) ),
				esc_attr( is_array( $value ) ? http_build_query( $value ) : $value )
			);
		}
		printf(
			'<p><label><input type="checkbox" name="%s" value="1" %s> %s</label></p>',
			esc_attr( $this->get_field_name( 'more' ) ),
			checked( ! empty( $instance['more'] ), true, false ),
			esc_html__( 'Follow the more tag', 'siteorigin-panels' )
		);
	}

	public function update( $new, $old ) {
		$next                  = Widgets::clean( array_replace( (array) $old, (array) $new ) );
		$next['more']          = ! empty( $new['more'] );
		$id                    = $old['pagination_id'] ?? $new['pagination_id'] ?? null;
		$next['pagination_id'] = is_numeric( $id ) && $id > 0 ? absint( $id ) : wp_rand( 1, 2147483647 );
		// A theme can be temporarily inactive. Keep its old template name and
		// resolve it only from the active provider list at display time.
		if ( ! is_string( $next['template'] ?? '' ) ) {
			$next['template'] = '';
		}
		return $next;
	}

	/** WP_Query may return IDs, partial records or full WP_Post objects. */
	private static function visible( WP_Query $query ) {
		$rows = array();
		foreach ( is_array( $query->posts ) ? $query->posts : array() as $candidate ) {
			$item = self::readablePost( $candidate );
			if ( $item instanceof WP_Post ) {
				$rows[] = $item;
			}
		}
		$query->posts      = $rows;
		$query->post_count = count( $rows );
		$query->set( 'fields', 'all' );
		$query->post = $rows[0] ?? null;
		$query->rewind_posts();
		unset( $query->queried_object, $query->queried_object_id );
	}

	public function widget( $args, $instance ) {
		if ( self::$running || self::is_rendering_loop() ) {
			return;
		}
		$instance                    = (array) $instance;
		$instance['title']           = is_string( $instance['title'] ?? null ) ? $instance['title'] : '';
		$instance['template']        = is_string( $instance['template'] ?? null ) ? $instance['template'] : '';
		self::$running               = true;
		self::$rendering_loop        = true;
		self::$current_loop_instance = $instance;
		self::$current_loop_template = $instance['template'];
		try {
			$settings = LoopQuery::args( $instance, self::$current_pagination_id );
			$loop     = LoopQuery::run( $settings );
			self::visible( $loop );
			$path = $instance['template'] !== '' ? LoopTemplates::find( $instance['template'] ) : '';
			if ( ! $loop->post_count && ! $path ) {
				return;
			}
			$title = apply_filters( 'widget_title', $instance['title'], $instance, $this->id_base );
			echo $args['before_widget'] ?? '';
			if ( is_string( $title ) && $title !== '' ) {
				echo $args['before_title'] ?? '', wp_kses_post( $title ), $args['after_title'] ?? '';
			}
			echo Html::capture(
				static function () use ( $loop, $path, $instance ) {
					$GLOBALS['wp_query'] = $loop;
					$GLOBALS['more']     = empty( $instance['more'] );
					if ( $path && stripos( basename( $path ), 'content' ) !== 0 ) {
						load_template( $path, false );
						return;
					}
					while ( $loop->have_posts() ) {
						$loop->the_post();
						if ( $path ) {
							load_template( $path, false );
						} else {
							printf(
								'<article><h3><a href="%s">%s</a></h3>%s</article>',
								esc_url( get_permalink() ),
								esc_html( get_the_title() ),
								wp_kses_post( get_the_excerpt() )
							);
						}
					}
				}
			);
			echo $args['after_widget'] ?? '';
		} finally {
			self::$current_pagination_id = null;
			self::$current_loop_template = null;
			self::$current_loop_instance = null;
			self::$rendering_loop        = false;
			self::$running               = false;
		}
	}
}
