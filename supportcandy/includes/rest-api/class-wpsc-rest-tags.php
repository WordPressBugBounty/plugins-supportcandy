<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Tags' ) ) :

	final class WPSC_REST_Tags {

		/**
		 * Initialize this class
		 *
		 * @return void
		 */
		public static function init() {

			add_action( 'wpsc_rest_register_routes', array( __CLASS__, 'register_routes' ) );

			// tags parameter on ticket create and update. Validated before any handler runs, so nothing is written on bad input.
			add_filter( 'rest_endpoints', array( __CLASS__, 'add_tags_arg' ) );
			add_filter( 'wpsc_rest_create_ticket', array( __CLASS__, 'set_create_ticket_tags' ), 20, 3 );
			add_action( 'wpsc_rest_update_ticket_field', array( __CLASS__, 'update_ticket_tags' ), 10, 4 );
		}

		/**
		 * Register routes
		 *
		 * @return void
		 */
		public static function register_routes() {

			// list tags.
			register_rest_route(
				'supportcandy/v2',
				'/tags',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_tags' ),
					'args'                => array(
						'per_page' => array(
							'default'           => 20,
							'validate_callback' => array( 'WPSC_REST_API', 'validate_integer_value' ),
							'sanitize_callback' => array( 'WPSC_REST_API', 'sanitize_per_page' ),
						),
						'page'     => array(
							'default'           => 1,
							'validate_callback' => array( 'WPSC_REST_API', 'validate_integer_value' ),
							'sanitize_callback' => array( 'WPSC_REST_API', 'sanitize_page' ),
						),
						'search'   => array(
							'default'           => '',
							'sanitize_callback' => function ( $param, $request, $key ) {
								return sanitize_text_field( $param );
							},
						),
						'orderby'  => array(
							'default'           => 'id',
							'validate_callback' => function ( $param, $request, $key ) {
								return in_array( $param, array( 'id', 'name' ), true );
							},
						),
						'order'    => array(
							'default'           => 'ASC',
							'validate_callback' => function ( $param, $request, $key ) {
								return is_string( $param ) && in_array( strtoupper( $param ), array( 'ASC', 'DESC' ), true );
							},
							'sanitize_callback' => function ( $param, $request, $key ) {
								return strtoupper( $param );
							},
						),
						'include'  => array(
							'default'           => '',
							'validate_callback' => array( __CLASS__, 'validate_include' ),
						),
					),
					'permission_callback' => array( __CLASS__, 'agent_permission' ),
				)
			);

			// individual tag.
			register_rest_route(
				'supportcandy/v2',
				'/tags/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_individual_tag' ),
					'permission_callback' => array( __CLASS__, 'agent_permission' ),
				)
			);
		}

		/**
		 * Permission callback: active agents only
		 *
		 * @return bool|WP_Error
		 */
		public static function agent_permission() {

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}
			if ( ! WPSC_Current_User::$current_user->is_agent ) {
				return new WP_Error( 'unauthorized', 'You are not authorized!', array( 'status' => 403 ) );
			}
			return true;
		}

		/**
		 * Tag collection
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_tags( $request ) {

			$filters = array(
				'items_per_page' => $request->get_param( 'per_page' ),
				'page_no'        => min( (int) $request->get_param( 'page' ), 100000000 ), // keeps the SQL offset an integer.
				'orderby'        => $request->get_param( 'orderby' ),
				'order'          => $request->get_param( 'order' ),
				'search'         => $request->get_param( 'search' ),
			);

			$include = $request->get_param( 'include' );
			if ( $include ) {
				$filters['meta_query'] = array(
					'relation' => 'AND',
					array(
						'slug'    => 'id',
						'compare' => 'IN',
						'val'     => array_map( 'intval', explode( ',', $include ) ),
					),
				);
			}

			$tags               = WPSC_Ticket_Tags::find( $filters );
			$tags['results']    = array_map( array( __CLASS__, 'format_tag' ), $tags['results'] );

			return new WP_REST_Response( $tags, 200 );
		}

		/**
		 * Individual tag
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_individual_tag( $request ) {

			// existence is checked here, after the permission check, so callers who may not read tags cannot probe which ids exist.
			$tag = new WPSC_Ticket_Tags( (int) $request->get_url_params()['id'] );
			if ( ! $tag->id ) {
				return new WP_Error(
					'rest_invalid_param',
					'Invalid parameter(s): id',
					array(
						'status'  => 400,
						'params'  => array( 'id' => 'Invalid tag id' ),
						'details' => array(
							'id' => array(
								'code'    => 'invalid_id',
								'message' => 'Invalid tag id',
								'data'    => array( 'status' => 400 ),
							),
						),
					)
				);
			}

			return new WP_REST_Response( self::format_tag( $tag ), 200 );
		}

		/**
		 * Response array of a tag
		 *
		 * @param WPSC_Ticket_Tags $tag - tag object.
		 * @return array
		 */
		private static function format_tag( $tag ) {

			return array(
				'id'          => (int) $tag->id,
				'name'        => $tag->name,
				'description' => $tag->description,
				'color'       => $tag->color,
				'bg_color'    => $tag->bg_color,
			);
		}

		/**
		 * Validate include parameter
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_include( $param ) {

			if ( '' === $param ) {
				return true;
			}
			if ( ! is_string( $param ) || ! preg_match( '/^[1-9]\d{0,18}(,[1-9]\d{0,18})*$/', $param ) ) {
				return false;
			}
			return count( explode( ',', $param ) ) <= 100;
		}

		/**
		 * Add the tags argument to the ticket create and update-fields routes, so that WordPress validates it before the handler runs.
		 *
		 * @param array $endpoints - registered endpoints.
		 * @return array
		 */
		public static function add_tags_arg( $endpoints ) {

			$routes = array(
				'/supportcandy/v2/tickets',
				'/supportcandy/v2/tickets/(?P<id>\d+)/update-fields',
			);

			foreach ( $routes as $route ) {

				if ( ! isset( $endpoints[ $route ] ) ) {
					continue;
				}

				foreach ( $endpoints[ $route ] as $i => $handler ) {

					// methods is still a raw string at this point (normalised later by the server).
					$methods = isset( $handler['methods'] ) ? $handler['methods'] : '';
					$methods = is_array( $methods ) ? array_merge( array_keys( $methods ), array_values( $methods ) ) : preg_split( '/[\s,]+/', (string) $methods );
					$methods = array_map( 'strtoupper', array_filter( $methods, 'is_string' ) );

					if ( in_array( 'POST', $methods, true ) ) {
						$endpoints[ $route ][ $i ]['args']['tags'] = array(
							'description'       => 'Comma separated tag ids (or an array of ids). Replaces the ticket tags. Update accepts an empty value to clear all tags.',
							'type'              => array( 'string', 'array', 'integer' ),
							'validate_callback' => array( __CLASS__, 'validate_tags_param' ),
						);
					}
				}
			}

			return $endpoints;
		}

		/**
		 * Validate the tags parameter of ticket create and update.
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_tags_param( $param ) {

			// who may set tags is decided later (agents with the tt permission); only agents get to learn whether a tag id exists.
			return false !== self::parse_tag_ids( $param, WPSC_Current_User::$current_user->is_agent );
		}

		/**
		 * Parse the tags parameter into a list of unique, existing tag ids (order kept).
		 *
		 * @param mixed   $param - comma separated string, integer or array of integers.
		 * @param boolean $check_exists - whether every id must exist as a tag.
		 * @return array|false - array of ids (empty array clears) or false if invalid.
		 */
		private static function parse_tag_ids( $param, $check_exists = true ) {

			if ( is_int( $param ) ) {
				$param = array( $param );
			} elseif ( is_string( $param ) ) {
				$param = trim( $param );
				$param = '' === $param ? array() : explode( ',', $param );
			}
			if ( ! is_array( $param ) ) {
				return false;
			}

			$ids = array();
			foreach ( $param as $id ) {
				if ( is_string( $id ) ) {
					$id = trim( $id );
				}
				if ( ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
					return false;
				}
				$ids[] = (int) $id;
			}
			$ids = array_values( array_unique( $ids ) );

			// the tags column is TINYTEXT.
			if ( strlen( implode( '|', $ids ) ) > 255 ) {
				return false;
			}

			// every id must exist.
			foreach ( $check_exists ? $ids : array() as $id ) {
				$tag = new WPSC_Ticket_Tags( $id );
				if ( ! $tag->id ) {
					return false;
				}
			}

			return $ids;
		}

		/**
		 * Apply tags while creating a ticket (agents with the matching Modify Tags permission only).
		 *
		 * @param array           $data - create ticket data.
		 * @param WP_REST_Request $request - request object.
		 * @param array           $cfs - custom fields grouped by type.
		 * @return array
		 */
		public static function set_create_ticket_tags( $data, $request, $cfs ) {

			$current_user = WPSC_Current_User::$current_user;
			if ( ! $current_user->is_agent || null === $request->get_param( 'tags' ) ) {
				return $data;
			}

			$ids = self::parse_tag_ids( $request->get_param( 'tags' ) );
			if ( ! $ids ) {
				return $data;
			}

			// permission depends on the assignment of the new ticket.
			$assigned = isset( $data['assigned_agent'] ) && $data['assigned_agent'] ? explode( '|', $data['assigned_agent'] ) : array();
			if ( ! $assigned ) {
				$cap = 'tt-unassigned';
			} elseif ( in_array( (string) $current_user->agent->id, $assigned, true ) ) {
				$cap = 'tt-assigned-me';
			} else {
				$cap = 'tt-assigned-others';
			}

			if ( $current_user->agent->has_cap( $cap ) ) {
				$data['tags'] = implode( '|', $ids );
			}

			return $data;
		}

		/**
		 * Apply tags in update-fields (replace semantics).
		 *
		 * @param WPSC_Ticket       $ticket - ticket object.
		 * @param string            $slug - field slug.
		 * @param mixed             $val - request value.
		 * @param WPSC_Custom_Field $cf - custom field object.
		 * @return void
		 */
		public static function update_ticket_tags( $ticket, $slug, $val, $cf ) {

			if ( 'tags' !== $slug ) {
				return;
			}

			$current_user = WPSC_Current_User::$current_user;
			if ( ! $current_user->is_agent ) {
				return;
			}

			WPSC_Individual_Ticket::$ticket = $ticket;
			if (
				! WPSC_Individual_Ticket::has_ticket_cap( 'view' ) ||
				! WPSC_Individual_Ticket::has_ticket_cap( 'tt' ) ||
				! $ticket->is_active ||
				WPSC_Ticket_Restrictions_Manager::is_restricted( $ticket )
			) {
				return;
			}

			$new = self::parse_tag_ids( $val );
			if ( false === $new ) {
				return;
			}

			$prev = array_values(
				array_filter(
					array_map(
						fn( $tag ) => (int) $tag->id,
						$ticket->tags
					)
				)
			);

			// unchanged set: no write, no hook.
			if ( ! array_diff( $prev, $new ) && ! array_diff( $new, $prev ) ) {
				return;
			}

			WPSC_Individual_Ticket::change_tag( $prev, $new, $current_user->customer->id );
		}
	}

	WPSC_REST_Tags::init();
endif;
