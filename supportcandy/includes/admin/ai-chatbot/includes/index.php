<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load settings.
foreach ( glob( __DIR__ . '/settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
