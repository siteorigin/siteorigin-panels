<?php
namespace SiteOrigin\Panels;

/**
 * Some Polylang callers supply only keys and sync. Accept those calls on
 * the registered instance while keeping the five-parameter parent API
 * available to extensions that declare all five arguments as required.
 */
final class PolylangFilters extends Translations {
	public function copy_panels_data( $keys, $sync = false, $from = 0, $to = 0, $lang = '' ) {
		return parent::copy_panels_data( $keys, $sync, $from, $to, $lang );
	}
}
