<?php // Silence is golden.
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load core.
foreach ( glob( __DIR__ . '/core/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
