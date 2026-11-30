<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Bulk' ) ) :

	/**
	 * Apply one change to many tickets by dispatching the single ticket endpoints internally, so that
	 * permissions, validation and hooks of those endpoints are inherited.
	 */
	final class WPSC_REST_Bulk {

		/**
		 * Maximum number of ticket ids per request.
		 */
		const MAX_IDS = 100;

		/**
		 * Fields accepted by action=update.
		 *
		 * @var array
		 */
		private static $fields = array( 'status', 'priority', 'category', 'assigned_agent' );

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

			register_rest_route(
				'supportcandy/v2',
				'/tickets/bulk',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'bulk' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				)
			);
		}

		/**
		 * Permission: active agents. Validation of the body happens in the handler, so that nothing about the request
		 * is revealed to callers who may not use this endpoint.
		 *
		 * @return bool|WP_Error
		 */
		public static function permission() {

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}
			if ( ! WPSC_Current_User::$current_user->is_agent ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 403 ) );
			}
			return true;
		}

		/**
		 * Parameter error in the WordPress core shape
		 *
		 * @param string $param - parameter name.
		 * @param string $message - message.
		 * @return WP_Error
		 */
		private static function invalid_param( $param, $message ) {

			return new WP_Error(
				'rest_invalid_param',
				'Invalid parameter(s): ' . $param,
				array(
					'status' => 400,
					'params' => array( $param => $message ),
				)
			);
		}

		/**
		 * Parse a list of positive integers from an array or a comma separated string.
		 *
		 * @param mixed $value - raw value.
		 * @return array|false - unique ids in the given order, or false when malformed.
		 */
		private static function parse_id_list( $value ) {

			if ( is_int( $value ) ) {
				$value = array( $value );
			} elseif ( is_string( $value ) ) {
				$value = explode( ',', $value );
			}
			if ( ! is_array( $value ) || ! $value ) {
				return false;
			}

			$ids = array();
			foreach ( $value as $id ) {
				$id = is_string( $id ) ? trim( $id ) : $id;
				if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
					return false;
				}
				$ids[] = (int) $id;
			}

			return array_values( array_unique( $ids ) );
		}

		/**
		 * Bulk request
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function bulk( $request ) {

			$current_user = WPSC_Current_User::$current_user;

			// ids.
			$ids = self::parse_id_list( $request->get_param( 'ids' ) );
			if ( false === $ids || count( $ids ) > self::MAX_IDS ) {
				return self::invalid_param( 'ids', 'Send 1 to ' . self::MAX_IDS . ' distinct positive integers.' );
			}

			// action.
			$action = null === $request->get_param( 'action' ) ? 'update' : $request->get_param( 'action' );
			if ( ! is_string( $action ) || ! in_array( $action, array( 'update', 'delete', 'restore' ), true ) ) {
				return self::invalid_param( 'action', 'Must be update, delete or restore.' );
			}

			// fields.
			$fields = array();
			foreach ( array( 'status', 'priority', 'category' ) as $slug ) {
				$value = $request->get_param( $slug );
				if ( null === $value ) {
					continue;
				}
				$parsed = self::parse_id_list( $value );
				if ( false === $parsed || count( $parsed ) !== 1 || is_array( $value ) ) {
					return self::invalid_param( $slug, 'Must be an integer id.' );
				}
				$fields[ $slug ] = $parsed[0];
			}
			$value = $request->get_param( 'assigned_agent' );
			if ( null !== $value ) {
				$parsed = self::parse_id_list( $value );
				if ( false === $parsed ) {
					return self::invalid_param( 'assigned_agent', 'Must be a list of agent ids (at least one).' );
				}
				$fields['assigned_agent'] = $parsed;
			}

			if ( 'update' === $action && ! $fields ) {
				return new WP_Error( 'no_changes_requested', 'Send at least one of status, priority, category or assigned_agent.', array( 'status' => 400 ) );
			}
			if ( 'update' !== $action && $fields ) {
				return new WP_Error( 'invalid_combination', 'delete and restore take no fields.', array( 'status' => 400 ) );
			}

			// every value must exist (checked once, up front).
			$models = array(
				'status'   => 'WPSC_Status',
				'priority' => 'WPSC_Priority',
				'category' => 'WPSC_Category',
			);
			foreach ( $models as $slug => $model ) {
				if ( isset( $fields[ $slug ] ) ) {
					$object = new $model( $fields[ $slug ] );
					if ( ! $object->id ) {
						return new WP_Error( 'invalid_value', 'Invalid ' . $slug . '!', array( 'status' => 400 ) );
					}
				}
			}
			if ( isset( $fields['assigned_agent'] ) ) {
				foreach ( $fields['assigned_agent'] as $agent_id ) {
					$agent = new WPSC_Agent( $agent_id );
					if ( ! $agent->id ) {
						return new WP_Error( 'invalid_value', 'Invalid assigned_agent!', array( 'status' => 400 ) );
					}
				}
			}

			// a closing status needs the caller's role in allow-close-ticket. It depends on the caller, not on the ticket.
			// When an add-on hooks wpsc_it_action_close_flag it may decide per ticket, so each ticket is then decided by the single endpoint.
			if ( ! has_filter( 'wpsc_it_action_close_flag' ) && isset( $fields['status'] ) && in_array( $fields['status'], array_map( 'intval', WPSC_Functions::get_closed_statuses() ), true ) ) {
				$gs      = get_option( 'wpsc-gs-general' );
				$allowed = isset( $gs['allow-close-ticket'] ) && is_array( $gs['allow-close-ticket'] ) ? $gs['allow-close-ticket'] : array();
				if ( ! in_array( $current_user->agent->role, $allowed ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- stored values mix strings and integers.
					return new WP_Error( 'close_not_allowed', 'Your role is not allowed to close tickets.', array( 'status' => 403 ) );
				}
			}

			// time budget.
			$max_time = (int) ini_get( 'max_execution_time' );
			$default  = $max_time > 0 ? min( 20, 0.7 * $max_time ) : 20;
			$budget   = (float) apply_filters( 'wpsc_rest_bulk_time_budget', $default );
			$start    = microtime( true );

			$summary = array(
				'requested'     => count( $ids ),
				'succeeded'     => 0,
				'failed'        => 0,
				'not_processed' => 0,
			);
			$results = array();

			WPSC_Individual_Ticket::$ticket = null;
			try {
				foreach ( $ids as $id ) {

					if ( ( microtime( true ) - $start ) >= $budget ) {
						$results[] = self::not_processed( $id );
						++$summary['not_processed'];
						++$summary['failed'];
						continue;
					}

					$result    = self::process( $id, $action, $fields );
					$results[] = $result;
					if ( $result['success'] ) {
						++$summary['succeeded'];
					} else {
						++$summary['failed'];
					}

					WPSC_Individual_Ticket::$ticket = null;
				}
			} finally {
				WPSC_Individual_Ticket::$ticket = null;
			}

			return new WP_REST_Response(
				array(
					'summary'   => $summary,
					'truncated' => $summary['not_processed'] > 0,
					'results'   => $results,
				),
				200
			);
		}

		/**
		 * Result item of an id that was not processed
		 *
		 * @param int $id - ticket id.
		 * @return array
		 */
		private static function not_processed( $id ) {

			return array(
				'id'      => $id,
				'success' => false,
				'applied' => array(),
				'error'   => array(
					'code'    => 'not_processed',
					'message' => 'Time budget exhausted. Send this id again.',
					'status'  => 503,
				),
			);
		}

		/**
		 * Dispatch the single ticket endpoint for one id and turn the response into a result item.
		 *
		 * @param int    $id - ticket id.
		 * @param string $action - update, delete or restore.
		 * @param array  $fields - requested fields.
		 * @return array
		 */
		private static function process( $id, $action, $fields ) {

			if ( 'delete' === $action ) {
				$sub = new WP_REST_Request( 'DELETE', '/supportcandy/v2/tickets/' . $id );
			} elseif ( 'restore' === $action ) {
				$sub = new WP_REST_Request( 'POST', '/supportcandy/v2/tickets/' . $id . '/restore' );
			} else {
				$sub  = new WP_REST_Request( 'POST', '/supportcandy/v2/tickets/' . $id . '/update-fields' );
				$body = $fields;
				if ( isset( $body['assigned_agent'] ) ) {
					$body['assigned_agent'] = implode( ',', $body['assigned_agent'] );
				}
				$sub->set_body_params( $body );
			}

			$response = rest_do_request( $sub );
			$status   = $response->get_status();
			$data     = $response->get_data();

			// errors: the legacy shape wraps a WP_Error object, the standard shape is an array.
			if ( $status < 200 || $status >= 300 ) {
				return array(
					'id'      => $id,
					'success' => false,
					'applied' => array(),
					'error'   => self::normalise_error( $data, $status ),
				);
			}

			if ( 'update' !== $action ) {
				return array(
					'id'      => $id,
					'success' => true,
					'applied' => array(),
				);
			}

			// the single endpoint answers 200 even when it silently skipped a field: compare with what was asked.
			$applied = array();
			$skipped = array();
			foreach ( $fields as $slug => $wanted ) {
				$actual = is_array( $data ) && isset( $data[ $slug ] ) ? $data[ $slug ] : null;
				if ( 'assigned_agent' === $slug ) {
					$actual = array_map( 'intval', (array) $actual );
					$same   = ! array_diff( $actual, $wanted ) && ! array_diff( $wanted, $actual );
				} else {
					$same = (int) $actual === (int) $wanted;
				}
				if ( $same ) {
					$applied[] = $slug;
				} else {
					$skipped[] = $slug;
				}
			}

			$result = array(
				'id'      => $id,
				'success' => ! $skipped,
				'applied' => $applied,
			);
			if ( $skipped ) {
				$result['skipped'] = $skipped;
				$result['error']   = array(
					'code'    => 'field_not_permitted',
					'message' => 'Some fields could not be changed for this ticket.',
					'status'  => 403,
					'fields'  => $skipped,
				);
			}

			return $result;
		}

		/**
		 * Normalise an error response of a sub-request
		 *
		 * @param mixed $data - response data.
		 * @param int   $status - HTTP status.
		 * @return array
		 */
		private static function normalise_error( $data, $status ) {

			$code    = 'error';
			$message = 'Request failed.';

			if ( is_wp_error( $data ) ) {
				$code    = $data->get_error_code();
				$message = $data->get_error_message();
			} elseif ( is_array( $data ) && isset( $data['code'] ) ) {
				$code    = $data['code'];
				$message = isset( $data['message'] ) ? $data['message'] : $message;
			} elseif ( is_array( $data ) && isset( $data['errors'] ) && is_array( $data['errors'] ) ) {
				$code    = (string) array_key_first( $data['errors'] );
				$message = (string) ( reset( $data['errors'] )[0] ?? $message );
			}

			return array(
				'code'    => (string) $code,
				'message' => (string) $message,
				'status'  => (int) $status,
			);
		}
	}

	WPSC_REST_Bulk::init();
endif;
