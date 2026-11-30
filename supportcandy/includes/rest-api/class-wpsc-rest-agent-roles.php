<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Agent_Roles' ) ) :

	/**
	 * Read-only access to agent roles and their capabilities.
	 */
	final class WPSC_REST_Agent_Roles {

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

			// list roles (site admin).
			register_rest_route(
				'supportcandy/v2',
				'/agent-roles',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_roles' ),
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
					),
					'permission_callback' => array( __CLASS__, 'list_permission' ),
				)
			);

			// individual role (site admin, or an agent reading their own role).
			register_rest_route(
				'supportcandy/v2',
				'/agent-roles/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_individual_role' ),
					'permission_callback' => array( __CLASS__, 'individual_permission' ),
				)
			);
		}

		/**
		 * Error for callers who may not read roles
		 *
		 * @return WP_Error
		 */
		private static function forbidden() {

			return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 403 ) );
		}

		/**
		 * Permission for the role list: site admins.
		 *
		 * @return bool|WP_Error
		 */
		public static function list_permission() {

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}
			return WPSC_Functions::is_site_admin() ? true : self::forbidden();
		}

		/**
		 * Permission for a single role: site admins, or an active agent reading their own role.
		 * Existence is checked after this, so a foreign role gives the same answer whether it exists or not.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return bool|WP_Error
		 */
		public static function individual_permission( $request ) {

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}

			$current_user = WPSC_Current_User::$current_user;
			$id           = (int) $request->get_url_params()['id'];
			if ( WPSC_Functions::is_site_admin() || ( $current_user->is_agent && (int) $current_user->agent->role === $id ) ) {
				return true;
			}

			return self::forbidden();
		}

		/**
		 * Response array of a role
		 *
		 * @param int   $id - role id.
		 * @param array $role - stored role.
		 * @return array
		 */
		private static function format_role( $id, $role ) {

			$caps = isset( $role['caps'] ) && is_array( $role['caps'] ) ? $role['caps'] : array();

			return array(
				'id'        => (int) $id,
				'label'     => isset( $role['label'] ) ? (string) $role['label'] : '',
				'is_system' => in_array( (int) $id, array( 1, 2 ), true ),
				'caps'      => array_map( 'boolval', $caps ),
			);
		}

		/**
		 * Role collection
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_REST_Response
		 */
		public static function get_roles( $request ) {

			$roles = get_option( 'wpsc-agent-roles', array() );
			ksort( $roles );

			$per_page = (int) $request->get_param( 'per_page' );
			$page     = (int) $request->get_param( 'page' );
			$total    = count( $roles );

			$offset = ( max( $page, 1 ) - 1 ) * $per_page;
			if ( ! is_int( $offset ) ) { // a huge page number overflows to float.
				$offset = PHP_INT_MAX;
			}

			$slice   = array_slice( $roles, $offset, $per_page, true );
			$results = array();
			foreach ( $slice as $id => $role ) {
				$results[] = self::format_role( $id, $role );
			}

			return new WP_REST_Response(
				WPSC_Functions::parse_response(
					$results,
					$total,
					array(
						'items_per_page' => $per_page,
						'page_no'        => $page,
					)
				),
				200
			);
		}

		/**
		 * Single role
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_individual_role( $request ) {

			$id    = (int) $request->get_url_params()['id'];
			$roles = get_option( 'wpsc-agent-roles', array() );

			if ( ! isset( $roles[ $id ] ) ) {
				return new WP_Error( 'rest_not_found', 'Agent role not found.', array( 'status' => 404 ) );
			}

			return new WP_REST_Response( self::format_role( $id, $roles[ $id ] ), 200 );
		}
	}

	WPSC_REST_Agent_Roles::init();
endif;
