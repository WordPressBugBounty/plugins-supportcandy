<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load general settings.
foreach ( glob( __DIR__ . '/general-settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load dashboard settings.
foreach ( glob( __DIR__ . '/dashboard-settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load text editor settings.
foreach ( glob( __DIR__ . '/text-editor-settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load miscellaneous settings.
foreach ( glob( __DIR__ . '/miscellaneous-settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load working hrs.
foreach ( glob( __DIR__ . '/working-hrs/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load appearance.
foreach ( glob( __DIR__ . '/appearence/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load appearance.
foreach ( glob( __DIR__ . '/ticket-tags/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
