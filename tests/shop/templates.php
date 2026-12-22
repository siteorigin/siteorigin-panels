<?php
/** The selected shop uses a catalog template even when its author saved a different one. */
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Mirror;

return static function ( int $shop, callable $expect ) {
	$read                         = static function ( $id ) {
		return get_post_meta( $id )['_wp_page_template'][0] ?? '';
	};
	$before                       = Documents::read( $shop );
	$layout                       = $before['layout'];
	$layout['widgets'][0]['text'] = 'New shop opening hours';
	$copy                         = new Mirror( $layout );
	$body                         = $copy->html( $shop );
	$expect( strpos( $body, 'New shop opening hours' ) !== false, 'Prepare the new shop description.' );
	$template = $read( $shop );
	$visible  = get_page_template_slug( $shop );
	$result   = Documents::write( $shop, $layout, $copy );
	clean_post_cache( $shop );
	$current = Documents::read( $shop );
	$expect(
		$result === $shop,
		'Shop edit failed ' . ( is_wp_error( $result ) ? $result->get_error_code() : 'without a result' ) .
		' with template ' . $visible . ', changed body ' . (int) ( $current['content'] !== $before['content'] ) .
		' and changed layout ' . (int) ( $current['layout'] !== $before['layout'] ) . '.'
	);
	$expect( $current['layout'] === $layout && $current['content'] === $body, 'Save both parts of the shop document.' );
	$expect( $read( $shop ) === $template && get_page_template_slug( $shop ) === $visible, 'Keep the stored and virtual templates after an ordinary save.' );
	$expect( Conversion::run( $shop, 'block', true ) === $shop, 'Convert the shop to a Layout block.' );
	$expect( $read( $shop ) === $template && get_page_template_slug( $shop ) === $visible, 'Keep the original templates after converting in place.' );
	$expect( Documents::restore( $shop ) === $shop, 'Undo the shop conversion.' );
	clean_post_cache( $shop );
	$expect( Documents::read( $shop ) === $current && $read( $shop ) === $template, 'Undo without changing the body, layout or template.' );
	foreach ( array( '', 'custom-market.php' ) as $saved ) {
		if ( $saved === '' ) {
			delete_post_meta( $shop, '_wp_page_template' );
		} else {
			update_post_meta( $shop, '_wp_page_template', $saved );
		}
		$draft = Conversion::run( $shop, 'block' );
		$expect( is_int( $draft ) && $draft > 0 && $draft !== $shop, 'Prepare a block draft from the configured shop.' );
		try {
			$expect( get_post_status( $draft ) === 'draft', 'Keep the shop copy unpublished.' );
			$expect( $read( $draft ) === $saved, 'Only transfer the real template selected by the author.' );
			$expect( $read( $shop ) === $saved && Documents::read( $shop ) === $current, 'Draft conversion cannot change the original shop.' );
		} finally {
			wp_delete_post( $draft, true );
		}
	}
};
