<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

foreach ( glob( __DIR__ . '/admin/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load models.
foreach ( glob( __DIR__ . '/models/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
