<?php
/** The page query and the summary path select different fragments of the same document. */
use SiteOrigin\Panels\Audience;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;

return static function ( array $layout, callable $expect ) {
	$keys  = array( 'post', 'wp_query', 'wp_the_query', 'page', 'pages', 'numpages', 'more', 'multipage' );
	$saved = array();
	foreach ( $keys as $key ) {
		$saved[ $key ] = $GLOBALS[ $key ] ?? null;
	}
	$author   = get_current_user_id();
	$handler  = $GLOBALS['shortcode_tags']['toggle_visibility'] ?? null;
	$created  = array();
	$start    = '[toggle_visibility logged="in"]';
	$end      = '[/toggle_visibility]';
	$block    = serialize_block( Blocks::block( $layout ) );
	$secret   = '<!--more Member link-->';
	$original = array( 'West ' . $start . 'north' . $secret . 'south', 'midpoint', 'east' . $end . ' coast' );
	$visible  = array( 'West <!--more-->', '', ' coast' );
	$restore  = static function () use ( $handler ) {
		remove_shortcode( 'toggle_visibility' );
		if ( null !== $handler ) {
			add_shortcode( 'toggle_visibility', $handler );
		}
	};
	try {
		remove_shortcode( 'toggle_visibility' );
		$expect( $visible === Audience::pages( $original ), 'Keep a public More boundary without disclosing its private custom label.' );
		$outside = 'West<!--more Public link-->' . $start . 'north' . $end . ' coast';
		$expect( array( 'West<!--more Public link--> coast' ) === Audience::pages( array( $outside ) ), 'Keep a public More label byte for byte.' );
		$sample = '[[toggle_visibility]example[/toggle_visibility]]';
		$opaque = '<!-- wp:html {"example":"' . '[toggle_visibility]note[/toggle_visibility]' . '"} /-->';
		foreach ( array( '<code>' . $start . 'Example' . $end . '</code>', '<pre>' . $start . 'Example' . $end . '</pre>', $sample, $opaque ) as $literal ) {
			$expect( array( $literal . 'West coast' ) === Audience::pages( array( $literal . 'West' . $start . 'rare' . $end . ' coast' ) ), 'Keep example text and serialized settings outside a gate.' );
		}
		$expect( array( 'a', 'b' ) === Audience::pages( array( 'a' . $start . 'first' . $start, 'inner' . $end . 'last' . $end . 'b' ) ), 'Keep nested wrapper state across pages.' );
		$group    = '<!-- wp:group {"metadata":{"blockVisibility":false}} -->';
		$tail     = '<!-- /wp:group -->';
		$spanning = array(
			5     => 'North ' . $group . $start,
			'mid' => $tail . 'Inside',
			7     => 'More' . $group . $end . $tail . ' South',
		);
		$expect(
			array(
				5     => 'North ',
				'mid' => '',
				7     => ' South',
			) === Audience::pages( $spanning ),
			'Keep page keys and both sides of an overlapping Group and visibility wrapper.'
		);
		$expect( array( 'North  South' ) === Audience::pages( array( implode( '', $spanning ) ) ), 'Use both boundaries on a single page.' );
		$example = array( '<pre><code>Example', $start . 'literal' . $end . '</code></pre>' );
		$expect( $example === Audience::pages( $example ), 'Keep a literal example when the listing continues onto another page.' );
		$comment = '<!-- wp:html {"example":"' . str_repeat( 'X', 1050000 ) . '"} /-->';
		$expect( array( $comment . 'West coast' ) === Audience::pages( array( $comment . 'West' . $start . 'rare' . $end . ' coast' ) ), 'Large widget settings must not hide later shortcode boundaries from the reader.' );
		add_shortcode( 'toggle_visibility', '__return_empty_string' );
		$expect( $original === Audience::pages( $original ), 'Do not change an independent provider’s pagination.' );
		$expect(
			array(
				5     => 'North ',
				'mid' => 'Inside',
				7     => 'More South',
			) === Audience::pages( $spanning ),
			'Remove the hidden Groups without adopting an independent shortcode.'
		);
		$restore();

		foreach ( array(
			'more'     => $secret,
			'nextpage' => '<!--nextpage-->',
		) as $kind => $marker ) {
			wp_set_current_user( $author );
			$body = '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>West ' .
				$start . 'Member route ' . $marker . ' Private rate' . $end .
				' East</p><!-- /wp:paragraph -->' . $block . '</div><!-- /wp:group -->';
			$id   = wp_insert_post(
				wp_slash(
					array(
						'post_status'  => 'publish',
						'post_type'    => 'post',
						'post_title'   => 'Estuary',
						'post_content' => $body,
					)
				),
				true
			);
			$expect( is_int( $id ) && $id > 0, "Create $kind fixture." );
			$created[]     = $id;
			$post          = get_post( $id );
			$original_body = $post->post_content;
			$expect( false !== strpos( $original_body, $start . 'Member route ' . $marker . ' Private rate' . $end ) && has_block( Editor::BLOCK, $post ), "Save the intact $kind rule next to the Layout." );
			foreach ( array( 0, $author ) as $reader ) {
				wp_set_current_user( $reader );
				$allowed                  = (bool) $reader && shortcode_exists( 'toggle_visibility' ) && false !== strpos( do_shortcode( $start . 'Member route' . $end ), 'Member route' );
				$GLOBALS['wp_query']      = new WP_Query();
				$query                    = $GLOBALS['wp_query'];
				$GLOBALS['wp_the_query']  = $query;
				$GLOBALS['post']          = $post;
				$query->post              = $post;
				$query->queried_object    = $post;
				$query->queried_object_id = $id;
				$query->setup_postdata( $post );
				$teaser  = apply_filters( 'the_content', get_the_content( null, false, $post ) );
				$summary = get_the_excerpt( $post );
				$expect( false !== strpos( $teaser, 'West' ) && false === strpos( $teaser, 'East' ), "Stop at the $kind boundary for reader $reader." );
				$expect( false === strpos( $teaser, 'Member link' ) && false === strpos( $teaser, 'Private rate' ), "Keep private labels and later text off the $kind teaser." );
				$expect( $allowed === ( false !== strpos( $teaser, 'Member route' ) ), "Use the provider for the $kind teaser." );
				$expect( false !== strpos( $summary, 'West' ) && ! preg_match( '/Member|Private rate|East/', $summary ), "Only the public introduction belongs in a $kind summary." );
				if ( 'more' === $kind ) {
					$expect( false !== strpos( $teaser, 'more-link' ), 'Keep the ordinary Read More link.' );
				}
				$query->is_singular = true;
				$query->is_single   = true;
				$full               = '';
				for ( $page = 1; $page <= ( 'more' === $kind ? 1 : 2 ); ++$page ) {
					$query->set( 'page', $page );
					$full .= apply_filters( 'the_content', get_the_content( null, false, $post ) );
				}
				$expect( false !== strpos( $full, 'West' ) && false !== strpos( $full, 'East' ), "Keep public neighbors on the complete $kind post." );
				foreach ( array( 'Member route', 'Private rate' ) as $phrase ) {
					$expect( $allowed === ( false !== strpos( $full, $phrase ) ), "Authorize $phrase on the complete $kind post for reader $reader." );
				}
			}
			$expect( $original_body === get_post( $id )->post_content, "Keep stored blocks byte identical after reading $kind." );
		}
	} finally {
		$restore();
		wp_set_current_user( $author );
		foreach ( $saved as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		foreach ( $created as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
