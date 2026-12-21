<?php
/**
 * These public class names are persisted in panels_data and in third-party exports.
 */
defined( 'ABSPATH' ) || exit;

use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Layout;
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
		Editor::mount( $this->get_field_name( 'panels_data' ), $instance['panels_data'] ?? Layout::emptyLayout(), 'data-so-nested' );
	}

	public function update( $new_instance, $old_instance ) {
		if ( ! is_array( $new_instance ) || ! array_key_exists( 'panels_data', $new_instance ) ) {
			return $old_instance;
		}
		try {
			$data = Widgets::prepare( Layout::decode( $new_instance['panels_data'] ), $old_instance['panels_data'] ?? null );
			return array(
				'panels_data' => StyleFields::forSave( $data ),
				'builder_id'  => $old_instance['builder_id'] ?? wp_generate_uuid4(),
			);
		} catch ( InvalidArgumentException $error ) {
			return $old_instance;
		}
	}

	public function widget( $args, $instance ) {
		$layout = Layout::decode( $instance['panels_data'] ?? null );
		if ( ! $layout || empty( $layout['grids'] ) ) {
			return;
		}
		$key  = Layout::identifier( $instance['builder_id'] ?? '' ) ?: wp_unique_id( 'layout-' );
		$body = siteorigin_panels_render( 'w' . $key, true, $layout );
		if ( $body !== '' ) {
			echo $args['before_widget'], $body, $args['after_widget'];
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
		if ( ! $post || post_password_required( $post ) || ! SiteOrigin_Panels_Widgets_PostLoop::viewer_can_read( $post ) ) {
			return '';
		}
		switch ( $type ) {
			case 'title':
				return '<h1 class="entry-title">' . esc_html( get_the_title( $post ) ) . '</h1>';
			case 'featured':
				return has_post_thumbnail( $post ) ? '<div class="featured-image">' . get_the_post_thumbnail( $post ) . '</div>' : '';
			case 'post_content':
				if ( ! self::$active && ! in_the_loop() ) {
					self::$active = true;
					try {
						return '<div class="entry-content">' . apply_filters( 'the_content', $post->post_content ) . '</div>';
					} finally {
						self::$active = false;
					}
				}
		}
		return '';
	}

	public function form( $instance ) {
		echo '<p><label>', esc_html__( 'Display', 'siteorigin-panels' ), '<select class="widefat" name="', esc_attr( $this->get_field_name( 'type' ) ), '">';
		foreach ( $this->choices() as $key => $name ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $instance['type'] ?? '', $key, false ), esc_html( $name ) );
		}
		echo '</select></label></p>';
	}

	public function widget( $args, $instance ) {
		$body = apply_filters( 'siteorigin_panels_widget_post_content', $this->default_content( $instance['type'] ?? '' ), $instance );
		echo $args['before_widget'], wp_kses_post( $body ), $args['after_widget'];
	}

	public function update( $new_instance, $old_instance ) {
		$type = sanitize_key( $new_instance['type'] ?? '' );
		return array( 'type' => isset( $this->choices()[ $type ] ) ? $type : '' );
	}
}

