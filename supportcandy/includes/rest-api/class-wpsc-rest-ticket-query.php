<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Ticket_Query' ) ) :

	/**
	 * Optional query parameters of GET /tickets: parsing, validation and conversion into WPSC_Ticket::find() meta query leaves.
	 * Registers no routes.
	 */
	final class WPSC_REST_Ticket_Query {

		/**
		 * Maximum number of ids accepted in one list parameter.
		 */
		const MAX_IDS = 50;

		/**
		 * Parameters that take a comma separated list of ids (parameter => ticket field slug).
		 *
		 * @var array
		 */
		private static $id_list_params = array(
			'status'   => 'status',
			'priority' => 'priority',
			'category' => 'category',
			'tags'     => 'tags',
		);

		/**
		 * Date parameters (parameter => array( ticket field slug, SQL operator )).
		 *
		 * @var array
		 */
		private static $date_params = array(
			'created_after'  => array( 'date_created', '>' ),
			'created_before' => array( 'date_created', '<' ),
			'updated_after'  => array( 'date_updated', '>' ),
			'updated_before' => array( 'date_updated', '<' ),
		);

		/**
		 * Route args for the new optional parameters of GET /tickets
		 *
		 * @return array
		 */
		public static function get_route_args() {

			// Values are not validated here: a value that cannot be applied is ignored and reported in the
			// X-WPSC-Ignored-Params response header, so scripts written for 3.5.5 (which ignored these names) keep working.
			$args = array();

			foreach ( array_keys( self::$id_list_params ) as $param ) {
				$args[ $param ] = array(
					'description'       => 'Comma separated list of ids (at most ' . self::MAX_IDS . '). Matches any of them.',
					'validate_callback' => '__return_true',
				);
			}

			$args['customer'] = array(
				'description'       => 'Id of the customer who raised the ticket.',
				'validate_callback' => '__return_true',
			);

			$args['assigned_agent'] = array(
				'description'       => 'Comma separated list of agent ids and/or "none" (unassigned) and "me" (calling agent). Matches any of them.',
				'validate_callback' => '__return_true',
			);

			foreach ( self::$date_params as $param => $def ) {
				$args[ $param ] = array(
					'description'       => 'Date (Y-m-d, Y-m-d H:i:s in UTC, or ISO 8601). Exclusive bound on ' . $def[0] . '.',
					'validate_callback' => '__return_true',
				);
			}

			$args['fields'] = array(
				'description'       => 'Comma separated list of field slugs to return. The id is always returned.',
				'validate_callback' => '__return_true',
			);

			return $args;
		}

		/**
		 * Validate a comma separated list of positive integer ids
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_id_list( $param ) {

			if ( ! is_string( $param ) && ! is_int( $param ) ) {
				return false;
			}
			$ids = self::parse_ids( (string) $param );
			return false !== $ids;
		}

		/**
		 * Validate a positive integer
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_positive_int( $param ) {

			return ( is_string( $param ) || is_int( $param ) ) && preg_match( '/^[1-9]\d{0,18}$/', (string) $param );
		}

		/**
		 * Validate assigned_agent list
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_assigned_agent( $param ) {

			if ( ! is_string( $param ) && ! is_int( $param ) ) {
				return false;
			}
			$tokens = array_map( 'trim', explode( ',', strtolower( (string) $param ) ) );
			if ( ! $tokens || count( $tokens ) > self::MAX_IDS ) {
				return false;
			}
			foreach ( $tokens as $token ) {
				if ( ! in_array( $token, array( 'none', 'me' ), true ) && ! preg_match( '/^[1-9]\d{0,18}$/', $token ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Validate date
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_date( $param ) {

			return is_string( $param ) && false !== self::to_utc( $param );
		}

		/**
		 * Validate fields list (syntax only, existence is checked in the handler)
		 *
		 * @param mixed $param - parameter value.
		 * @return boolean
		 */
		public static function validate_fields( $param ) {

			return is_string( $param ) && preg_match( '/^[A-Za-z0-9_]+(,[A-Za-z0-9_]+)*$/', $param );
		}

		/**
		 * Parse comma separated positive integer ids
		 *
		 * @param string $str - comma separated ids.
		 * @return array|false - unique ids or false if invalid.
		 */
		private static function parse_ids( $str ) {

			if ( ! preg_match( '/^[1-9]\d{0,18}(,[1-9]\d{0,18})*$/', $str ) ) {
				return false;
			}
			$ids = array_values( array_unique( array_map( 'intval', explode( ',', $str ) ) ) );
			return count( $ids ) > self::MAX_IDS ? false : $ids;
		}

		/**
		 * Convert a date string to a UTC datetime string (Y-m-d H:i:s)
		 *
		 * Accepted: 2026-11-02 (00:00:00 UTC), 2026-11-02 08:38:55 (UTC), ISO 8601 (2026-11-02T08:38:55Z, 2026-11-02T14:08:55+05:30).
		 *
		 * @param string $str - date string.
		 * @return string|false
		 */
		public static function to_utc( $str ) {

			$utc  = new DateTimeZone( 'UTC' );
			$date = false;

			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $str ) ) {
				$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $str, $utc );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $str ) ) {
				$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $str, $utc );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})?$/', $str ) ) {
				$has_offset = (bool) preg_match( '/(Z|[+-]\d{2}:\d{2})$/', $str );
				$date       = DateTimeImmutable::createFromFormat( $has_offset ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s', $str, $utc );
			}

			if ( ! $date ) {
				return false;
			}

			// reject overflowing values like 2026-02-30 or 25:00:00.
			$errors = DateTimeImmutable::getLastErrors();
			if ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) {
				return false;
			}

			return $date->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		}

		/**
		 * Check whether the current user may filter on (or see) the field with given slug.
		 *
		 * @param string            $slug - custom field slug.
		 * @param WPSC_Custom_Field $cf - custom field object.
		 * @param object            $current_user - current user.
		 * @return boolean
		 */
		private static function is_allowed( $slug, $cf, $current_user ) {

			if ( ! isset( WPSC_Ticket_Conditions::$conditions[ $slug ] ) ) {
				return false;
			}
			if ( ! in_array( $current_user->level, WPSC_Ticket_Conditions::$conditions[ $slug ]['levels'], true ) ) {
				return false;
			}
			if ( in_array( $slug, WPSC_REST_Individual_Ticket::$prevent_data, true ) ) {
				return false;
			}
			if ( ! $current_user->is_agent && 'agentonly' === $cf->field ) {
				return false;
			}
			return true;
		}

		/**
		 * Error for a field the caller may not filter on
		 *
		 * @return WP_Error
		 */
		private static function not_allowed() {

			return new WP_Error( 'filter_not_allowed', 'You are not allowed to filter on this field!', array( 'status' => 403 ) );
		}

		/**
		 * Build meta query leaves and field list for the parameters of the given request. Strict: any problem is a WP_Error.
		 * build() calls this once per parameter.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @param object          $current_user - current user object.
		 * @return array|WP_Error - array( 'leaves' => array, 'fields' => array ).
		 */
		private static function build_strict( $request, $current_user ) {

			global $wpdb;

			$leaves = array();

			// id list parameters.
			foreach ( self::$id_list_params as $param => $slug ) {

				$raw = $request->get_param( $param );
				if ( null === $raw || '' === $raw ) {
					continue;
				}
				if ( ! is_scalar( $raw ) ) {
					return new WP_Error( 'invalid_value', 'Invalid value for ' . $param . '!', array( 'status' => 400 ) );
				}

				$cf = WPSC_Custom_Field::get_cf_by_slug( $slug );
				if ( ! $cf ) {
					return new WP_Error( 'invalid_field', 'Invalid field: ' . $slug, array( 'status' => 400 ) );
				}
				if ( ! self::is_allowed( $slug, $cf, $current_user ) ) {
					return self::not_allowed();
				}

				$ids = self::parse_ids( (string) $raw );
				if ( false === $ids ) {
					return new WP_Error( 'invalid_value', 'Invalid value for ' . $param . '!', array( 'status' => 400 ) );
				}

				$leaves[] = array(
					'slug'    => $slug,
					'compare' => 'IN',
					// tags are matched on strings by the field type, the others on integers.
					'val'     => 'tags' === $slug ? array_map( 'strval', $ids ) : $ids,
				);
			}

			// customer.
			$raw = $request->get_param( 'customer' );
			if ( null !== $raw && '' !== $raw ) {

				if ( ! self::validate_positive_int( $raw ) ) {
					return new WP_Error( 'invalid_value', 'Invalid value for customer!', array( 'status' => 400 ) );
				}

				$cf = WPSC_Custom_Field::get_cf_by_slug( 'customer' );
				if ( ! $cf ) {
					return new WP_Error( 'invalid_field', 'Invalid field: customer', array( 'status' => 400 ) );
				}
				if ( ! self::is_allowed( 'customer', $cf, $current_user ) ) {
					return self::not_allowed();
				}
				$leaves[] = array(
					'slug'    => 'customer',
					'compare' => '=',
					'val'     => (int) $raw,
				);
			}

			// assigned agent.
			$raw = $request->get_param( 'assigned_agent' );
			if ( null !== $raw && '' !== $raw ) {

				// every token must be none, me or an id: an unknown token must never turn into "unassigned".
				if ( ! self::validate_assigned_agent( $raw ) ) {
					return new WP_Error( 'invalid_value', 'Invalid value for assigned_agent!', array( 'status' => 400 ) );
				}

				$cf = WPSC_Custom_Field::get_cf_by_slug( 'assigned_agent' );
				if ( ! $cf ) {
					return new WP_Error( 'invalid_field', 'Invalid field: assigned_agent', array( 'status' => 400 ) );
				}
				if ( ! self::is_allowed( 'assigned_agent', $cf, $current_user ) ) {
					return self::not_allowed();
				}

				$vals = array();
				foreach ( explode( ',', strtolower( (string) $raw ) ) as $token ) {
					$token = trim( $token );
					if ( 'none' === $token ) {
						$vals[] = '';
					} elseif ( 'me' === $token ) {
						if ( ! $current_user->is_agent || ! $current_user->agent || ! $current_user->agent->id ) {
							return new WP_Error( 'invalid_value', 'assigned_agent=me is only available to agents!', array( 'status' => 400 ) );
						}
						$vals[] = (int) $current_user->agent->id;
					} else {
						$vals[] = (int) $token;
					}
				}

				$leaves[] = array(
					'slug'    => 'assigned_agent',
					'compare' => 'IN',
					'val'     => array_values( array_unique( $vals, SORT_REGULAR ) ),
				);
			}

			// dates. Compared with the raw UTC columns, which are the values the ticket JSON returns.
			foreach ( self::$date_params as $param => $def ) {

				$raw = $request->get_param( $param );
				if ( null === $raw || '' === $raw ) {
					continue;
				}
				if ( ! is_string( $raw ) ) {
					return new WP_Error( 'invalid_value', 'Invalid date for ' . $param . '!', array( 'status' => 400 ) );
				}

				$cf = WPSC_Custom_Field::get_cf_by_slug( $def[0] );
				if ( ! $cf ) {
					return new WP_Error( 'invalid_field', 'Invalid field: ' . $def[0], array( 'status' => 400 ) );
				}
				if ( ! self::is_allowed( $def[0], $cf, $current_user ) ) {
					return self::not_allowed();
				}

				$utc = self::to_utc( (string) $raw );
				if ( false === $utc ) {
					return new WP_Error( 'invalid_value', 'Invalid date for ' . $param . '!', array( 'status' => 400 ) );
				}

				$column   = 't.' . $def[0];
				$operator = '>' === $def[1] ? '>' : '<';
				$leaves[] = array(
					'slug'    => 'custom_query',
					'compare' => '=',
					'val'     => $wpdb->prepare( "{$column} {$operator} %s", $utc ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				);
			}

			// custom fields (cust_<n>).
			foreach ( $request->get_query_params() as $key => $raw ) {

				if ( ! preg_match( '/^cust_\d+$/', (string) $key ) ) {
					continue;
				}

				$leaf = self::custom_field_leaf( (string) $key, $raw, $current_user );
				if ( is_wp_error( $leaf ) ) {
					return $leaf;
				}
				$leaves[] = $leaf;
			}

			// fields.
			$fields = array();
			$raw    = $request->get_param( 'fields' );
			if ( null !== $raw && '' !== $raw ) {
				if ( ! self::validate_fields( $raw ) ) {
					return new WP_Error( 'invalid_value', 'Invalid value for fields!', array( 'status' => 400 ) );
				}
				foreach ( array_unique( explode( ',', (string) $raw ) ) as $slug ) {
					if ( ! WPSC_Custom_Field::get_cf_by_slug( $slug ) ) {
						return new WP_Error( 'invalid_field', 'Invalid field: ' . $slug, array( 'status' => 400 ) );
					}
					$fields[] = $slug;
				}
			}

			return array(
				'leaves' => $leaves,
				'fields' => $fields,
			);
		}

		/**
		 * Build meta query leaves and field list from the request.
		 *
		 * Tolerant like 3.5.5, which ignored these parameter names: a parameter that cannot be applied (malformed value,
		 * unknown or non-filterable field, a field the caller may not filter on) is skipped and its name is returned in
		 * 'ignored'. A skipped parameter only means fewer filters, so it can never widen what the caller is allowed to see.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @param object          $current_user - current user object.
		 * @return array - array( 'leaves' => array, 'fields' => array, 'ignored' => array ).
		 */
		public static function build( $request, $current_user ) {

			$names = array_merge(
				array_keys( self::$id_list_params ),
				array( 'customer', 'assigned_agent' ),
				array_keys( self::$date_params ),
				array( 'fields' )
			);
			foreach ( array_keys( $request->get_query_params() ) as $key ) {
				if ( preg_match( '/^cust_\d+$/', (string) $key ) ) {
					$names[] = (string) $key;
				}
			}

			$result = array(
				'leaves'  => array(),
				'fields'  => array(),
				'ignored' => array(),
			);

			foreach ( $names as $name ) {

				if ( null === $request->get_param( $name ) ) {
					continue;
				}

				// apply one parameter at a time.
				$single = new WP_REST_Request( 'GET', '/' );
				$single->set_param( $name, $request->get_param( $name ) );
				if ( 0 === strpos( $name, 'cust_' ) ) {
					$single->set_query_params( array( $name => $request->get_param( $name ) ) );
				}

				$built = self::build_strict( $single, $current_user );
				if ( is_wp_error( $built ) ) {
					$result['ignored'][] = $name;
					continue;
				}

				$result['leaves'] = array_merge( $result['leaves'], $built['leaves'] );
				$result['fields'] = array_merge( $result['fields'], $built['fields'] );
			}

			return $result;
		}

		/**
		 * Build the meta query leaf for a cust_<n> parameter
		 *
		 * @param string $slug - custom field slug.
		 * @param mixed  $raw - raw value.
		 * @param object $current_user - current user.
		 * @return array|WP_Error
		 */
		private static function custom_field_leaf( $slug, $raw, $current_user ) {

			// a field whose type class is not loaded (deactivated add-on) is treated as nonexistent.
			$cf = WPSC_Custom_Field::get_cf_by_slug( $slug );
			if ( ! $cf || ! in_array( $cf->field, array( 'ticket', 'agentonly', 'customer' ), true ) ) {
				return new WP_Error( 'invalid_field', 'Invalid field: ' . $slug, array( 'status' => 400 ) );
			}

			// customer profile fields and field types without filter support.
			if ( 'customer' === $cf->field || ! $cf->type::$is_filter ) {
				return new WP_Error( 'field_not_filterable', 'This field cannot be used as a filter: ' . $slug, array( 'status' => 400 ) );
			}

			if ( ! self::is_allowed( $slug, $cf, $current_user ) ) {
				return self::not_allowed();
			}

			if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
				return new WP_Error( 'invalid_value', 'Invalid value for ' . $slug . '!', array( 'status' => 400 ) );
			}
			$raw  = trim( (string) $raw );
			$type = $cf->type::$slug;

			$invalid = new WP_Error( 'invalid_value', 'Invalid value for ' . $slug . '!', array( 'status' => 400 ) );

			if ( '' === $raw ) {
				return $invalid;
			}
			if ( in_array( $type, array( 'cf_single_select', 'cf_radio_button', 'cf_multi_select', 'cf_checkbox' ), true ) && ! preg_match( '/^[1-9]\d{0,18}$/', $raw ) ) {
				return $invalid;
			}
			// a plain decimal of sane size: is_numeric() also accepts 1e309 (infinity) and hex-like forms.
			if ( 'cf_number' === $type && ! preg_match( '/^-?\d{1,15}(\.\d{1,6})?$/', $raw ) ) {
				return $invalid;
			}
			if ( 'cf_email' === $type && ! is_email( $raw ) ) {
				return $invalid;
			}
			if ( 'cf_date' === $type && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
				return $invalid;
			}

			$val = $cf->type::get_meta_value(
				array(
					'slug'          => $slug,
					'operator'      => '=',
					'operand_val_1' => $raw,
				)
			);
			if ( false === $val ) {
				return $invalid;
			}

			return array(
				'slug'    => $slug,
				'compare' => '=',
				'val'     => $val,
			);
		}
	}
endif;
