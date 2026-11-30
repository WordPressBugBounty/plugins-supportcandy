<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load tickets.
foreach ( glob( __DIR__ . '/tickets/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load agent settings.
foreach ( glob( __DIR__ . '/agent-settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load ticket form settings.
foreach ( glob( __DIR__ . '/custom-fields/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load ticket list settings.
foreach ( glob( __DIR__ . '/ticket-list/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load email notification settings.
foreach ( glob( __DIR__ . '/email-notifications/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load settings.
foreach ( glob( __DIR__ . '/settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Miscellaneous classes.
foreach ( glob( __DIR__ . '/misc/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Recent activities classes.
foreach ( glob( __DIR__ . '/recent-activities/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Customer classes.
foreach ( glob( __DIR__ . '/customers/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Onboarding wizard classes.
foreach ( glob( __DIR__ . '/onboarding/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// AI Assistant / AI ChatBot are loaded by class-wpsc-ai-legacy-compat.php (auto-included
// by the glob in supportcandy.php), which defers to Productivity Suite's copy if needed.
