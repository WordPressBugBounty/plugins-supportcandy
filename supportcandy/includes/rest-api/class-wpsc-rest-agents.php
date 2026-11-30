<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Agents' ) ) :

	final class WPSC_REST_Agents {

		/**
		 * Prevent data from sending
		 *
		 * @var array
		 */
		public static $prevent_data = array();

		/**
		 * Initialize this class
		 *
		 * @return void
		 */
		public static function init() {

			add_action( 'init', array( __CLASS__, 'load_prevent_data' ) );
			add_action( 'wpsc_rest_register_routes', array( __CLASS__, 'register_routes' ) );
		}

		/**
		 * Load prevent slugs
		 *
		 * @return void
		 */
		public static function load_prevent_data() {

			self::$prevent_data = apply_filters( 'wpsc_rest_prevent_agent_data', array( 'user', 'customer', 'role', 'workload', 'unresolved_count', 'is_active' ) );
		}

		/**
		 * Register routes
		 *
		 * @return void
		 */
		public static function register_routes() {

			// list categories.
			register_rest_route(
				'supportcandy/v2',
				'/agents',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_agents' ),
					'args'                => array(
						'page'     => array(
							'default'           => 1,
							'validate_callback' => array( 'WPSC_REST_API', 'validate_integer_value' ),
							'sanitize_callback' => array( 'WPSC_REST_API', 'sanitize_page' ),
						),
						'per_page' => array(
							'default'           => 20,
							'validate_callback' => array( 'WPSC_REST_API', 'validate_integer_value' ),
							'sanitize_callback' => array( 'WPSC_REST_API', 'sanitize_per_page' ),
						),
						'search'   => array(
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'include'  => self::get_include_arg(),
					),
					'permission_callback' => array( __CLASS__, 'include_permission' ),
				),
			);

			// list individual category.
			register_rest_route(
				'supportcandy/v2',
				'/agents/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_individual_agent' ),
					'args'                => array(
						'id'      => array(
							'validate_callback' => array( __CLASS__, 'validate_id' ),
						),
						'include' => self::get_include_arg(),
					),
					'permission_callback' => array( __CLASS__, 'include_permission' ),
				),
			);
		}

		/**
		 * Argument definition of include
		 *
		 * @return array
		 */
		private static function get_include_arg() {

			return array(
				'default'           => '',
				'description'       => 'Comma separated extras to add to each agent: role, workload.',
				'type'              => 'string',
				'validate_callback' => array( __CLASS__, 'validate_include' ),
			);
		}

		/**
		 * Include tokens this site allows. Sites can switch them off with the filter.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return array
		 */
		private static function get_allowed_includes( $request ) {

			return (array) apply_filters( 'wpsc_rest_agent_allowed_includes', array( 'role', 'workload' ), $request );
		}

		/**
		 * Parse the include parameter into a list of unique tokens.
		 *
		 * @param mixed $param - parameter value.
		 * @return array
		 */
		private static function parse_include( $param ) {

			if ( ! is_string( $param ) || '' === trim( $param ) ) {
				return array();
			}
			return array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $param ) ), 'strlen' ) ) );
		}

		/**
		 * Validate include: every token must be known.
		 *
		 * @param mixed           $param - parameter value.
		 * @param WP_REST_Request $request - request object.
		 * @return boolean
		 */
		public static function validate_include( $param, $request ) {

			if ( '' === $param ) {
				return true;
			}
			if ( ! is_string( $param ) ) {
				return false;
			}
			return ! array_diff( self::parse_include( $param ), self::get_allowed_includes( $request ) );
		}

		/**
		 * Permission: logged in users (unchanged). A known include token the caller may not use is refused here,
		 * before any data is read.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return bool|WP_Error
		 */
		public static function include_permission( $request ) {

			if ( ! is_user_logged_in() ) {
				return false;
			}

			$current_user = WPSC_Current_User::$current_user;
			$is_admin     = WPSC_Functions::is_site_admin();

			foreach ( self::parse_include( $request->get_param( 'include' ) ) as $token ) {

				$allowed = false;
				if ( 'role' === $token ) {
					$allowed = $is_admin || $current_user->is_agent;
				} elseif ( 'workload' === $token ) {
					$allowed = $is_admin || (
						$current_user->is_agent && (
							$current_user->agent->has_cap( 'aa-unassigned' ) ||
							$current_user->agent->has_cap( 'aa-assigned-me' ) ||
							$current_user->agent->has_cap( 'aa-assigned-others' )
						)
					);
				}

				if ( ! $allowed ) {
					return new WP_Error( 'rest_forbidden_param', 'You are not allowed to use include=' . $token . '.', array( 'status' => 403 ) );
				}
			}

			return true;
		}

		/**
		 * Extra keys requested through include. Read from the raw row, so no query is made.
		 *
		 * @param array           $row - raw agent row (array).
		 * @param WP_REST_Request $request - request object.
		 * @return array
		 */
		private static function get_include_data( $row, $request ) {

			$extra  = array();
			$tokens = self::parse_include( $request->get_param( 'include' ) );

			if ( in_array( 'role', $tokens, true ) ) {
				$roles         = get_option( 'wpsc-agent-roles', array() );
				$role_id       = isset( $row['role'] ) ? (int) $row['role'] : 0;
				$extra['role'] = array(
					'id'    => $role_id,
					'label' => isset( $roles[ $role_id ]['label'] ) ? (string) $roles[ $role_id ]['label'] : null,
				);
			}

			if ( in_array( 'workload', $tokens, true ) ) {
				$is_group                  = ! empty( $row['is_agentgroup'] );
				$to_int                    = fn( $value ) => null === $value || '' === $value ? null : (int) $value;
				$extra['workload']         = $is_group ? null : $to_int( isset( $row['workload'] ) ? $row['workload'] : null );
				$extra['unresolved_count'] = $to_int( isset( $row['unresolved_count'] ) ? $row['unresolved_count'] : null );
			}

			return $extra;
		}

		/**
		 * Agents collection
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_agents( $request ) {

			$agents = WPSC_Agent::find(
				array(
					'page_no'        => $request->get_param( 'page' ),
					'items_per_page' => $request->get_param( 'per_page' ),
					'search'         => $request->get_param( 'search' ),
					'meta_query'     => array(
						'relation' => 'AND',
						array(
							'slug'    => 'is_active',
							'compare' => '=',
							'val'     => 1,
						),
					),
				),
				false
			);

			if ( $agents['results'] ) {
				$agents['results'] = array_map(
					fn( $agent ) => self::modify_response( $agent ) + self::get_include_data( $agent, $request ),
					$agents['results']
				);
			}

			return new WP_REST_Response( $agents, 200 );
		}

		/**
		 * Single agent
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_individual_agent( $request ) {

			$agent = new WPSC_Agent( $request->get_param( 'id' ) );
			$row   = $agent->to_array();
			$data  = self::modify_response( $row ) + self::get_include_data( $row, $request );
			return new WP_REST_Response( $data, 200 );
		}

		/**
		 * Modify response data appropriate for client side
		 *
		 * @param array $agent - agent array.
		 * @return array
		 */
		public static function modify_response( $agent ) {

			$current_user = WPSC_Current_User::$current_user;

			foreach ( $agent as $key => $value ) {

				// non-agents can see only basic agent details.
				if ( in_array( $key, self::$prevent_data ) || ( ! $current_user->is_agent && ! in_array( $key, array( 'id', 'name' ) ) ) ) {
					unset( $agent[ $key ] );
				}
			}

			return $agent;
		}

		/**
		 * Validate id
		 *
		 * @param string          $param - parameter value.
		 * @param WP_REST_Request $request - request object.
		 * @param string          $key - filter key.
		 * @return boolean
		 */
		public static function validate_id( $param, $request, $key ) {

			$error = new WP_Error( 'invalid_id', 'Invalid agent id', array( 'status' => 400 ) );
			$agent = new WPSC_Agent( $param );
			return $agent->id ? true : $error;
		}
	}
endif;

WPSC_REST_Agents::init();
