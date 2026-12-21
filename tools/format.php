<?php
/**
 * Apply the repository rules. PHPCBF 3 returns 1 when fixes were successful.
 * Composer runs the read-only check immediately afterwards.
 */

$binary = dirname( __DIR__ ) . '/vendor/squizlabs/php_codesniffer/bin/phpcbf';
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $binary ), $status );
exit( 1 === $status ? 0 : $status );
