<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load widget classes.
foreach ( glob( __DIR__ . '/widgets/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
