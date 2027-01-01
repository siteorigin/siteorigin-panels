<?php
namespace SiteOrigin\Panels;

final class Routes {
	const API = 'siteorigin-panels/v3';

	public static function readNumber( $value, int $minimum, int $maximum = PHP_INT_MAX ) {
		if ( $minimum === 0 && ( $value === 0 || $value === '0' ) ) {
			return 0;
		}
		$number = Layout::positiveInt( $value, true );
		if ( $number && $number >= $minimum && $number <= $maximum ) {
			return $number;
		}
		return self::error( __( 'Enter a whole number within the allowed range.', 'siteorigin-panels' ) );
	}

	/** Check the original decimal value before core can round it or cast it
	 * to PHP_INT_MAX. Sanitization visits every supplied parameter source. */
	public static function number( int $minimum, int $maximum = PHP_INT_MAX ): array {
		return array(
			'type'              => 'integer',
			'minimum'           => $minimum,
			'maximum'           => $maximum,
			'sanitize_callback' => static function ( $value ) use ( $minimum, $maximum ) {
				return self::readNumber( $value, $minimum, $maximum );
			},
		);
	}

	public static function register() {
		Drafts::register();
		foreach ( array( 'preview', 'form', 'widget', 'analysis', 'reconstruct', 'style-fields', 'layouts/(?P<slug>[a-zA-Z0-9_-]+)' ) as $endpoint ) {
			$layout = strpos( $endpoint, 'layouts/' ) === 0;
			register_rest_route(
				self::API,
				'/' . $endpoint,
				array(
					'methods'             => $layout ? 'GET' : 'POST',
					'permission_callback' => array( self::class, 'allowed' ),
					'callback'            => array( self::class, $layout ? 'layout' : str_replace( '-', '_', $endpoint ) ),
					'args'                => array(
						'postId' => self::number( 0 ) + array( 'default' => 0 ),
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
		$data = Library::single()->item( 'prebuilt', $request['slug'], (int) $request['postId'] );
		return is_wp_error( $data ) ? $data : array( 'panelsData' => $data );
	}

	public static function style_fields( $request ) {
		$id     = (int) $request['postId'];
		$scope  = $request['scope'];
		$styles = $request['style'];
		if ( ! in_array( $scope, array( 'row', 'cell', 'widget' ), true ) || ! is_array( $styles ) ) {
			return self::error( __( 'Provide the styles for a row, column or widget.', 'siteorigin-panels' ) );
		}
		try {
			$args = Editor::styleContext( $id ? get_post( $id ) : null );
			if ( 'widget' === $scope && isset( $request['widgetClass'] ) ) {
				$args['widget'] = Layout::widgetClass( $request['widgetClass'] );
				if ( '' === $args['widget'] ) {
					return self::error( __( 'Choose a valid widget.', 'siteorigin-panels' ) );
				}
			}
			if ( 'cell' === $scope && isset( $request['cellIndex'] ) ) {
				if ( ! is_int( $request['cellIndex'] ) || $request['cellIndex'] < 0 ) {
					return self::error( __( 'Choose a valid column.', 'siteorigin-panels' ) );
				}
				$args['index'] = $request['cellIndex'];
			}
			$fields   = StyleFields::controls( $scope, $id, $args, Widgets::clean( $styles ) );
			$response = rest_ensure_response( array( 'fields' => (object) $fields ) );
			$response->header( 'Cache-Control', 'private, no-store' );
			return $response;
		} catch ( \InvalidArgumentException $error ) {
			return self::error( __( 'Check the field values and try again.', 'siteorigin-panels' ) );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'siteorigin_panels_style_form', __( 'Could not load the additional style controls.', 'siteorigin-panels' ), array( 'status' => 500 ) );
		}
	}

	/** Read the HTML supplied by the editor without touching the saved document. */
	public static function reconstruct( $request ) {
		$html = $request['html'];
		if ( ! is_string( $html ) ) {
			return self::error( __( 'Provide the original HTML to check for a layout.', 'siteorigin-panels' ) );
		}
		$result = rest_ensure_response( MirrorImport::read( $html ) );
		$result->header( 'Cache-Control', 'private, no-store' );
		return $result;
	}

	/** Generate a static representation for content analysis without executing a widget. */
	public static function analysis( $request ) {
		$batch = $request['layouts'];
		if ( ! is_array( $batch ) || count( $batch ) > 20 ) {
			return self::error( __( 'Provide up to 20 layouts at a time.', 'siteorigin-panels' ) );
		}
		$items      = array();
		$restricted = Audience::document( (int) ( $request['postId'] ?? 0 ) );
		foreach ( $batch as $index => $item ) {
			$layout = Layout::validate( $item, true );
			if ( $index !== count( $items ) || ! $layout ) {
				return self::error( __( 'Check the layouts before analyzing this page.', 'siteorigin-panels' ) );
			}
			$items[] = $restricted ? '' : Portable::layout( $layout );
		}
		$response = rest_ensure_response( array( 'items' => $items ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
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
			$data = Widgets::clean( $input );
			return PreviewLanguage::render(
				$id,
				$request['previewLanguage'] ?? null,
				static function () use ( $id, $key, $data, $request ) {
					$renderer = Plugin::renderer();
					$html     = $renderer->render( $key, false, $data, $tree, true );
					$css      = $renderer->generate_css( $key, $data, $tree ) . $renderer->pending_css();
					$response = array(
						'html'           => $html,
						'css'            => $css,
						'contentPreview' => Audience::document( $id ) ? '' : Portable::layout( $data ),
					);
					if ( true === ( $request['postLayout'] ?? false ) ) {
						$response['postLayout'] = LiveEditor::postLayout( $id );
					}
					return $response;
				}
			);
		} catch ( \InvalidArgumentException $error ) {
			return self::error( $error->getMessage() );
		} finally {
			$GLOBALS['post']                             = $old;
			$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = $previous;
		}
	}

	public static function form( $request ) {
		$class        = Layout::widgetClass( $request['widgetClass'] );
		$allowMissing = ( $request['allowMissing'] ?? false ) === true;
		if ( ! $class || ! is_array( $request['instance'] ) || ( ! $allowMissing && ! Widgets::resolve( $class ) ) ) {
			return self::error( __( 'Widget unavailable.', 'siteorigin-panels' ) );
		}
		$before = $GLOBALS['post'] ?? null;
		try {
			if ( ! empty( $request['postId'] ) ) {
				$GLOBALS['post'] = get_post( (int) $request['postId'] );
			}
			$values = Widgets::clean( $request['instance'] );
			$form   = Widgets::form( $class, $values, ( $request['extensionsOnly'] ?? false ) === true, $allowMissing );
			if ( $allowMissing && $form['prefix'] === '' ) {
				// A missing widget can explain how to restore it. No fields
				// may replace the original settings while it is unavailable.
				$notice          = array_fill_keys( array( 'div', 'p', 'span', 'br', 'strong', 'em', 'b', 'i', 'code', 'ul', 'ol', 'li' ), array() );
				$notice['a']     = array(
					'href'  => true,
					'title' => true,
				);
				$form['html']    = is_string( $form['html'] ) ? wp_kses( $form['html'], $notice, array( 'https', 'http' ) ) : '';
				$form['missing'] = true;
			}
			return $form;
		} catch ( \InvalidArgumentException $error ) {
			return self::error( $error->getMessage() );
		} finally {
			$GLOBALS['post'] = $before;
		}
	}

	public static function widget( $request ) {
		$class = Layout::widgetClass( $request['widgetClass'] );
		if ( ! $class || ! is_array( $request['instance'] ) || ! Widgets::resolve( $class ) ) {
			return self::error( __( 'Choose a registered widget.', 'siteorigin-panels' ) );
		}
		try {
			return Compatibility::validation(
				static function () use ( $class, $request ) {
					$updated = Widgets::update( $class, $request['instance'], array(), ! current_user_can( 'unfiltered_html' ) );
					// WordPress decoded the request into associative arrays.
					// Restore container types only for values the widget kept.
					if ( $request instanceof \WP_REST_Request ) {
						$body    = json_decode( (string) $request->get_body(), false, 128, JSON_BIGINT_AS_STRING );
						$updated = BlockSpans::restoreContainers( $updated, $body->instance ?? null );
					}
					return array( 'instance' => $updated );
				}
			);
		} catch ( \InvalidArgumentException $error ) {
			return self::error( $error->getMessage() );
		}
	}
}
