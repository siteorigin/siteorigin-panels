<?php
defined( 'ABSPATH' ) || exit;
echo '<a class="pass-' . esc_attr( $preset ) . '" href="' . esc_url( $instance['url'] ) . '">' . esc_html( $instance['text'] ) . '</a>';
