<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Stats' ) ) :

	/**
	 * Read-only ticket counts for agents: per ticket list filter and a grouped overview.
	 */
	final class WPSC_REST_Stats {

		/**
		 * Maximum number of filters counted in one request.
		 */
		const MAX_FILTERS = 50;

		/**
		 * Maximum span (days) of group_by=day.
		 */
		const MAX_DAYS = 366;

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
				'/stats/filters',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_filter_counts' ),
					'permission_callback' => array( __CLASS__, 'filters_permission' ),
				)
			);

			register_rest_route(
				'supportcandy/v2',
				'/stats/overview',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_overview' ),
					'args'                => array(
						'group_by'   => array(
							'default'           => 'status',
							'validate_callback' => function ( $param ) {
								return in_array( $param, array( 'status', 'priority', 'category', 'day' ), true );
							},
						),
						'date_field' => array(
							'default'           => 'created',
							'validate_callback' => function ( $param ) {
								return in_array( $param, array( 'created', 'updated', 'closed' ), true );
							},
						),
						'from'       => array(
							'validate_callback' => function ( $param ) {
								return is_string( $param ) && false !== self::parse_date( $param, false );
							},
						),
						'to'         => array(
							'validate_callback' => function ( $param ) {
								return is_string( $param ) && false !== self::parse_date( $param, true );
							},
						),
					),
					'permission_callback' => array( __CLASS__, 'overview_permission' ),
				)
			);
		}

		/**
		 * Permission for /stats/filters: active agents.
		 *
		 * @return boolean
		 */
		public static function filters_permission() {

			return (bool) WPSC_Current_User::$current_user->is_agent;
		}

		/**
		 * Permission for /stats/overview: active agents with dashboard access.
		 *
		 * @return boolean
		 */
		public static function overview_permission() {

			$current_user = WPSC_Current_User::$current_user;
			return $current_user->is_agent && $current_user->agent->has_cap( 'dash-access' );
		}

		/**
		 * Strictly parse a date (UTC).
		 *
		 * @param string  $str - Y-m-d (start or end of that day) or Y-m-d H:i:s.
		 * @param boolean $end_of_day - treat a date without time as the last second of the day.
		 * @return string|false - Y-m-d H:i:s.
		 */
		private static function parse_date( $str, $end_of_day ) {

			$utc  = new DateTimeZone( 'UTC' );
			$date = false;

			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $str ) ) {
				$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $str, $utc );
				if ( $date && $end_of_day ) {
					$date = $date->setTime( 23, 59, 59 );
				}
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $str ) ) {
				$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $str, $utc );
			}

			if ( ! $date ) {
				return false;
			}

			$errors = DateTimeImmutable::getLastErrors();
			if ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) {
				return false;
			}

			return $date->format( 'Y-m-d H:i:s' );
		}

		/**
		 * Ticket counts per ticket list filter
		 *
		 * @return WP_REST_Response
		 */
		public static function get_filter_counts() {

			$current_user = WPSC_Current_User::$current_user;
			$filters      = $current_user->get_tl_filters();

			// everything that changes the result without firing a cache event.
			$args = array(
				md5( wp_json_encode( $filters ) ),
				md5( wp_json_encode( $current_user->get_tl_default_settings() ) ),
				WPSC_Functions::get_closed_statuses(),
			);

			$cached = WPSC_Stats_Cache::remember(
				'rest-stats-filters',
				$args,
				function () use ( $filters ) {
					return array(
						'computed_at' => gmdate( 'Y-m-d H:i:s' ),
						'data'        => self::compute_filter_counts( $filters ),
					);
				},
				true
			);

			return new WP_REST_Response(
				array(
					'default'     => $cached['data']['default'],
					'saved'       => $cached['data']['saved'],
					'truncated'   => $cached['data']['truncated'],
					'computed_at' => $cached['computed_at'],
				),
				200
			);
		}

		/**
		 * Count every filter through the ticket list route so that a count always equals the list total.
		 *
		 * @param array $filters - result of WPSC_Current_User::get_tl_filters().
		 * @return array
		 */
		private static function compute_filter_counts( $filters ) {

			$data = array(
				'default'   => array(),
				'saved'     => array(),
				'truncated' => false,
			);

			$slugs = array();
			foreach ( $filters['default'] as $index => $filter ) {
				$slugs[] = array( 'default', is_numeric( $index ) ? 'default-' . $index : $index, $filter['label'] );
			}
			foreach ( $filters['saved'] as $index => $filter ) {
				$slugs[] = array( 'saved', 'saved-' . $index, $filter['label'] );
			}

			if ( count( $slugs ) > self::MAX_FILTERS ) {
				$slugs             = array_slice( $slugs, 0, self::MAX_FILTERS );
				$data['truncated'] = true;
			}

			foreach ( $slugs as $item ) {

				// the deleted filter turns this flag off and nothing turns it back on.
				WPSC_Ticket_List::$is_active = 1;

				$request = new WP_REST_Request( 'GET', '/supportcandy/v2/tickets' );
				$request->set_query_params(
					array(
						'filter'   => $item[1],
						'per_page' => 1,
						'page'     => 1,
					)
				);
				$response = rest_do_request( $request );
				$result   = $response->get_data();

				$data[ $item[0] ][ $item[1] ] = array(
					'slug'  => $item[1],
					'label' => $item[2],
					'count' => 200 === $response->get_status() && isset( $result['total_items'] ) ? (int) $result['total_items'] : null,
				);
			}

			WPSC_Ticket_List::$is_active = 1;

			return $data;
		}

		/**
		 * Grouped ticket counts
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function get_overview( $request ) {

			$group_by     = $request->get_param( 'group_by' );
			$date_field   = $request->get_param( 'date_field' );

			$from_raw = $request->get_param( 'from' );
			$to_raw   = $request->get_param( 'to' );
			$from     = null !== $from_raw ? self::parse_date( (string) $from_raw, false ) : null;
			$to       = null !== $to_raw ? self::parse_date( (string) $to_raw, true ) : null;

			if ( ( null === $from ) !== ( null === $to ) ) {
				return new WP_Error( 'invalid_range', 'Send from and to together.', array( 'status' => 400 ) );
			}
			if ( null !== $from && $from > $to ) {
				return new WP_Error( 'invalid_range', 'from must not be later than to.', array( 'status' => 400 ) );
			}
			if ( 'day' === $group_by ) {
				if ( null === $from ) {
					return new WP_Error( 'invalid_range', 'group_by=day requires from and to.', array( 'status' => 400 ) );
				}
				$days = ( new DateTimeImmutable( substr( $from, 0, 10 ) ) )->diff( new DateTimeImmutable( substr( $to, 0, 10 ) ) )->days;
				if ( $days > self::MAX_DAYS ) {
					return new WP_Error( 'range_too_large', 'group_by=day supports at most ' . self::MAX_DAYS . ' days.', array( 'status' => 400 ) );
				}
			}

			$args = array(
				'group_by'   => $group_by,
				'date_field' => $date_field,
				'from'       => $from,
				'to'         => $to,
			);

			$cached = WPSC_Stats_Cache::remember(
				'rest-stats-overview',
				$args,
				function () use ( $args ) {
					return array(
						'computed_at' => gmdate( 'Y-m-d H:i:s' ),
						'data'        => self::compute_overview( $args ),
					);
				},
				true
			);

			return new WP_REST_Response(
				array(
					'group_by'    => $group_by,
					'date_field'  => $date_field,
					'from'        => $from,
					'to'          => $to,
					'total'       => $cached['data']['total'],
					'groups'      => $cached['data']['groups'],
					'computed_at' => $cached['computed_at'],
				),
				200
			);
		}

		/**
		 * Compute the grouped counts of the overview.
		 *
		 * @param array $args - group_by, date_field, from, to.
		 * @return array
		 */
		private static function compute_overview( $args ) {

			$current_user = WPSC_Current_User::$current_user;

			// fixed SQL only: nothing from the request reaches the query text.
			$columns = array(
				'created' => 'date_created',
				'updated' => 'date_updated',
				'closed'  => 'date_closed',
			);
			$column  = $columns[ $args['date_field'] ];

			switch ( $args['group_by'] ) {
				case 'priority':
					$sql = 't.priority';
					break;
				case 'category':
					$sql = 't.category';
					break;
				case 'day':
					$sql = 'DATE(t.' . $column . ')';
					break;
				default:
					$sql = 't.status';
			}

			$filter = array(
				'system_query' => $current_user->get_tl_system_query( array() ),
				'meta_query'   => array( 'relation' => 'AND' ),
			);
			if ( null !== $args['from'] ) {
				global $wpdb;
				$filter['meta_query'][] = array(
					'slug'    => 'custom_query',
					'compare' => '=',
					'val'     => $wpdb->prepare( 't.' . $column . ' BETWEEN %s AND %s', $args['from'], $args['to'] ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				);
			}

			$counts = WPSC_Ticket::count_grouped_by( $filter, $sql );
			$total  = array_sum( $counts );
			$groups = array();

			if ( 'day' === $args['group_by'] ) {

				$day = new DateTimeImmutable( substr( $args['from'], 0, 10 ) );
				$end = new DateTimeImmutable( substr( $args['to'], 0, 10 ) );
				while ( $day <= $end ) {
					$key      = $day->format( 'Y-m-d' );
					$groups[] = array(
						'date'  => $key,
						'count' => isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0,
					);
					$day      = $day->modify( '+1 day' );
				}
			} else {

				$models = array(
					'status'   => 'WPSC_Status',
					'priority' => 'WPSC_Priority',
					'category' => 'WPSC_Category',
				);
				$model  = $models[ $args['group_by'] ];
				$items  = $model::find( array( 'items_per_page' => 0 ), false )['results'];
				$seen   = array();
				foreach ( $items as $item ) {
					$id       = (int) $item['id'];
					$seen[]   = $id;
					$groups[] = array(
						'id'    => $id,
						'name'  => $item['name'],
						'count' => isset( $counts[ $id ] ) ? (int) $counts[ $id ] : 0,
					);
				}

				// counts whose record no longer exists.
				foreach ( $counts as $id => $count ) {
					if ( ! in_array( (int) $id, $seen, true ) ) {
						$groups[] = array(
							'id'    => (int) $id,
							'name'  => '',
							'count' => (int) $count,
						);
					}
				}
			}

			return array(
				'total'  => (int) $total,
				'groups' => $groups,
			);
		}
	}

	WPSC_REST_Stats::init();
endif;
