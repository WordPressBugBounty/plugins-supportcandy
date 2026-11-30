<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Ticket_Lifecycle' ) ) :

	final class WPSC_REST_Ticket_Lifecycle {

		/**
		 * Initialize this class
		 *
		 * @return void
		 */
		public static function init() {

			add_action( 'wpsc_rest_register_routes', array( __CLASS__, 'register_routes' ) );
		}

		/**
		 * Register routes
		 *
		 * @return void
		 */
		public static function register_routes() {

			// restore a deleted ticket.
			register_rest_route(
				'supportcandy/v2',
				'/tickets/(?P<id>\d+)/restore',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'restore' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => array( 'WPSC_REST_Individual_Ticket', 'validate_id' ),
						),
					),
					'permission_callback' => array( __CLASS__, 'restore_permission' ),
				)
			);
		}

		/**
		 * Permission check for restore. Same rules as the agent UI (ticket_restore()).
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return bool|WP_Error
		 */
		public static function restore_permission( $request ) {

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}

			$denied = new WP_Error( 'unauthorized', 'You are not authorized!', array( 'status' => 403 ) );

			$current_user = WPSC_Current_User::$current_user;
			if ( ! $current_user->is_agent ) {
				return $denied;
			}

			$ticket = new WPSC_Ticket( (int) $request->get_param( 'id' ) );
			if ( ! $ticket->id ) {
				return $denied;
			}

			WPSC_Individual_Ticket::$ticket = $ticket;
			if ( ! WPSC_Individual_Ticket::has_ticket_cap( 'view' ) || ! WPSC_Individual_Ticket::has_ticket_cap( 'dtt' ) ) {
				return $denied;
			}

			// Let add-ons block the action (for example merged child tickets).
			if ( apply_filters( 'wpsc_restricted_ticket_action', false, $ticket, 'restore' ) ) {
				return $denied;
			}

			return true;
		}

		/**
		 * Restore a deleted ticket
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function restore( $request ) {

			$ticket = WPSC_Individual_Ticket::$ticket;
			if ( ! $ticket || (int) $ticket->id !== (int) $request->get_param( 'id' ) ) {
				$ticket                         = new WPSC_Ticket( (int) $request->get_param( 'id' ) );
				WPSC_Individual_Ticket::$ticket = $ticket;
			}

			if ( $ticket->is_active ) {
				return new WP_Error( 'ticket_not_deleted', 'Ticket is not deleted!', array( 'status' => 409 ) );
			}

			WPSC_Individual_Ticket::restore_ticket();
			WPSC_Email_Notifications::send_background_emails();

			return new WP_REST_Response(
				array(
					'success'  => true,
					'id'       => (int) $ticket->id,
					'restored' => true,
				),
				200
			);
		}
	}

	WPSC_REST_Ticket_Lifecycle::init();
endif;
