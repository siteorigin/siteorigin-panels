<?php
/** Imported manual summaries may contain blocks even if the excerpt UI is plain text. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\DocumentAccess;
use SiteOrigin\Panels\SharedDescriptions;

return static function ( array $layout, callable $expect ) {
	$created                      = array();
	$owner                        = get_current_user_id();
	$prior                        = $GLOBALS['post'] ?? null;
	$secret                       = 'After-hours landing';
	$piece                        = get_comment_delimited_block_content( 'core/paragraph', array(), '<p>' . $secret . '</p>' );
	$hidden                       = get_comment_delimited_block_content( 'core/group', array( 'metadata' => array( 'blockVisibility' => false ) ), '<div class="wp-block-group">' . $piece . '</div>' );
	$rule                         = get_comment_delimited_block_content( 'core/column', array( 'siteoriginPremium' => array( 'disable_logged_out' => true ) ), '<div>' . $piece . '</div>' );
	$tide                         = "High tide — $hidden Morning ferry";
	$plain                        = 'High tide —  Morning ferry';
	$layout['widgets'][0]['text'] = 'Travel times';
	$block                        = serialize_block( Blocks::block( $layout ) );
	$preview                      = static function ( $id, $context ) use ( $expect ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $id );
		$request->set_param( 'context', $context );
		$request->set_param( '_fields', 'excerpt' );
		$response = rest_do_request( $request );
		$expect( 200 === $response->get_status(), "Read the $context excerpt." );
		return $response->get_data()['excerpt'];
	};
	try {
		foreach ( array(
			'classic' => 'Travel times',
			'layout'  => $block,
			'group'   => '<!-- wp:group -->' . $block . '<!-- /wp:group -->',
			'native'  => 'Ordinary',
		) as $kind => $content ) {
			wp_set_current_user( $owner );
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'post',
						'post_status'  => 'publish',
						'post_title'   => 'Ferry landing',
						'post_content' => $content,
						'post_excerpt' => $tide,
					)
				),
				true
			);
			$expect( is_int( $id ) && $id > 0, "Create the $kind import." );
			$created[] = $id;
			if ( 'classic' === $kind ) {
				update_post_meta( $id, 'panels_data', $layout );
			}
			$post = get_post( $id );
			if ( 'native' === $kind ) {
				$expect( $tide === DocumentAccess::beforeExcerpt( $tide, $post ), 'Ordinary manual summaries stay with their own providers.' );
				continue;
			}
			$expect( $tide === $post->post_excerpt, 'Retain the imported excerpt source.' );
			$expect( $tide === ( $preview( $id, 'edit' )['raw'] ?? null ), 'Editors can recover every block of the manual summary.' );
			$expect( SharedDescriptions::restricted( false, $post, $content ), 'The original manual content is conditional for SEO integrations.' );
			$expect( '' === ( new SharedDescriptions( $post ) )->description( 'yoast', 0, $secret ), 'A provider cannot fall back to the raw block markup.' );
			wp_set_current_user( 0 );
			$expect( $plain === get_the_excerpt( $post ), "Keep both neighboring phrases in the $kind excerpt." );
			$view     = $preview( $id, 'view' );
			$rendered = $view['rendered'] ?? '';
			$expect( false !== strpos( $rendered, 'High tide' ) && false !== strpos( $rendered, 'Morning ferry' ) && false === strpos( $rendered, $secret ), "Project the $kind REST excerpt before formatting." );
			$expect( ! isset( $view['raw'] ), 'Only the edit context gets the original markup.' );
			$expect( '' === trim( apply_filters( 'get_the_excerpt', $hidden, $post ) ), 'An entirely hidden manual summary never falls back to the body.' );
			$expect( 'West  East' === DocumentAccess::beforeExcerpt( "West $rule East", $post ), 'A visibility rule also applies in a column.' );
			$expect( 'West  East' === DocumentAccess::beforeExcerpt( 'West ' . str_replace( 'blockVisibility', '\u0062lockVisibility', $hidden ) . ' East', $post ), 'The decoded attribute controls the summary.' );
			$outer = '<!--  wp:group {"className":"ferry"} -->';
			$end   = '<!-- /wp:group -->';
			$expect( $outer . $plain . $end === DocumentAccess::beforeExcerpt( $outer . $tide . $end, $post ), 'Preserve the exact opening of an unrelated outer block.' );
			$expect( 'Morning ' === DocumentAccess::beforeExcerpt( 'Morning ' . substr( $hidden, 0, -strlen( $end ) ), $post ), 'A truncated import omits the remainder of a hidden Group.' );
			$example = '<!-- wp:group {"metadata":{"blockVisibility":{"mobile":false}}} --><p>Desktop timetable</p><!-- /wp:group -->';
			$expect( $example === DocumentAccess::beforeExcerpt( $example, $post ), 'Responsive preferences leave the shared text intact.' );
			$expect( $tide === get_post_field( 'post_excerpt', $id, 'raw' ), 'Reading a summary never rewrites it.' );
			$open   = '[toggle_visibility logged="in"]';
			$close  = '[/toggle_visibility]';
			$start  = '<!-- wp:group {"metadata":{"blockVisibility":false}} -->';
			$banner = '<!-- wp:heading {"metadata":{"blockVisibility":false}} /-->';
			foreach ( array(
				'begin' => $start . $open . $end . $secret . $close,
				'end'   => $open . $secret . $start . $close . $end,
				'both'  => $start . $open . $end . $banner . $secret . $start . $close . $end,
			) as $edge => $crossing ) {
				$source = "High tide — $crossing Morning ferry";
				$expect( $plain === DocumentAccess::beforeExcerpt( $source, $post ), "Read a shortcode and a Group that overlap at $edge on $kind." );
				wp_set_current_user( $owner );
				$expect(
					$id === wp_update_post(
						wp_slash(
							array(
								'ID'           => $id,
								'post_excerpt' => $source,
							)
						)
					),
					'Save the crossing in the fixture.'
				);
				$expect( $source === ( $preview( $id, 'edit' )['raw'] ?? null ), "Preserve the $edge source for the editor." );
				wp_set_current_user( 0 );
				$expect( $plain === get_the_excerpt( $id ), "Keep public text around the $edge crossing." );
				$view     = $preview( $id, 'view' );
				$rendered = $view['rendered'] ?? '';
				$expect( false !== strpos( $rendered, 'High tide' ) && false !== strpos( $rendered, 'Morning ferry' ) && false === strpos( $rendered, $secret ) && false === strpos( $rendered, 'toggle_visibility' ), "Keep the $kind REST view public across $edge." );
			}
			$literal = '<code>' . $open . 'Example' . $close . '</code>';
			$expect( $literal . $plain === DocumentAccess::beforeExcerpt( $literal . $source, $post ), 'Keep examples adjacent to overlapping restrictions.' );
		}
	} finally {
		wp_set_current_user( $owner );
		$GLOBALS['post'] = $prior;
		foreach ( $created as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
