<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Customers' ) ) :

	final class WPSC_REST_Customers {

		/**
		 * Array of customer slugs which we do not want to expose to REST API
		 *
		 * @var array
		 */
		public static $prevent_data = array();

		/**
		 * Ignore fields to modification and sends directly to client
		 *
		 * @var array
		 */
		public static $ignore_modification = array();

		/**
		 * Initialize this class
		 *
		 * @return void
		 */
		public static function init() {

			add_action( 'wpsc_rest_register_routes', array( __CLASS__, 'register_routes' ) );
		}

		/**
		 * Load class properties
		 *
		 * @return void
		 */
		public static function load_properties() {

			$current_user = WPSC_Current_User::$current_user;

			// prevent fields to send client side.
			$slugs = array( 'user', 'ticket_count' );
			if ( ! $current_user->is_agent ) {
				$slugs[] = 'email';
			}
			self::$prevent_data = apply_filters(
				'wpsc_rest_prevent_customer_data',
				$slugs
			);

			// ignore fields to modification.
			self::$ignore_modification = apply_filters(
				'wpsc_rest_ignore_customer_data_modification',
				array( 'name', 'email' )
			);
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
				'/customers',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_customers' ),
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
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
					'permission_callback' => array( __CLASS__, 'check_permission' ),
				),
			);

			// list individual category.
			register_rest_route(
				'supportcandy/v2',
				'/customers/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_individual_customer' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => array( __CLASS__, 'validate_id' ),
						),
					),
					'permission_callback' => 'is_user_logged_in',
				),
			);

			// create customer.
			register_rest_route(
				'supportcandy/v2',
				'/customers',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_customer' ),
					'args'                => array(
						'name'  => self::get_name_arg( true ),
						'email' => self::get_email_arg( true ),
					),
					'permission_callback' => array( __CLASS__, 'create_permission' ),
				)
			);

			// update customer (partial update). PATCH, PUT and POST are accepted.
			register_rest_route(
				'supportcandy/v2',
				'/customers/(?P<id>\d+)',
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'update_customer' ),
					'args'                => array(
						'name'  => self::get_name_arg( false ),
						'email' => self::get_email_arg( false ),
					),
					'permission_callback' => 'is_user_logged_in',
				)
			);
		}

		/**
		 * Customer collection
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_customers( $request ) {

			self::load_properties();
			$search = $request->get_param( 'search' );
			$data = WPSC_Customer::find(
				array(
					'items_per_page' => $request->get_param( 'per_page' ),
					'page_no'        => $request->get_param( 'page' ),
					'search'         => $search,
				)
			);
			foreach ( $data['results'] as $key => $customer ) {
				$data['results'][ $key ] = self::modify_response( $customer );
			}
			return new WP_REST_Response( $data, 200 );
		}

		/**
		 * Single customer
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_individual_customer( $request ) {

			self::load_properties();
			$current_user = WPSC_Current_User::$current_user;
			$customer = new WPSC_Customer( $request->get_param( 'id' ) );

			// if customer is an agent, allowed.
			// if current user is not agent and customer is within allowed customers (considering usergroups), allowed.
			$agent = WPSC_Agent::get_by_customer( $customer );
			if ( ! $agent->id && ! $current_user->is_agent ) {
				$allowed_customers = apply_filters( 'wpsc_non_agent_user_customers_allowed', array( $customer->id ), $customer );
				if ( ! in_array( $current_user->customer->id, $allowed_customers ) ) {
					return wp_send_json_error( 'Unauthorized!', 401 );
				}
			}

			$data = self::modify_response( $customer );
			return new WP_REST_Response( $data, 200 );
		}

		/**
		 * Modify response data appropriate for client side
		 *
		 * @param WPSC_Customer $customer - response array.
		 * @return array
		 */
		public static function modify_response( $customer ) {

			$customer = $customer->to_array();
			$current_user = WPSC_Current_User::$current_user;
			$tff = get_option( 'wpsc-tff' );

			foreach ( $customer as $slug => $value ) {

				// remove prevent ticket data.
				if ( in_array( $slug, self::$prevent_data ) ) {
					unset( $customer[ $slug ] );
					continue;
				}

				// ignore modifications.
				if ( in_array( $slug, self::$ignore_modification ) ) {
					continue;
				}

				// prevent if custom field is not allowed in my profile or ticket form. Applicable for non-agent.
				$cf = WPSC_Custom_Field::get_cf_by_slug( $slug );
				if ( ! $current_user->is_agent && $cf && ! $cf->type::$is_default &&
					! (
						$cf->allow_my_profile ||
						( $cf->allow_ticket_form && isset( $tff[ $slug ] ) )
					)
				) {
					unset( $customer[ $slug ] );
					continue;
				}

				// convert has multiple values to array.
				if ( WPSC_Customer::$schema[ $slug ]['has_multiple_val'] ) {
					if ( $value ) {
						$customer[ $slug ] = array_filter(
							array_map(
								fn( $val ) => is_numeric( $val ) ? intval( $val ) : $val,
								explode( '|', $value )
							)
						);
					} else {
						$customer[ $slug ] = array();
					}
					continue;
				}

				// empty date value.
				if ( $value == '0000-00-00 00:00:00' ) {
					$customer[ $slug ] = '';
				}

				// cast numeric fields into integer.
				if ( is_numeric( $value ) ) {
					$customer[ $slug ] = intval( $value );
				}
			}

			return apply_filters( 'wpsc_rest_modify_customer_response', $customer );
		}

		/**
		 * Argument definition of name
		 *
		 * @param boolean $required - whether the argument is required.
		 * @return array
		 */
		private static function get_name_arg( $required ) {

			return array(
				'required'          => $required,
				'description'       => 'Customer name (at most 200 characters).',
				'type'              => 'string',
				'validate_callback' => function ( $param ) {
					return is_string( $param ) && '' !== sanitize_text_field( $param ) && mb_strlen( sanitize_text_field( $param ) ) <= 200;
				},
				'sanitize_callback' => function ( $param ) {
					return sanitize_text_field( $param );
				},
			);
		}

		/**
		 * Argument definition of email
		 *
		 * @param boolean $required - whether the argument is required.
		 * @return array
		 */
		private static function get_email_arg( $required ) {

			return array(
				'required'          => $required,
				'description'       => 'Customer email. Cannot be changed after creation.',
				'type'              => 'string',
				'validate_callback' => function ( $param ) {
					$email = is_string( $param ) ? strtolower( trim( $param ) ) : '';
					return $email && is_email( $email ) && strlen( $email ) <= 200 && 'anonymous@anonymous.anonymous' !== $email;
				},
				'sanitize_callback' => function ( $param ) {
					return strtolower( trim( $param ) );
				},
			);
		}

		/**
		 * Permission to create a customer: agent with create-as or site admin.
		 *
		 * @return bool|WP_Error
		 */
		public static function create_permission() {

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}

			$current_user = WPSC_Current_User::$current_user;
			if ( WPSC_Functions::is_site_admin() || ( $current_user->is_agent && $current_user->agent->has_cap( 'create-as' ) ) ) {
				return true;
			}

			return new WP_Error( 'unauthorized', 'You are not authorized!', array( 'status' => 403 ) );
		}

		/**
		 * Whether the current user may set customer fields for others (site admin or agent with eci-access).
		 *
		 * @return boolean
		 */
		private static function can_edit_customer_info() {

			$current_user = WPSC_Current_User::$current_user;
			return WPSC_Functions::is_site_admin() || ( $current_user->is_agent && $current_user->agent->has_cap( 'eci-access' ) );
		}

		/**
		 * Validation error in the WordPress core shape
		 *
		 * @param string $slug - parameter name.
		 * @param string $message - message.
		 * @return WP_Error
		 */
		private static function invalid_param( $slug, $message ) {

			return new WP_Error(
				'rest_invalid_param',
				'Invalid parameter(s): ' . $slug,
				array(
					'status' => 400,
					'params' => array( $slug => $message ),
				)
			);
		}

		/**
		 * Collect, authorize and validate cust_N parameters of the request. Nothing is written.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @param boolean         $own_record - true when a customer edits their own record (only My profile fields).
		 * @return array|WP_Error - array of slug => array( cf, assign, log ).
		 */
		private static function collect_fields( $request, $own_record = false ) {

			$plan = array();

			foreach ( $request->get_params() as $slug => $raw ) {

				if ( ! preg_match( '/^cust_\d+$/', (string) $slug ) ) {
					continue;
				}

				$cf = WPSC_Custom_Field::get_cf_by_slug( $slug );
				if (
					! $cf ||
					'customer' !== $cf->field ||
					$cf->type::$is_default ||
					in_array( $slug, WPSC_DF_Customer::$ignore_customer_info_cft, true )
				) {
					return self::invalid_param( $slug, 'Unknown customer field.' );
				}

				// who may set it.
				if ( $own_record ? ! $cf->allow_my_profile : ! self::can_edit_customer_info() ) {
					return new WP_Error( 'rest_forbidden_param', 'You are not allowed to set ' . $slug . '.', array( 'status' => 403 ) );
				}

				$parsed = self::parse_field_value( $cf, $raw );
				if ( is_wp_error( $parsed ) ) {
					return $parsed;
				}
				$plan[ $slug ] = $parsed + array( 'cf' => $cf );
			}

			return $plan;
		}

		/**
		 * Validate a value for a customer field and convert it to what the model stores.
		 *
		 * @param WPSC_Custom_Field $cf - custom field.
		 * @param mixed             $raw - request value.
		 * @return array|WP_Error - array( assign => value for the model, log => value for the log, empty => bool ).
		 */
		private static function parse_field_value( $cf, $raw ) {

			$slug = $cf->slug;
			$type = $cf->type::$slug;

			$supported = array( 'cf_textfield', 'cf_textarea', 'cf_number', 'cf_email', 'cf_url', 'cf_date', 'cf_datetime', 'cf_time', 'cf_single_select', 'cf_radio_button', 'cf_multi_select', 'cf_checkbox' );
			if ( ! in_array( $type, $supported, true ) ) {
				return new WP_Error( 'unsupported_field_type', 'Field type of ' . $slug . ' is not supported.', array( 'status' => 400 ) );
			}

			$multi = in_array( $type, array( 'cf_multi_select', 'cf_checkbox' ), true );
			if ( ! is_scalar( $raw ) && ! ( $multi && is_array( $raw ) ) ) {
				return self::invalid_param( $slug, 'Invalid value.' );
			}

			// empty string (or empty list) clears the value.
			if ( '' === $raw || ( is_array( $raw ) && ! $raw ) ) {
				return array(
					'assign' => $multi ? array() : '',
					'log'    => '',
					'empty'  => true,
				);
			}

			$raw = is_string( $raw ) ? trim( $raw ) : $raw;
			$bad = self::invalid_param( $slug, 'Invalid value.' );

			switch ( $type ) {

				case 'cf_textfield':
					$val   = sanitize_text_field( (string) $raw );
					$limit = $cf->char_limit ? min( (int) $cf->char_limit, 255 ) : 255;
					if ( '' === $val || mb_strlen( $val ) > $limit ) {
						return self::invalid_param( $slug, 'Must be 1 to ' . $limit . ' characters.' );
					}
					return array(
						'assign' => $val,
						'log'    => $val,
					);

				case 'cf_textarea':
					$val = sanitize_textarea_field( (string) $raw );
					if ( '' === $val ) {
						return $bad;
					}
					return array(
						'assign' => $val,
						'log'    => $val,
					);

				case 'cf_number':
					// a plain decimal of sane size: is_numeric() also accepts 1e309 (infinity).
					if ( ! preg_match( '/^-?\d{1,15}(\.\d{1,6})?$/', (string) $raw ) ) {
						return self::invalid_param( $slug, 'Must be a number.' );
					}
					$val = $raw + 0;
					return array(
						'assign' => $val,
						'log'    => $val,
					);

				case 'cf_email':
					$val = strtolower( (string) $raw );
					if ( ! is_email( $val ) ) {
						return self::invalid_param( $slug, 'Must be a valid email address.' );
					}
					return array(
						'assign' => $val,
						'log'    => $val,
					);

				case 'cf_url':
					$val = (string) $raw;
					if ( ! preg_match( '#^https?://#i', $val ) || ! filter_var( $val, FILTER_VALIDATE_URL ) ) {
						return self::invalid_param( $slug, 'Must be a valid URL including the protocol.' );
					}
					return array(
						'assign' => $val,
						'log'    => $val,
					);

				case 'cf_date':
				case 'cf_datetime':
					$format = 'cf_date' === $type ? 'Y-m-d' : 'Y-m-d H:i';
					$date   = DateTime::createFromFormat( '!' . $format, (string) $raw );
					$errors = DateTime::getLastErrors();
					if ( ! $date || ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) || $date->format( $format ) !== (string) $raw ) {
						return self::invalid_param( $slug, 'Must be in the format ' . ( 'cf_date' === $type ? 'yyyy-mm-dd' : 'yyyy-mm-dd hh:mm' ) . '.' );
					}

					// date range of the field.
					$day   = $date->format( 'Y-m-d' );
					$today = current_time( 'Y-m-d' );
					$range = $cf->date_range;
					if (
						( 'future' === $range && $day < $today ) ||
						( 'past' === $range && $day > $today ) ||
						( 'range' === $range && $cf->start_range && $cf->end_range && ( $day < $cf->start_range->format( 'Y-m-d' ) || $day > $cf->end_range->format( 'Y-m-d' ) ) )
					) {
						return self::invalid_param( $slug, 'Date is outside the allowed range.' );
					}

					$stored = new DateTime( $date->format( 'Y-m-d H:i:s' ), new DateTimeZone( 'UTC' ) );
					return array(
						'assign' => $stored,
						'log'    => $stored->format( 'Y-m-d H:i:s' ),
					);

				case 'cf_time':
					if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $raw ) ) {
						return self::invalid_param( $slug, 'Must be in the format hh:mm (24 hour).' );
					}
					if (
						'range' === $cf->date_range && $cf->start_range && $cf->end_range &&
						( (string) $raw < $cf->start_range->format( 'H:i' ) || (string) $raw > $cf->end_range->format( 'H:i' ) )
					) {
						return self::invalid_param( $slug, 'Time is outside the allowed range.' );
					}
					return array(
						'assign' => (string) $raw,
						'log'    => (string) $raw,
					);

				case 'cf_single_select':
				case 'cf_radio_button':
					if ( ! preg_match( '/^[1-9]\d{0,18}$/', (string) $raw ) ) {
						return self::invalid_param( $slug, 'Must be an option id.' );
					}
					$option = new WPSC_Option( (int) $raw );
					if ( ! $option->id || (int) $option->custom_field->id !== (int) $cf->id ) {
						return self::invalid_param( $slug, 'Option does not belong to this field.' );
					}
					return array(
						'assign' => $option,
						'log'    => (int) $option->id,
					);

				default: // multi select and checkbox.
					$ids = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
					$out = array();
					foreach ( $ids as $id ) {
						$id = is_string( $id ) ? trim( $id ) : $id;
						if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
							return self::invalid_param( $slug, 'Must be a comma separated list of option ids.' );
						}
						$option = new WPSC_Option( (int) $id );
						if ( ! $option->id || (int) $option->custom_field->id !== (int) $cf->id ) {
							return self::invalid_param( $slug, 'Option ' . (int) $id . ' does not belong to this field.' );
						}
						$out[] = (int) $option->id;
					}
					$out = array_values( array_unique( $out ) );
					return array(
						'assign' => $out,
						'log'    => implode( '|', $out ),
					);
			}
		}

		/**
		 * Current value of a customer field in the same representation as the log value.
		 *
		 * @param WPSC_Customer     $customer - customer object.
		 * @param WPSC_Custom_Field $cf - custom field.
		 * @return mixed
		 */
		private static function get_log_value( $customer, $cf ) {

			$type  = $cf->type::$slug;
			$value = $customer->{$cf->slug};

			switch ( $type ) {

				case 'cf_date':
				case 'cf_datetime':
					return $value && is_object( $value ) ? $value->format( 'Y-m-d H:i:s' ) : '';

				case 'cf_single_select':
				case 'cf_radio_button':
					return $value && is_object( $value ) && $value->id ? (int) $value->id : '';

				case 'cf_multi_select':
				case 'cf_checkbox':
					return implode(
						'|',
						array_filter(
							array_map(
								fn( $option ) => $option->id ? (int) $option->id : false,
								(array) $value
							)
						)
					);

				default:
					return $value;
			}
		}

		/**
		 * Apply validated field values to a customer. Writes the customer once and logs every change like the UI does.
		 *
		 * @param WPSC_Customer $customer - customer object.
		 * @param array         $plan - result of collect_fields().
		 * @return array - changes: slug => array( prev, new ).
		 */
		private static function apply_fields( $customer, $plan ) {

			$current_user = WPSC_Current_User::$current_user;
			$changes      = array();

			foreach ( $plan as $slug => $item ) {

				$prev = self::get_log_value( $customer, $item['cf'] );
				if ( (string) $prev === (string) $item['log'] ) {
					continue;
				}

				$customer->{$slug} = $item['assign'];
				$customer->save();

				WPSC_Log::insert(
					array(
						'type'         => 'customer',
						'ref_id'       => $customer->id,
						'modified_by'  => $current_user->customer->id,
						'body'         => wp_json_encode(
							array(
								'slug' => $slug,
								'prev' => $prev,
								'new'  => $item['log'],
							)
						),
						'date_created' => ( new DateTime() )->format( 'Y-m-d H:i:s' ),
					)
				);

				$changes[ $slug ] = array(
					'prev' => $prev,
					'new'  => $item['log'],
				);
			}

			return $changes;
		}

		/**
		 * Create customer
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function create_customer( $request ) {

			$name  = $request->get_param( 'name' );
			$email = $request->get_param( 'email' );

			// optional customer fields: validated first so that nothing is created on a bad request.
			$plan = self::collect_fields( $request );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}

			// WPSC_Customer::insert() silently returns an existing customer, so check first.
			$existing = WPSC_Customer::get_by_email( $email );
			if ( $existing->id ) {
				return new WP_Error(
					'customer_exists',
					'A customer with this email already exists.',
					array(
						'status'      => 409,
						'customer_id' => (int) $existing->id,
					)
				);
			}

			// a WordPress user with this email wins: link it and use its display name.
			$user = get_user_by( 'email', $email );
			$data = $user ?
				array(
					'user'  => $user->ID,
					'name'  => $user->display_name,
					'email' => $email,
				) :
				array(
					'user'  => 0,
					'name'  => $name,
					'email' => $email,
				);

			$customer = WPSC_Customer::insert( $data );
			if ( ! $customer || ! $customer->id ) {
				return new WP_Error( 'customer_insert_failed', 'Unable to create the customer.', array( 'status' => 500 ) );
			}

			self::apply_fields( $customer, $plan );

			do_action( 'wpsc_rest_create_customer', $customer, $request );

			self::load_properties();
			$response = new WP_REST_Response( self::modify_response( new WPSC_Customer( $customer->id ) ), 201 );
			$response->header( 'Location', rest_url( 'supportcandy/v2/customers/' . (int) $customer->id ) );
			return $response;
		}

		/**
		 * Whether the agent can reach the customer: the customer owns an active ticket the agent can view.
		 *
		 * @param int $customer_id - customer id.
		 * @return boolean
		 */
		private static function agent_can_reach( $customer_id ) {

			$current_user = WPSC_Current_User::$current_user;

			$filters                 = array(
				'items_per_page' => 1,
				'page_no'        => 1,
				'orderby'        => 'date_updated',
				'order'          => 'DESC',
				'search'         => '',
			);
			$filters['system_query'] = $current_user->get_tl_system_query( $filters );
			$filters['meta_query']   = array(
				'relation' => 'AND',
				array(
					'slug'    => 'customer',
					'compare' => '=',
					'val'     => (int) $customer_id,
				),
			);
			$filters['is_active']    = 1;

			$tickets = WPSC_Ticket::find( $filters, false );
			return ! empty( $tickets['results'] );
		}

		/**
		 * Update customer (partial)
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function update_customer( $request ) {

			$current_user = WPSC_Current_User::$current_user;
			$url_params   = $request->get_url_params();
			$id           = (int) $url_params['id']; // the path id; a body or query parameter named id must not override it.
			$denied       = new WP_Error( 'unauthorized', 'You are not authorized!', array( 'status' => 403 ) );

			// authorize before looking the customer up, so that ids cannot be probed.
			$own_record = false;
			if ( WPSC_Functions::is_site_admin() ) {
				$customer = new WPSC_Customer( $id );
				if ( ! $customer->id ) {
					return new WP_Error( 'rest_not_found', 'Customer not found.', array( 'status' => 404 ) );
				}
			} elseif ( $current_user->is_agent && $current_user->agent->has_cap( 'eci-access' ) ) {
				$customer = new WPSC_Customer( $id );
				if ( ! $customer->id || ! self::agent_can_reach( $customer->id ) ) {
					return $denied;
				}
			} elseif ( $current_user->is_customer && ! $current_user->is_agent && $id === (int) $current_user->customer->id ) {
				$customer   = new WPSC_Customer( $id );
				$own_record = true;
				if ( ! $customer->id ) {
					return $denied;
				}
			} else {
				return $denied;
			}

			// email is never editable; it may be echoed back unchanged.
			$email = $request->get_param( 'email' );
			if ( null !== $email && strtolower( $customer->email ) !== $email ) {
				return new WP_Error( 'email_immutable', 'Email cannot be changed.', array( 'status' => 400 ) );
			}

			// validate everything before writing anything.
			$plan = self::collect_fields( $request, $own_record );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}

			$changes = array();

			// name.
			$name = $request->get_param( 'name' );
			if ( null !== $name && $name !== $customer->name ) {

				$changes['name'] = array(
					'prev' => $customer->name,
					'new'  => $name,
				);
				$customer->name  = $name;
				$customer->save();

				// keep the WordPress display name in step, like the UI does.
				if ( $customer->user && $customer->user->ID ) {
					wp_update_user(
						array(
							'ID'           => $customer->user->ID,
							'display_name' => $name,
						)
					);
				}
			}

			$changes = array_merge( $changes, self::apply_fields( $customer, $plan ) );

			$customer = new WPSC_Customer( $id );
			if ( $changes ) {
				do_action( 'wpsc_rest_update_customer', $customer, $changes, $request );
			}

			self::load_properties();
			return new WP_REST_Response( self::modify_response( $customer ), 200 );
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

			$error = new WP_Error( 'invalid_id', 'Invalid customer id', array( 'status' => 400 ) );
			$customer = new WPSC_Customer( $param );
			return $customer->id ? true : $error;
		}

		/**
		 * Check permission for these routes
		 *
		 * @return boolean
		 */
		public static function check_permission() {

			$current_user = WPSC_Current_User::$current_user;
			return $current_user->is_agent;
		}
	}
endif;

WPSC_REST_Customers::init();
