<?php
namespace SiteOrigin\Panels;

final class WriteAborted extends \RuntimeException {
	private $error;

	public function __construct( \WP_Error $error ) {
		$this->error = $error;
		parent::__construct( $error->get_error_message() );
	}

	public function get_error() {
		return $this->error;
	}
}
