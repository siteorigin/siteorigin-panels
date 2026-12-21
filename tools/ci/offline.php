<?php
/** Never deliver notifications from a test site. */
add_filter( 'pre_wp_mail', '__return_true' );
