<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load cards settings.
foreach ( glob( __DIR__ . '/cards/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load widgets settings.
foreach ( glob( __DIR__ . '/widgets/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
