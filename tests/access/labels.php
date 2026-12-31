<?php
/** A Text widget can escape its title before the main shortcode pass. */
use SiteOrigin\Panels\Blocks;

return static function ( array $layout, callable $expect ) {
	$tag     = 'toggle_visibility';
	$owner   = $GLOBALS['shortcode_tags'][ $tag ] ?? null;
	$admin   = get_current_user_id();
	$prior   = $GLOBALS['post'] ?? null;
	$created = array();
	$reader  = 0;
	$rules   = array(
		'logged="in"'                               => 'Member fare',
		"logged='in'"                               => 'Member cabin',
		'logged="out"'                              => 'Public offer',
		'roles="editor, subscriber" display="show"' => 'Passenger pass',
		'display="hide" roles="editor, subscriber"' => 'Staff pass',
	);
	$title   = 'Departure';
	foreach ( $rules as $setting => $label ) {
		$title .= " [toggle_visibility $setting]$label" . '[/toggle_visibility]';
	}
	$title .= ' Arrival';
	$legacy = is_array( $owner ) && ( $owner[0] ?? null ) instanceof SiteOrigin_Premium_Plugin_Toggle_Visibility;
	$active = $legacy || ( is_array( $owner ) && ( $owner[0] ?? null ) instanceof SiteOrigin\Premium\Visibility );
	try {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Ticket office',
				'post_status' => 'publish',
			)
		);
		$expect( $id > 0, 'Create a public article for the widget title.' );
		$created[]                     = $id;
		$layout['widgets'][0]['title'] = $title;
		update_post_meta( $id, 'panels_data', wp_slash( $layout ) );
		$GLOBALS['post'] = get_post( $id );
		$sample          = 'logged=&quot;in&quot;';
		$other           = static function ( $atts ) {
			$args = shortcode_atts( array( 'logged' => '' ), $atts, 'toggle_visibility' );
			return $args['logged'];
		};
		add_shortcode( $tag, $other );
		$expect( '&quot;in&quot;' === do_shortcode( "[toggle_visibility $sample]" ), 'Never change attributes belonging to another shortcode handler.' );
		if ( ! $active ) {
			return;
		}
		add_shortcode( $tag, $owner );
		$paragraph = '<!-- wp:paragraph --><p>' . esc_html( $title ) . '</p><!-- /wp:paragraph -->';
		unset( $layout['widgets'][0]['title'] );
		$body  = $paragraph . serialize_block( Blocks::block( $layout ) );
		$group = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => 'Island',
					'post_content' => $body,
					'post_status'  => 'publish',
				)
			)
		);
		$expect( $group > 0, 'Create a paragraph next to a Layout block.' );
		$created[] = $group;
		$reader    = wp_insert_user(
			array(
				'user_login' => 'crossing-' . wp_generate_uuid4(),
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		$expect( is_int( $reader ) && $reader > 0, 'Create a non-exempt subscriber.' );
		foreach ( array( 0, $reader, $admin ) as $viewer ) {
			wp_set_current_user( $viewer );
			if ( $legacy ) {
				// A related-posts loop may have restored the outer query.
				$GLOBALS['post'] = get_post( $id );
				$reference       = do_shortcode( $title );
				foreach ( array(
					array( '“', '”' ),
					array( '‘', '’' ),
					array( '&#8220;', '&#8221;' ),
					array( '&#8216;', '&#8217;' ),
					array( '&ldquo;', '&rdquo;' ),
					array( '&#x22;', '&quot;' ),
					array( '&#039;', '&apos;' ),
				) as $quotes ) {
					$encoded = preg_replace( '~(["\'])(.*?)\1~', $quotes[0] . '$2' . $quotes[1], $title );
					$expect( $reference === do_shortcode( $encoded ), 'Text formatting must preserve login and role conditions for reader ' . $viewer . ' with ' . $quotes[0] );
				}
			}
			foreach ( array( $id, $group ) as $article ) {
				$GLOBALS['post'] = get_post( $article );
				$reference       = do_shortcode( $title );
				$rendered        = apply_filters( 'the_content', $GLOBALS['post']->post_content );
				$expect( false !== strpos( $rendered, 'Departure' ) && false !== strpos( $rendered, 'Arrival' ), 'Keep both public ends of a conditional label.' );
				foreach ( $rules as $marker ) {
					$expect( ( false !== strpos( $reference, $marker ) ) === ( false !== strpos( $rendered, $marker ) ), "Respect the original audience of $marker in post $article for reader $viewer." );
				}
				$expect( false === strpos( $rendered, $tag ), 'Return a rendered label.' );
			}
		}
		$expect( get_post_meta( $id, 'panels_data', true )['widgets'][0]['title'] === $title, 'Preserve the original title in the editor.' );
		if ( $legacy ) {
			$GLOBALS['post'] = null;
			$expect( '&quot;in&quot;' === $other( shortcode_parse_atts( $sample ) ), 'Leave legacy behavior outside a Page Builder document to the provider.' );
		}
	} finally {
		wp_set_current_user( $admin );
		$GLOBALS['post'] = $prior;
		remove_shortcode( $tag );
		if ( null !== $owner ) {
			add_shortcode( $tag, $owner );
		}
		foreach ( $created as $article ) {
			wp_delete_post( $article, true );
		}
		if ( is_int( $reader ) && $reader > 0 ) {
			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';
				wpmu_delete_user( $reader );
			} else {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $reader );
			}
		}
	}
};
