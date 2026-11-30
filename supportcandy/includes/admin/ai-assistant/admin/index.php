<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

// Load provider interface first so implementation classes can be parsed safely.
$wpsc_provider_interface_file = __DIR__ . '/interfaces/class-wpsc-ps-ait-provider-interfaces.php';
if ( file_exists( $wpsc_provider_interface_file ) ) {
	include_once $wpsc_provider_interface_file;
}

// Load remaining interface-related classes.
foreach ( glob( __DIR__ . '/interfaces/*.php' ) as $wpsc_file ) {
	if ( $wpsc_file === $wpsc_provider_interface_file ) {
		continue;
	}
	include_once $wpsc_file;
}

// Load AI training.
foreach ( glob( __DIR__ . '/ai-training/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

$wpsc_ai_settings = get_option( 'wpsc-ps-ai-assistant-settings', array() );

// Load auto draft, polish reply & ticket summary only when the AI assistant is enabled.
if ( ! empty( $wpsc_ai_settings['status'] ) && '1' === $wpsc_ai_settings['status'] ) {

	// Load auto draft.
	foreach ( glob( __DIR__ . '/auto-draft/*.php' ) as $wpsc_file ) {
		include_once $wpsc_file;
	}

	// Load polish reply.
	foreach ( glob( __DIR__ . '/polish-reply/*.php' ) as $wpsc_file ) {
		include_once $wpsc_file;
	}
}

// Load AI assistant settings.
foreach ( glob( __DIR__ . '/settings/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load common classes.
foreach ( glob( __DIR__ . '/common/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
