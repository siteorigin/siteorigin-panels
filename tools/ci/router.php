<?php
/** Router for the test suite's loopback-only WordPress process. */
$resource = rawurldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
if ( preg_match( '~(?:^|/)(?:\.|wp-config|database/|db\.php|[^/]*\.log$)~i', $resource ) ) {
	http_response_code( 404 );
	return;
}
$directory = getcwd();
if ( is_file( $directory . $resource ) || is_file( $directory . $resource . '/index.php' ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $directory . '/index.php';
