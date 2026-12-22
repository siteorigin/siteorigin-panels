<?php
/** A theme can call the dynamic renderer directly, pre-render a cached child or strip attributes. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;

return static function ( array $layout, callable $expect ) {
	$prior           = $GLOBALS['post'] ?? null;
	$admin           = get_current_user_id();
	$calls           = 0;
	$allow           = false;
	$seen            = array();
	$rule            = array( 'disable_logged_out' => true );
	$guard           = static function ( $value, $settings, $node ) use ( &$seen, &$allow, $rule ) {
		if ( $settings !== $rule ) {
			return $value;
		}
		$seen[] = $node['blockName'] ?? '';
		return $allow;
	};
	$count           = static function ( $enabled ) use ( &$calls ) {
		++$calls;
		return $enabled;
	};
	$bare            = Blocks::block( $layout );
	$closed          = Blocks::block( $layout, array( 'siteoriginPremium' => $rule ) );
	$group           = parse_blocks(
		'<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div>' .
		'<!-- wp:paragraph --><p>Coastal access conditions</p><!-- /wp:paragraph -->' .
		'<!-- wp:group --><section>' . serialize_block( $bare ) . '</section><!-- /wp:group -->' .
		'</div><!-- /wp:group -->'
	)[0];
	$copy            = serialize( $group );
	$outside         = '<!-- wp:paragraph --><p>Public opening times</p><!-- /wp:paragraph -->';
	$content         = serialize_block( $group ) . $outside;
	$stored          = new WP_Block( $closed );
	$parent          = new WP_Block( $group );
	$cached          = 'Coastal access copy';
	$GLOBALS['post'] = null;
	add_filter( 'siteorigin_panels_output_widget', $count );
	add_filter( 'siteorigin_premium_block_visible', $guard, PHP_INT_MAX, 3 );
	try {
		wp_set_current_user( 0 );
		$expect( '' === Blocks::render( $closed['attrs'], $cached ), 'A direct callback needs the visibility decision.' );
		$expect( in_array( Editor::BLOCK, $seen, true ), 'Identify the Layout to the visibility provider.' );
		$expect( '' === Blocks::render( $bare['attrs'], $cached, $stored ), 'A missing live rule cannot cancel a stored rule.' );
		$expect( '' === Blocks::render( array( 'siteoriginPremium' => $rule ), $cached ), 'Check the block before falling back to cached HTML.' );
		$expect( '' === $stored->render(), 'A directly rendered WP_Block cannot skip its own rule.' );
		$expect( '' === render_block( $closed ), 'A rendered denied Layout is empty.' );
		$expect( '' === apply_filters( 'pre_render_block', $cached, $closed, null ), 'Respect a cached block decision.' );
		$expect( '' === apply_filters( 'pre_render_block', $cached, $bare, $parent ), 'A cached child cannot skip the parent decision.' );
		$inner = Blocks::normalize( $group['innerBlocks'][1], null, $parent );
		$leaf  = Blocks::normalize( $bare, null, new WP_Block( $inner ) );
		$expect( '' === Blocks::render( $bare['attrs'], $cached, new WP_Block( $leaf ) ), 'Keep denial through an intermediate Group.' );
		$expect( false === strpos( $parent->render(), 'Coastal access' ), 'A directly rendered Group must not run its protected descendants.' );
		$view = do_blocks( $content );
		$expect( false === strpos( $view, 'Coastal access' ) && false !== strpos( $view, 'Public opening times' ), 'Retain only content outside the denied Group.' );
		$expect( 0 === $calls, 'Do not execute widgets and discard their output later.' );
		wp_set_current_user( $admin );
		$allow = true;
		$expect( false !== strpos( Blocks::render( $bare['attrs'], $cached, $stored ), 'Coastal access notes' ), 'A matching reader can open the stored Layout.' );
		$expect( false !== strpos( do_blocks( $content ), 'Coastal access notes' ) && $calls > 0, 'Permit descendants for an authorized reader.' );
		$expect( serialize( $group ) === $copy, 'Keep runtime decisions outside the source tree.' );
		remove_filter( 'siteorigin_premium_block_visible', $guard, PHP_INT_MAX );
		if ( ! has_filter( 'siteorigin_premium_block_visible' ) ) {
			$calls = 0;
			$expect( '' === Blocks::render( $bare['attrs'], $cached, $stored ), 'Do not retain an earlier grant without the active provider.' );
			$view = do_blocks( $content );
			$expect( ! $calls && false === strpos( $view, 'Coastal access' ) && false !== strpos( $view, 'Public opening times' ), 'A Group protects all its children even after the provider is disabled.' );
		}
	} finally {
		remove_filter( 'siteorigin_premium_block_visible', $guard, PHP_INT_MAX );
		remove_filter( 'siteorigin_panels_output_widget', $count );
		wp_set_current_user( $admin );
		$GLOBALS['post'] = $prior;
	}
};
