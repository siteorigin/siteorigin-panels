<?php
/** Gutenberg's explicit Hide applies to every viewport, unlike a responsive display setting. */
use SiteOrigin\Panels\Audience;
use SiteOrigin\Panels\BlockCopies;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Seo;

return static function ( array $layout, callable $create, callable $expect ) {
	$layout['widgets'][0]['text'] = 'Night timetable';
	$basic                        = serialize_block( Blocks::block( $layout ) );
	$attrs                        = array( 'metadata' => array( 'blockVisibility' => false ) );
	$hidden                       = Blocks::block( $layout, $attrs );
	$expect( '' === $hidden['innerHTML'] && '' === $hidden['attrs']['contentPreview'] && $hidden['attrs']['panelsData'] === $layout, 'Core Hide removes both readable copies without deleting editable settings.' );
	$expect( '' === Blocks::render( $hidden['attrs'], 'Night timetable' ), 'A direct render respects core Hide.' );
	$expect( '' === Blocks::render( array( 'panelsData' => $layout ), 'Night timetable', new WP_Block( $hidden ) ), 'The saved core choice survives attribute filtering.' );
	$expect( '' === apply_filters( 'pre_render_block', 'Night timetable', $hidden, null ), 'A cached Layout respects its stored Hide setting.' );
	$plan = Conversion::describe( $create( serialize_block( $hidden ) ) );
	$expect( isset( $plan['choices']['refresh'] ) && ! isset( $plan['choices']['builder'] ) && ! isset( $plan['choices']['portable'] ), 'Do not flatten the block visibility setting.' );
	$paragraph = '<!-- wp:paragraph --><p>Night directions</p><!-- /wp:paragraph -->';
	$public    = '<!-- wp:paragraph --><p>Day ticket office</p><!-- /wp:paragraph -->';
	$normal    = '<!-- wp:group --><div>' . $basic . $paragraph . '</div><!-- /wp:group -->';
	$group     = str_replace( '<!-- wp:group -->', '<!-- wp:group {"metadata":{"blockVisibility":false}} -->', $normal );
	$closed    = Blocks::sanitizeContent( $group, $normal );
	$child     = parse_blocks( $closed )[0]['innerBlocks'][0];
	$expect( '' === $child['innerHTML'] && $child['attrs']['panelsData'] === $layout, 'Hiding the parent refreshes a nested Layout without editing its data.' );
	$expect( Blocks::sanitizeContent( str_replace( ' {"metadata":{"blockVisibility":false}}', '', $closed ), $closed ) === $normal, 'Reopening the group restores its readable copy.' );
	$refresh = new BlockCopies( $group, false );
	$expect( $refresh->conditional() && $refresh->html() === $closed, 'Tools and the editor agree on hidden ancestors.' );
	$expect( Audience::markup( $group . $public ) === $public && Audience::contains( $group ), 'Static HTML excludes hidden groups but keeps adjacent public blocks.' );
	$expect( Audience::markup( str_replace( 'blockVisibility', 'block\u0056isibility', $group ) . $public ) === $public, 'Encoded visibility keys stay effective in widget markup.' );
	$id = $create( $group . $public );
	foreach ( array( Seo::analysis( '', $id ), Seo::media( '', $id ), get_the_excerpt( $id ), do_blocks( get_post( $id )->post_content ) ) as $part ) {
		$expect( false === strpos( $part, 'Night' ) && false !== strpos( $part, 'Day ticket office' ), 'Keep core Hide aligned across the front end, search analysis, media and excerpts.' );
	}
	foreach ( array( true, 'false', 0, null, array( 'viewport' => array( 'mobile' => false ) ) ) as $setting ) {
		$attrs['metadata']['blockVisibility'] = $setting;
		$block                                = Blocks::block( $layout, $attrs );
		$expect( false !== strpos( $block['innerHTML'], 'Night timetable' ) && false !== strpos( Blocks::render( $block['attrs'] ), 'Night timetable' ), 'Only a strict boolean false hides content on every viewport.' );
	}
};
