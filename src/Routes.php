<?php
namespace SiteOrigin\Panels;

final class Routes {
	const API = 'siteorigin-panels/v3';

	public static function register() {
		foreach ( array( 'preview', 'form', 'widget', 'layouts/(?P<slug>[a-zA-Z0-9_-]+)' ) as $endpoint ) {
			$layout = strpos( $endpoint, 'layouts/' ) === 0;
			register_rest_route(
				self::API,
				'/' . $endpoint,
				array(
					'methods'             => $layout ? 'GET' : 'POST',
					'permission_callback' => array( self::class, 'allowed' ),
					'callback'            => array( self::class, $layout ? 'layout' : $endpoint ),
					'args'                => array(
						'postId' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				)
			);
		}
	}

	public static function allowed( $request ) {
		$id = (int) $request->get_param( 'postId' );
		if ( $id ) {
			return current_user_can( 'edit_post', $id );
		}
		return current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'edit_theme_options' );
	}

	private static function error( $message ) {
		return new \WP_Error( 'siteorigin_panels_invalid', $message, array( 'status' => 400 ) );
	}

	public static function layout( $request ) {
		$layouts = (array) apply_filters( 'siteorigin_panels_prebuilt_layouts', array() );
		$spec    = $layouts[ $request['slug'] ] ?? null;
		$data    = $spec ? Layout::validate( apply_filters( 'siteorigin_panels_prebuilt_layout', $spec, $request['slug'] ), true ) : null;
		return $data ? array( 'panelsData' => $data ) : self::error( __( 'Layout unavailable.', 'siteorigin-panels' ) );
	}

	public static function preview( $request ) {
		$id    = (int) $request['postId'];
		$key   = $id ?: 'preview';
		$input = Layout::validate( Layout::decode( $request['panelsData'] ), true );
		if ( ! $input ) {
			return self::error( __( 'Could not preview an incomplete layout.', 'siteorigin-panels' ) );
		}
		$old      = $GLOBALS['post'] ?? null;
		$previous = $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] ?? false;
		try {
			if ( $id ) {
				$GLOBALS['post'] = get_post( $id );
			}
			$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = true;
			// Updating a widget can send notifications or consume an old value.
			// A preview only needs the submitted values with unsafe markup removed.
			$data     = Widgets::clean( $input );
			$renderer = Renderer::single();
			$html     = $renderer->render( $key, false, $data, $tree, true );
			$css      = $renderer->generate_css( $key, $data, $tree ) . $renderer->print_inline_css( true );
			return array(
				'html'           => $html,
				'css'            => $css,
				'contentPreview' => Portable::layout( $data ),
			);
		} catch ( \InvalidArgumentException $error ) {
			return self::error( $error->getMessage() );
		} finally {
			$GLOBALS['post']                             = $old;
			$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = $previous;
		}
	}

	public static function form( $request ) {
		$class = Layout::widgetClass( $request['widgetClass'] );
		if ( ! $class || ! is_array( $request['instance'] ) || ! Widgets::resolve( $class ) ) {
			return self::error( __( 'Widget unavailable.', 'siteorigin-panels' ) );
		}
		$values = Widgets::clean( $request['instance'] );
		return Widgets::form( $class, $values );
	}

	public static function widget( $request ) {
		$class = Layout::widgetClass( $request['widgetClass'] );
		if ( ! $class || ! is_array( $request['instance'] ) || ! Widgets::resolve( $class ) ) {
			return self::error( __( 'Choose a registered widget.', 'siteorigin-panels' ) );
		}
		try {
			return array( 'instance' => Widgets::update( $class, $request['instance'], array(), ! current_user_can( 'unfiltered_html' ) ) );
		} catch ( \InvalidArgumentException $error ) {
			return self::error( $error->getMessage() );
		}
	}
}