class SiteOrigin_Panels_Widgets_PostLoop extends WP_Widget {
	private static $current = null;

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
		if ( ! $post instanceof WP_Post ) {
			$id   = is_object( $post ) ? ( $post->ID ?? 0 ) : $post;
			$post = is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
		}
		if ( ! $post ) {
			return false;
		}
		$status = get_post_status_object( get_post_status( $post ) );
		return ( $status && $status->public ) || current_user_can( 'read_post', $post->ID );
	}

	public static function is_rendering_loop() {
		return self::$current !== null;
	}

	public static function get_current_loop_instance() {
		return self::$current ?? array();
	}

	public static function get_current_loop_template() {
		return self::$current['template'] ?? '';
	}

	public static function get_current_pagination_id() {
		return self::$current['pagination_id'] ?? false;
	}

	public function get_loop_templates() {
		$files   = wp_get_theme()->get_files( 'php', 2, true );
		$choices = array();
		foreach ( array_keys( $files ) as $name ) {
			if ( preg_match( '~^(?:[a-z0-9_-]+/){0,2}(?:content|loop)[a-z0-9_-]*\.php$~i', $name ) ) {
				$choices[] = $name;
			}
		}
		return (array) apply_filters( 'siteorigin_panels_postloop_templates', $choices );
	}

	public function validate_template_file( $filename ) {
		return is_string( $filename ) && validate_file( $filename ) === 0 && in_array( $filename, $this->get_loop_templates(), true );
	}

	public static function locate_template( $template_names, $load = false, $require_once = true ) {
		$valid = array_filter(
			(array) $template_names,
			function ( $name ) {
				return is_string( $name ) && validate_file( $name ) === 0 && preg_match( '~^(?:[a-z0-9_-]+/){0,2}(?:content|loop)[a-z0-9_-]*\.php$~i', $name );
			}
		);
		return $valid ? locate_template( $valid, $load, $require_once ) : '';
	}

	public function form( $instance ) {
		echo '<p><label>', esc_html__( 'Template', 'siteorigin-panels' ), '<select class="widefat" name="', esc_attr( $this->get_field_name( 'template' ) ), '">';
		echo '<option value="">', esc_html__( 'Title and excerpt', 'siteorigin-panels' ), '</option>';
		foreach ( $this->get_loop_templates() as $template ) {
			printf( '<option value="%1$s" %2$s>%1$s</option>', esc_attr( $template ), selected( $instance['template'] ?? '', $template, false ) );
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

	public function update( $new_instance, $old_instance ) {
		$next                  = Widgets::clean( array_replace( (array) $old_instance, (array) $new_instance ) );
		$next['more']          = ! empty( $new_instance['more'] );
		$next['pagination_id'] = absint( $old_instance['pagination_id'] ?? wp_rand() );
		if ( ! empty( $next['template'] ) && ! $this->validate_template_file( $next['template'] ) ) {
			$next['template'] = '';
		}
		return $next;
	}

	public function widget( $args, $instance ) {
		if ( self::is_rendering_loop() ) {
			return;
		}
		$source = $instance['posts'] ?? array();
		if ( $source && function_exists( 'siteorigin_widget_post_selector_process_query' ) ) {
			$source = siteorigin_widget_post_selector_process_query( $source );
		}
		$settings                = wp_parse_args( $instance['additional'] ?? array(), wp_parse_args( $source, $instance ) );
		$query                   = array_intersect_key(
			$settings,
			array_flip(
				array(
					'post_type',
					'post_status',
					'posts_per_page',
					'orderby',
					'order',
					'offset',
					'cat',
					'category_name',
					'tag',
					'tag_id',
					'tag__in',
					'post__in',
					'post__not_in',
					'author',
					's',
					'ignore_sticky_posts',
					'tax_query',
				)
			)
		);
		$query['post_type']      = array_values( array_intersect( (array) ( $query['post_type'] ?? array( 'post' ) ), get_post_types( array( 'public' => true ) ) ) ) ?: array( 'post' );
		$query['posts_per_page'] = min( 100, max( 1, (int) ( $query['posts_per_page'] ?? get_option( 'posts_per_page' ) ) ) );
		$query['paged']          = max( 1, (int) get_query_var( 'paged' ) );
		$query                   = apply_filters( 'siteorigin_panels_post_loop_query_args', $query, $instance );
		$loop                    = new WP_Query( $query );
		$loop->posts             = array_values( array_filter( $loop->posts, array( self::class, 'viewer_can_read' ) ) );
		$loop->post_count        = count( $loop->posts );
		$loop->rewind_posts();
		if ( ! $loop->post_count ) {
			return;
		}
		$template      = $this->validate_template_file( $instance['template'] ?? '' ) ? $instance['template'] : '';
		self::$current = $instance;
		echo $args['before_widget'];
		if ( ! empty( $instance['title'] ) && is_string( $instance['title'] ) ) {
			echo $args['before_title'], esc_html( $instance['title'] ), $args['after_title'];
		}
		try {
			echo Html::capture(
				function () use ( $loop, $template, $instance ) {
					$GLOBALS['wp_query'] = $loop;
					$GLOBALS['more']     = empty( $instance['more'] );
					if ( $template && strpos( basename( $template ), 'loop' ) === 0 ) {
						self::locate_template( $template, true, false );
						return;
					}
					while ( $loop->have_posts() ) {
						$loop->the_post();
						if ( $template ) {
							self::locate_template( $template, true, false );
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
		} finally {
			self::$current = null;
		}
		echo $args['after_widget'];
	}
}
