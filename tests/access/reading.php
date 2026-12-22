<?php
/** Old readable copies can predate a content rule or the active visibility provider. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Plugin;

return static function ( array $layout, callable $expect ) {
	$admin                        = get_current_user_id();
	$previous                     = $GLOBALS['post'] ?? null;
	$query                        = $GLOBALS['wp_query'];
	$main                         = $GLOBALS['wp_the_query'];
	$pages                        = array();
	$calls                        = 0;
	$record                       = static function () use ( &$calls ) {
		++$calls;
		return 'Crossing callback';
	};
	$observe                      = static function ( $html ) use ( &$calls ) {
		if ( strpos( $html, 'Crossing' ) !== false ) {
			++$calls;
		}
		return $html;
	};
	$create                       = static function ( $body, $type = 'post', $excerpt = '' ) use ( &$pages, $expect ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $type,
					'post_title'   => 'Ferry service',
					'post_status'  => 'publish',
					'post_content' => $body,
					'post_excerpt' => $excerpt,
				)
			),
			true
		);
		$expect( is_int( $id ) && $id > 0, 'Prepare the earlier document.' );
		$pages[] = $id;
		return $id;
	};
	$select                       = static function ( $id ) {
		$GLOBALS['post']           = get_post( $id );
		$GLOBALS['wp_query']->post = $GLOBALS['post'];
		$GLOBALS['wp_query']->setup_postdata( $GLOBALS['post'] );
	};
	$hide                         = static function ( $id ) {
		update_post_meta(
			$id,
			'siteorigin_premium_meta',
			array(
				'toggle_visibility' => array(
					'action'   => 'disable_logged_out',
					'target'   => 'content',
					'advanced' => array(),
					'content'  => array(
						'content_type'    => 'text',
						'message_tinymce' => 'Trail guide required',
					),
				),
			)
		);
	};
	$public                       = static function ( $text, $label ) use ( $expect ) {
		$expect( strpos( $text, 'Crossing' ) === false, "A withheld document appeared in $label." );
	};
	$layout['widgets'][0]['text'] = 'Crossing layout';
	$prefix                       = '<!-- wp:paragraph --><p>Crossing times</p><!-- /wp:paragraph -->';
	$raw                          = '<p>Crossing times [so_local_crossing]</p>';
	$block                        = serialize_block( Blocks::block( $layout ) );
	$GLOBALS['wp_query']          = new WP_Query();
	$GLOBALS['wp_the_query']      = $GLOBALS['wp_query'];
	add_shortcode( 'so_local_crossing', $record );
	add_filter( 'render_block_core/paragraph', $observe, 1 );
	try {
		$other   = $create( 'Unrelated article' );
		$classic = $create( $raw );
		$manual  = $create( $raw, 'post', 'Crossing summary' );
		$native  = $create( $prefix . $block );
		$leaf    = $create( $block, 'wp_block' );
		$parent  = $create( '<!-- wp:block {"ref":' . $leaf . '} /-->', 'wp_block' );
		$host    = $create( $prefix . '<!-- wp:block {"ref":' . $parent . '} /-->' );
		$teaser  = $create( $prefix . '<!--more-->Crossing after the link' . $block );
		$split   = $create( $prefix . '<!--nextpage-->Crossing on the second page' . $block );
		foreach ( array( $classic, $manual ) as $id ) {
			update_post_meta( $id, 'panels_data', $layout );
		}
		$targets = array(
			'classic'   => $classic,
			'authored'  => $manual,
			'blocks'    => $native,
			'reference' => $host,
			'teaser'    => $teaser,
			'split'     => $split,
		);
		foreach ( $targets as $label => $id ) {
			$select( $other );
			$expect( strpos( get_the_excerpt( $id ), 'Crossing' ) !== false, "Read the public $label summary." );
			$select( $id );
			$expect( strpos( apply_filters( 'the_content', get_post( $id )->post_content ), 'Crossing' ) !== false, "Read public $label text." );
			$hide( $id );
		}
		wp_set_current_user( 0 );
		foreach ( $targets as $label => $id ) {
			$select( $other );
			$before = Documents::read( $id );
			$calls  = 0;
			$public( get_the_excerpt( $id ), "the $label excerpt in a different loop" );
			$expect( get_the_ID() === $other && ! $calls, "The $label excerpt should not run the hidden body or change the active post." );
			$select( $id );
			$public( get_the_excerpt(), "the $label excerpt in its own loop" );
			$trims = 0;
			$trim  = static function ( $value ) use ( &$trims ) {
				++$trims;
				return $value;
			};
			add_filter( 'wp_trim_excerpt', $trim, 15 );
			try {
				$expect( strpos( get_the_excerpt( $other ), 'Unrelated article' ) !== false, 'Keep independent public excerpts.' );
				$expect( 1 === $trims, "Run third-party excerpt formatters once under the $label host." );
			} finally {
				remove_filter( 'wp_trim_excerpt', $trim, 15 );
			}
			$public( apply_filters( 'the_content', $before['content'] ), "the $label body" );
			$expect( get_the_ID() === $id, "Restore the $label loop after nested related posts." );
			if ( $id === $teaser || $id === $split ) {
				$part = get_the_content( 'The rest of the trip', false, get_post( $id ) );
				$expect( strpos( $part, 'Crossing times' ) !== false && $part !== $before['content'], "Core returned part of the original $label document." );
				$public( apply_filters( 'the_content', $part ), "the $label fragment" );
			}
			$expect( ! $calls, "Do not execute hidden blocks or shortcodes at $label." );
			add_filter( 'siteorigin_panels_filter_content_enabled', '__return_false' );
			try {
				$public( apply_filters( 'the_content', $before['content'] ), "the $label readable copy" );
				$public( Plugin::single()->generate_post_content( $before['content'] ), "the direct $label filter" );
			} finally {
				remove_filter( 'siteorigin_panels_filter_content_enabled', '__return_false' );
			}
			$expect( ! $calls && Documents::read( $id ) === $before, "Reading the $label copy cannot run callbacks or alter storage." );
		}
		wp_set_current_user( $admin );
		foreach ( $targets as $label => $id ) {
			delete_post_meta( $id, 'siteorigin_premium_meta' );
			$select( $id );
			$expect( strpos( get_the_excerpt(), 'Crossing' ) !== false, "Restore a public excerpt at $label." );
			$expect( strpos( apply_filters( 'the_content', get_post( $id )->post_content ), 'Crossing' ) !== false, "Restore the public body at $label." );
		}
		$intro     = '<!-- wp:paragraph --><p>Morning departures</p><!-- /wp:paragraph -->';
		$outro     = '<!-- wp:paragraph --><p>Evening arrivals</p><!-- /wp:paragraph -->';
		$begin     = '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div><!-- wp:columns --><div><!-- wp:column --><div>';
		$end       = '</div><!-- /wp:column --></div><!-- /wp:columns --></div><!-- /wp:group -->';
		$joined    = $create( $intro . $begin . $prefix . $block . $end . $outro );
		$original  = get_post( $joined )->post_content;
		$pagesBody = $intro . $begin . $prefix . '<!--nextpage-->' . $prefix . $block . '<!--nextpage-->' . $prefix . $end . $outro;
		$paged     = $create( $pagesBody );
		$select( $other );
		wp_set_current_user( 0 );
		$calls   = 0;
		$summary = get_the_excerpt( $joined );
		$public( $summary, 'automatic excerpt of nested native text and a Layout' );
		$public( wp_trim_excerpt( '', get_post( $joined ) ), 'a direct WordPress excerpt of the mixed page' );
		$expect( ! $calls && false !== strpos( $summary, 'Morning departures' ) && false !== strpos( $summary, 'Evening arrivals' ), 'Keep the public text around a conditional Group without running hidden native blocks.' );
		$expect( $original === get_post( $joined )->post_content && get_the_ID() === $other, 'Do not change the saved mixed page or the host loop.' );
		$select( $joined );
		$public( apply_filters( 'the_content', $original ), 'native text and a Layout within a hidden Group' );
		$expect( ! $calls, 'Skip the hidden native render callbacks.' );
		$parts    = array( $intro . $begin . $prefix, $prefix . $block, $prefix . $end . $outro );
		$filtered = apply_filters( 'content_pagination', $parts, get_post( $joined ) );
		$expect( array( $intro, '', $outro ) === $filtered, 'Keep original page numbers and neighboring bytes across a hidden Group.' );
		$postdata = generate_postdata( get_post( $paged ) );
		$expect( $postdata['pages'] === $filtered && 3 === $postdata['numpages'], 'Use the same protected pages when core splits the saved post.' );
		$expect( false !== strpos( get_post( $paged )->post_content, 'Crossing' ), 'Keep the original three-page body available for editing.' );
		$encoded = str_replace( 'siteoriginPremium', 'siteorigin\u0050remium', $begin );
		$expect( array( $intro, '' ) === apply_filters( 'content_pagination', array( $intro . $encoded, $prefix . $block ), get_post( $joined ) ), 'An escaped key in an unclosed Group must still protect the next page.' );
		if ( ! shortcode_exists( 'toggle_visibility' ) ) {
			$short = array( 'Start[toggle_visibility]' . $prefix, $block, 'Crossing[/toggle_visibility]End' );
			$expect( array( 'Start', '', 'End' ) === apply_filters( 'content_pagination', $short, get_post( $joined ) ), 'Preserve the public ends of a disabled shortcode across page breaks.' );
		}
		wp_set_current_user( $admin );
		if ( has_filter( 'siteorigin_premium_block_visible' ) ) {
			$expect( apply_filters( 'content_pagination', $parts, get_post( $joined ) ) === $parts, 'Keep pagination unchanged for an authorized reader.' );
		}
		$layout['grids'][0]['style'] = array( 'disable_logged_out' => true );
		update_post_meta( $classic, 'panels_data', $layout );
		wp_set_current_user( 0 );
		$select( $other );
		$public( get_the_excerpt( $classic ), 'the previous readable copy of a conditional row' );
		$expect( get_the_excerpt( $manual ) === 'Crossing summary', 'Keep the public author excerpt.' );
		wp_set_current_user( $admin );
		foreach ( array( '0', 'sample-pass' ) as $password ) {
			$expect(
				wp_update_post(
					array(
						'ID'            => $manual,
						'post_password' => $password,
					),
					true
				) === $manual,
				'Apply the reader password.'
			);
			wp_set_current_user( 0 );
			$select( $manual );
			$public( apply_filters( 'the_content', get_post( $manual )->post_content ), 'raw password protected text' );
			$public( get_the_excerpt( $manual ), 'password protected explicit summary' );
			if ( post_password_required( $manual ) ) {
				$prompt = get_the_content( null, false, get_post( $manual ) );
				$expect( strpos( apply_filters( 'the_content', $prompt ), 'post_password' ) !== false, 'Keep the WordPress password prompt.' );
			}
			wp_set_current_user( $admin );
		}
	} finally {
		remove_shortcode( 'so_local_crossing' );
		remove_filter( 'render_block_core/paragraph', $observe, 1 );
		wp_set_current_user( $admin );
		$GLOBALS['wp_query']     = $query;
		$GLOBALS['wp_the_query'] = $main;
		$GLOBALS['post']         = $previous;
		if ( $previous instanceof WP_Post && $query instanceof WP_Query ) {
			$query->setup_postdata( $previous );
		}
		foreach ( array_reverse( $pages ) as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
