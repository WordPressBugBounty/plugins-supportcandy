<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

$wpsc_acb_settings = get_option( 'wpsc-ps-acb-chatbot-settings', array() );

// Load includes (settings, admin & cron hooks) so the settings UI stays reachable regardless of status.
foreach ( glob( __DIR__ . '/includes/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}

// Load models and the reaction / status values regardless of status too: they only read and describe
// stored chat sessions (no chatbot behaviour), and the AI ChatBot reports need them to show past
// sessions after the chatbot has been turned off.
foreach ( glob( __DIR__ . '/models/*.php' ) as $wpsc_file ) {
	include_once $wpsc_file;
}
require_once __DIR__ . '/controller/class-wpsc-acb-reaction.php';
require_once __DIR__ . '/controller/class-wpsc-acb-status.php';

// Load the rest of the chatbot's functionality only when it's enabled.
if ( ! empty( $wpsc_acb_settings['status'] ) && '1' === $wpsc_acb_settings['status'] ) {

	// Load controller.
	foreach ( glob( __DIR__ . '/controller/*.php' ) as $wpsc_file ) {
		include_once $wpsc_file;
	}

	// Load tools.
	foreach ( glob( __DIR__ . '/tools/*.php' ) as $wpsc_file ) {
		include_once $wpsc_file;
	}

	// Load providers.
	require_once __DIR__ . '/providers/class-wpsc-aibot-provider-interface.php';
	foreach ( glob( __DIR__ . '/providers/*.php' ) as $wpsc_file ) {
		if ( $wpsc_file === __DIR__ . '/providers/class-wpsc-aibot-provider-interface.php' ) {
			continue;
		}
		include_once $wpsc_file;
	}

	// Load ui templates.
	foreach ( glob( __DIR__ . '/templates/*.php' ) as $wpsc_file ) {
		include_once $wpsc_file;
	}
}
