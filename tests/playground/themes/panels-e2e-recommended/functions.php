<?php
/**
 * A theme recommends widgets by putting them in the recommended group, which
 * gives the Add Widget dialog a Recommended Widgets tab.
 */
add_filter(
	'siteorigin_panels_widgets',
	function ( $widgets ) {
		if ( isset( $widgets['Panels_E2E_Text_Widget'] ) ) {
			$widgets['Panels_E2E_Text_Widget']['groups'] = array( 'recommended' );
		}

		return $widgets;
	},
	20
);
