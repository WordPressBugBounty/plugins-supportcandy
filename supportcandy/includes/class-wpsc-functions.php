<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_Functions' ) ) :

	final class WPSC_Functions {

		/**
		 * Reference classes. Used to provide objects on runtime.
		 *
		 * @var string
		 */
		public static $ref_classes;

		/**
		 * Initialize class
		 */
		public static function init() {

			// Load ref classes.
			add_action( 'init', array( __CLASS__, 'load_ref_classes' ), 1 );

			// Refresh paid customer option when plugins state changes.
			add_action( 'activated_plugin', array( __CLASS__, 'update_paid_customer_status_option' ) );
			add_action( 'deactivated_plugin', array( __CLASS__, 'update_paid_customer_status_option' ), 99 );
		}

		/**
		 * Load ref classes
		 */
		public static function load_ref_classes() {

			self::$ref_classes = apply_filters( 'wpsc_load_ref_classes', array() );
		}

		/**
		 * Return an object for ref class
		 *
		 * @param string|int        $ref_class - reference class.
		 * @param string|object|int $value - value.
		 * @return object
		 */
		public static function get_object( $ref_class, $value ) {

			$object = null;

			switch ( $ref_class ) {

				case 'wp_user':
					$object = $value ? get_user_by( 'ID', $value ) : null;
					break;

				case 'datetime':
					$object = $value && $value !== '0000-00-00 00:00:00' ? DateTime::createFromFormat( 'Y-m-d H:i:s', $value ) : '';
					break;

				case 'dateinterval':
					$object = $value ? new DateInterval( $value ) : new DateInterval( 'PT0M' );
					break;

				case 'wpsc_cft':
					$object = isset( self::$ref_classes[ $value ] ) ? self::$ref_classes[ $value ]['class'] : null;
					break;

				case 'wpsc_customer':
					if ( $value && ! is_object( $object ) && isset( self::$ref_classes[ $ref_class ] ) ) {
						$class  = self::$ref_classes[ $ref_class ]['class'];
						$object = new $class( $value );
					} else {
						$object = WPSC_Customer::get_anonymous_customer();
					}
					break;

				case 'wpsc_ticket':
					if ( $value && isset( self::$ref_classes[ $ref_class ] ) ) {
						$class  = self::$ref_classes[ $ref_class ]['class'];
						$object = new $class( $value );
						// A ticket referenced from another record (a todo, a thread, a timer log, ...)
						// may have since been archived - archived tickets are moved out of the live
						// tickets table entirely, so the lookup above resolves to an empty object. Fall
						// back to the archived-ticket table rather than silently returning a blank
						// ticket (blank id, blank subject, blank link) to every caller.
						if ( ! $object->id ) {
							$object = new WPSC_Archive_Ticket( $value );
						}
					}
					break;

				default:
					$object = apply_filters( 'wpsc_fun_get_object', $value, $ref_class );
					if ( ! is_object( $object ) && isset( self::$ref_classes[ $ref_class ] ) ) {
						$class  = self::$ref_classes[ $ref_class ]['class'];
						$object = new $class( $value );
					}
			}

			return $object ? $object : $value;
		}

		/**
		 * Return value to be saved in model db for an abject
		 *
		 * @param string $ref_class - reference class.
		 * @param object $value - value.
		 * @return object
		 */
		public static function set_object( $ref_class, $value ) {

			$save_val = '';
			switch ( $ref_class ) {

				case 'wp_user':
					$save_val = $value->ID;
					break;

				case 'datetime':
					$save_val = $value->format( 'Y-m-d H:i:s' );
					break;

				case 'dateinterval':
					$save_val = self::date_interval_to_string( $value );
					break;

				default:
					if ( isset( self::$ref_classes[ $ref_class ] ) ) {
						$key      = self::$ref_classes[ $ref_class ]['save-key'];
						$save_val = $value->$key;
					}
			}

			return $save_val ? $save_val : $value;
		}

		/**
		 * Return search string given in model filters array
		 *
		 * @param array $filter - filter array.
		 * @return string
		 */
		public static function get_filter_search_str( $filter ) {

			return isset( $filter['search'] ) ? addslashes( trim( $filter['search'] ) ) : '';
		}

		/**
		 * Parse user filter for models which has static schema
		 *
		 * @param string $class_name - Class name of the model.
		 * @param array  $filters - User filters array.
		 * @return string
		 */
		public static function parse_user_filters( $class_name, $filters ) {

			global $wpdb;

			// Invalid filter.
			if ( ! isset( $filters['relation'] ) || count( $filters ) < 2 ) {
				return '1=1';
			}

			$relation   = $filters['relation'];
			$filter_str = array();

			foreach ( $filters as $key => $filter ) {

				// Skip if current element is relation indicator.
				if ( $key === 'relation' ) {
					continue;
				}

				// Invalid filter if it is not an array.
				if ( ! is_array( $filter ) ) {
					return '1=1';
				}

				// Call recursively if there is multi-layer filter detected.
				if ( isset( $filter['relation'] ) ) {
					$filter_str[] = self::parse_user_filters( $class_name, $filter );
					continue;
				}

				// Invalid filter if it does not contain slug, compare and val indexes.
				$slug    = isset( $filter['slug'] ) ? self::sanitize_sql_key( $filter['slug'] ) : false;
				$compare = isset( $filter['compare'] ) ? $filter['compare'] : false;
				$val     = isset( $filter['val'] ) || $filter['val'] == null ? $filter['val'] : false;
				if ( ! $slug || ! $compare || $val === false ) {
					return '1=1';
				}

				// custom filter.
				if ( $slug === 'custom_query' ) {

					$filter_str[] = $val;

				} else {
					switch ( $compare ) {

						case '<':
						case '=':
						case '>':
						case '<=':
						case '>=':
							if ( $class_name::$schema[ $slug ]['has_multiple_val'] ) {
								$filter_str[] = '1=1';
								break;
							}
							$filter_str[] = $slug . ' ' . $compare . ' \'' . esc_sql( $val ) . '\'';
							break;

						case 'BETWEEN':
							$filter_str[] = $slug . ' BETWEEN \'' . esc_sql( $val[0] ) . '\' AND \'' . esc_sql( $val[1] ) . '\'';
							break;

						case 'IN':
							if ( $class_name::$schema[ $slug ]['has_multiple_val'] ) {

								$rlike = array();
								foreach ( $val as $match ) {

									$rlike[] = $slug . ' RLIKE \'(^|[|])' . esc_sql( $match ) . '($|[|])\'';
								}
								$filter_str[] = '( ' . implode( ' OR ', $rlike ) . ' )';

							} else {

								$filter_str[] = $slug . ' IN ( \'' . implode( '\', \'', esc_sql( $val ) ) . '\' )';
							}
							break;

						case 'NOT IN':
							if ( $class_name::$schema[ $slug ]['has_multiple_val'] ) {

								$rlike = array();
								foreach ( $val as $match ) {

									$rlike[] = $slug . ' NOT RLIKE \'(^|[|])' . esc_sql( $match ) . '($|[|])\'';
								}
								$filter_str[] = '( ' . implode( ' OR ', $rlike ) . ' )';

							} else {

								$filter_str[] = $slug . ' NOT IN ( \'' . implode( '\', \'', esc_sql( $val ) ) . '\' )';
							}
							break;

						case 'IS':
							$filter_str[] = $slug . ' IS NULL';
							break;

						case 'IS NOT':
							$filter_str[] = $slug . ' IS NOT NULL';
							break;

						case 'LIKE':
							$filter_str[] = $slug . ' ' . $compare . ' \'%' . esc_sql( $wpdb->esc_like( $val ) ) . '%\'';
							break;
					}
				}
			}

			return count( $filter_str ) > 1 ?
				'( ' . implode( ' ' . $relation . ' ', $filter_str ) . ' )' :
				$filter_str[0];
		}

		/**
		 * Get order for find method of models
		 *
		 * @param array $filter - filter array.
		 * @return string
		 */
		public static function parse_order( $filter ) {

			$orderby = isset( $filter['orderby'] ) && $filter['orderby'] ?
				$filter['orderby'] : '';

			if ( ! $orderby ) {
				return '';
			}

			$order = isset( $filter['order'] ) && $filter['order'] && in_array( $filter['order'], array( 'ASC', 'DESC' ) ) ?
				$filter['order'] : 'ASC';

			$orderby_slug = isset( $filter['orderby_slug'] ) && $filter['orderby_slug'] ? $filter['orderby_slug'] : '';
			$cf = WPSC_Custom_Field::get_cf_by_slug( $orderby_slug );

			if ( $cf && $cf->type::$slug == 'cf_number' ) {

				return 'ORDER BY CAST(' . $orderby . ' AS SIGNED ) ' . $order . ' ';
			} else {

				return 'ORDER BY ' . $orderby . ' ' . $order . ' ';
			}
		}

		/**
		 * Get order for find method of models
		 *
		 * @param array $filter - filter array.
		 * @return string
		 */
		public static function parse_limit( $filter ) {

			$items_per_page = isset( $filter['items_per_page'] ) ?
				intval( $filter['items_per_page'] ) : 0;

			if ( $items_per_page == 0 ) {
				return '';
			}

			$page_no = isset( $filter['page_no'] ) && is_numeric( $filter['page_no'] ) ?
				intval( $filter['page_no'] ) : 1;

			$offset = ( $page_no - 1 ) * $items_per_page;

			return 'LIMIT ' . $offset . ', ' . $items_per_page;
		}

		/**
		 * Calculate total pages, has_next_page, results, etc. for models
		 *
		 * @param array $results - page result.
		 * @param int   $total_items - total page items.
		 * @param array $filter - filter items.
		 * @return array
		 */
		public static function parse_response( $results, int $total_items, $filter ) {

			$items_per_page = isset( $filter['items_per_page'] ) ?
				intval( $filter['items_per_page'] ) : 0;

			if ( ! $items_per_page ) {
				return array(
					'total_items' => $total_items,
					'results'     => $results,
				);
			}

			$page_no = isset( $filter['page_no'] ) && is_numeric( $filter['page_no'] ) ?
				intval( $filter['page_no'] ) : 1;

			$total_pages = ceil( $total_items / $items_per_page );

			$has_next_page = $page_no < $total_pages ? true : false;

			return array(
				'total_items'    => $total_items,
				'items_per_page' => $items_per_page,
				'current_page'   => $page_no,
				'total_pages'    => $total_pages,
				'has_next_page'  => $has_next_page,
				'results'        => $results,
			);
		}

		/**
		 * Check whether current page is supportcandy page or not
		 * Used for loading framework.
		 * Pages like dashboard pages and where wpsc shortcode is present are considered true.
		 *
		 * @return boolean
		 */
		public static function is_wpsc_page() {

			if ( is_admin() ) {

				return isset( $_REQUEST['page'] ) && is_string( $_REQUEST['page'] ) && 0 === strpos( $_REQUEST['page'], 'wpsc-' ); // phpcs:ignore

			} else {

				return true;
			}
		}

		/**
		 * Check whether framework snippets, inline scripts and styles should be printed in footer.
		 * On admin, only SupportCandy screens print by default; add-ons can opt in their screens
		 * using `wpsc_print_admin_footer` filter.
		 *
		 * @return boolean
		 */
		public static function is_print_footer_page() {

			if ( is_admin() ) {
				return (bool) apply_filters( 'wpsc_print_admin_footer', self::is_wpsc_page() );
			}

			return self::is_load_scripts_page();
		}

		/**
		 * Print user avatar. Shows the user's avatar if they have one, otherwise initials on a colored circle.
		 *
		 * @param string  $name - user name (used for initials).
		 * @param string  $email - user email (used to look up avatar). Empty to always show initials.
		 * @param integer $seed - number used to pick the color (usually record id) so that same user has same color everywhere.
		 * @param integer $size - avatar size in pixels.
		 * @return void
		 */
		public static function print_avatar( $name, $email, $seed, $size = 28 ) {

			echo self::get_avatar( $name, $email, $seed, $size ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		/**
		 * Get user avatar html. See print_avatar().
		 *
		 * @param string  $name - user name (used for initials).
		 * @param string  $email - user email (used to look up avatar). Empty to always show initials.
		 * @param integer $seed - number used to pick the color (usually record id) so that same user has same color everywhere.
		 * @param integer $size - avatar size in pixels.
		 * @return string
		 */
		public static function get_avatar( $name, $email, $seed, $size = 28 ) {

			$colors   = array( '#6366f1', '#0ea5e9', '#14b8a6', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#64748b' );
			$words    = array_slice( array_filter( preg_split( '/\s+/', trim( (string) $name ) ) ), 0, 2 );
			$initials = '';
			foreach ( $words as $word ) {
				$initials .= mb_substr( $word, 0, 1 );
			}

			// d=404 makes gravatar answer 404 when user has no avatar so the image removes itself and initials show.
			$url = $email
				? get_avatar_url(
					$email,
					array(
						'size'    => $size * 2,
						'default' => '404',
					)
				)
				: false;

			$size  = intval( $size );
			$style = 'background-color:' . $colors[ intval( $seed ) % count( $colors ) ] . ';width:' . $size . 'px;height:' . $size . 'px;font-size:' . round( $size * 0.39 ) . 'px;';

			$html  = '<span class="wpsc-av ' . ( $size >= 40 ? 'wpsc-av-lg' : '' ) . '" style="' . esc_attr( $style ) . '">';
			$html .= esc_html( $initials );
			if ( $url ) {
				$html .= '<img src="' . esc_url( $url ) . '" alt="" loading="lazy" onerror="this.remove()">';
			}
			$html .= '</span>';

			return $html;
		}

		/**
		 * Check whether current use is site admin or not
		 *
		 * @return boolean
		 */
		public static function is_site_admin() {

			global $current_user;
			return $current_user && $current_user->ID && $current_user->has_cap( 'manage_options' ) ? true : false;
		}

		/**
		 * Get default filter auto-increament number
		 *
		 * @return integer
		 */
		public static function get_tl_df_auto_increament() {

			$index = intval( get_option( 'wpsc-tl-df-auto-increament', 0 ) );
			update_option( 'wpsc-tl-df-auto-increament', ++$index );
			return $index;
		}

		/**
		 * Get user custom filter auto-increament number
		 *
		 * @return integer
		 */
		public static function get_tl_cf_auto_increament() {

			global $current_user;
			$index = intval( get_user_meta( $current_user->ID, get_current_blog_id() . '-wpsc-tl-cf-auto-increament', true ) );
			update_user_meta( $current_user->ID, get_current_blog_id() . '-wpsc-tl-cf-auto-increament', ++$index );
			return $index;
		}

		/**
		 * Return css classes string as per size
		 *
		 * @param WPSC_custom_field $cf - custom field.
		 * @param array             $tff - ticket form field.
		 * @return string
		 */
		public static function get_tff_classes( $cf, $tff ) {

			$classes = 'wpsc-tff ' . $cf->slug . ' wpsc-xs-12 ';
			switch ( $tff['width'] ) {
				case '1/3':
					$classes .= 'wpsc-sm-4 wpsc-md-4 wpsc-lg-4 ';
					break;

				case 'half':
					$classes .= 'wpsc-sm-6 wpsc-md-6 wpsc-lg-6 ';
					break;

				case 'full':
					$classes .= 'wpsc-sm-12 wpsc-md-12 wpsc-lg-12 ';
					break;
			}
			$classes   .= $tff['is-required'] ? 'required ' : '';
			$visibility = WPSC_TFF::get_visibility( $tff, true );
			$classes   .= $visibility ? 'wpsc-hidden conditional' : 'wpsc-visible';

			return $classes;
		}

		/**
		 * Sort an array with key
		 *
		 * @param array $array_name - macro array.
		 * @param array $on - title.
		 * @param array $order - SORT_ASC.
		 * @return array
		 */
		public static function array_sort( $array_name, $on, $order = SORT_ASC ) {

			$new_array      = array();
			$sortable_array = array();

			if ( count( $array_name ) > 0 ) {
				foreach ( $array_name as $k => $v ) {
					if ( is_array( $v ) ) {
						foreach ( $v as $k2 => $v2 ) {
							if ( $k2 == $on ) {
								$sortable_array[ $k ] = $v2;
							}
						}
					} else {
						$sortable_array[ $k ] = $v;
					}
				}
				switch ( $order ) {
					case SORT_ASC:
						asort( $sortable_array );
						break;
					case SORT_DESC:
						arsort( $sortable_array );
						break;
				}
				foreach ( $sortable_array as $k => $v ) {
					$new_array[ $k ] = $array_name[ $k ];
				}
			}
			return $new_array;
		}

		/**
		 * Convert date from WP timezone date to UTC equivalent date
		 *
		 * @param string $date_str - date to UTC equivalent date.
		 * @return DateTime
		 */
		public static function get_utc_date_str( $date_str ) {

			$tz   = wp_timezone();
			$date = DateTime::createFromFormat( 'Y-m-d H:i:s', $date_str, $tz );
			$date->setTimezone( new DateTimeZone( '+0000' ) );
			return $date->format( 'Y-m-d H:i:s' );
		}

		/**
		 * Check whether given date is valid or not
		 *
		 * @param string $date - date string.
		 * @param string $format - date format.
		 * @return boolean
		 */
		public static function is_valid_date( $date, $format = 'Y-m-d' ) {
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}(:\d{2})?$/', $date ) ) {
				return self::is_valid_datetime( $date );
			}
			$d = DateTime::createFromFormat( $format, $date );
			return $d && $d->format( $format ) === $date;
		}

		/**
		 * Check whether given datetime is valid or not
		 *
		 * @param string $datetime - datetime string.
		 * @return boolean
		 */
		public static function is_valid_datetime( $datetime ) {

			if ( ! is_string( $datetime ) ) {
				return false;
			}
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $datetime ) ) {
				return self::is_valid_date( $datetime );
			}
			$datetime = trim( $datetime );
			$formats = array(
				'Y-m-d H:i',
				'Y-m-d H:i:s',
			);

			foreach ( $formats as $format ) {
				$dt = DateTime::createFromFormat( $format, $datetime );
				if (
					$dt !== false &&
					$dt->format( $format ) === $datetime
				) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Check whether given time is valid or not
		 *
		 * @param string $time - time string.
		 * @return boolean
		 */
		public static function is_valid_time( $time ) {
			if ( ! is_string( $time ) ) {
				return false;
			}

			// Accept HH:MM or HH:MM:SS (24-hour).
			return (bool) preg_match(
				'/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/',
				$time
			);
		}

		/**
		 * Normalize date string to UTC date string
		 *
		 * @param string  $date - date string.
		 * @param boolean $end_of_day - end of day flag.
		 * @return string|false
		 */
		public static function normalize_date( $date, $end_of_day = false ) {
			if ( ! is_string( $date ) ) {
				return false;
			}

			$date = trim( $date );

			$formats = array(
				'Y-m-d H:i:s',
				'Y-m-d',
			);

			foreach ( $formats as $format ) {
				$dt = DateTime::createFromFormat( $format, $date );
				if ( $dt instanceof DateTime ) {
					if ( $format === 'Y-m-d' ) {
						$dt->setTime(
							$end_of_day ? 23 : 0,
							$end_of_day ? 59 : 0,
							$end_of_day ? 59 : 0
						);
					}
					return self::get_utc_date_str( $dt->format( 'Y-m-d H:i:s' ) );
				}
			}

			return false;
		}

		/**
		 * Return SQL BETWEEN string
		 *
		 * @param string $column - column name.
		 * @param string $from - from value.
		 * @param string $to - to value.
		 * @return string
		 */
		public static function sql_between( $column, $from, $to ) {
			return sprintf(
				"%s BETWEEN '%s' AND '%s'",
				$column,
				esc_sql( $from ),
				esc_sql( $to )
			);
		}


		/**
		 * Get new ticket url
		 *
		 * @return string
		 */
		public static function get_new_ticket_url() {

			$page_settings = get_option( 'wpsc-gs-page-settings' );
			$url           = '';

			if ( $page_settings['new-ticket-page'] == 'default' && $page_settings['support-page'] ) {

				$url = get_permalink( $page_settings['support-page'] );
				$url = add_query_arg( array( 'wpsc-section' => 'new-ticket' ), $url );

			} elseif ( $page_settings['new-ticket-page'] == 'custom' && $page_settings['new-ticket-url'] ) {

				$url = $page_settings['new-ticket-url'];
			}

			return apply_filters( 'wpsc_get_new_ticket_url', $url );
		}

		/**
		 * Load package for third-party php library without composer
		 *
		 * @param string $dir - directory path of package.
		 * @return void
		 */
		public static function load_library( $dir ) {

			$composer   = json_decode( file_get_contents( "$dir/composer.json" ), 1 ); // phpcs:ignore
			$namespaces = $composer['autoload']['psr-4'];

			// Foreach namespace specified in the composer, load the given classes.
			foreach ( $namespaces as $namespace => $classpaths ) {
				if ( ! is_array( $classpaths ) ) {
					$classpaths = array( $classpaths );
				}
				spl_autoload_register(
					function ( $classname ) use ( $namespace, $classpaths, $dir ) {
						// Check if the namespace matches the class we are looking for.
						if ( preg_match( '#^' . preg_quote( $namespace, '/' ) . '#', $classname ) ) {
							// Remove the namespace from the file path since it's psr4.
							$classname = str_replace( $namespace, '', $classname );
							$filename  = preg_replace( '#\\\\#', '/', $classname ) . '.php';
							foreach ( $classpaths as $classpath ) {
								$fullpath = $dir . '/' . $classpath . "/$filename";
								if ( file_exists( $fullpath ) ) {
									include_once $fullpath;
								}
							}
						}
					}
				);
			}
		}

		/**
		 * Create a random string
		 *
		 * @param integer $length -  random string length.
		 * @return string
		 */
		public static function get_random_string( $length = 8 ) {

			$characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
			$string     = '';
			for ( $i = 0; $i < $length; $i++ ) {
				$string .= $characters[ wp_rand( 0, strlen( $characters ) - 1 ) ];
			}
			return $string;
		}

		/**
		 * Perform sum of date intervals
		 *
		 * @param array $arr - date interval array.
		 * @return DateInterval
		 */
		public static function date_interval_sum( $arr ) {

			$response    = $arr[0];
			$arrau_count = count( $arr );
			for ( $i = 1; $i < $arrau_count; $i++ ) {
				$today     = new DateTime();
				$sum_today = clone $today;
				$sum_today->add( $response );
				$sum_today->add( $arr[ $i ] );
				$response = $today->diff( $sum_today );
			}
			return $response;
		}

		/**
		 * Return string representation of date interval
		 *
		 * @param DateInterval $diff - date interval.
		 * @return string
		 */
		public static function date_interval_to_string( $diff ) {

			$str = 'P';

			if ( $diff->days ) {

				$str .= $diff->format( '%aD' );

			} elseif ( $diff->d ) {

				$str .= $diff->format( '%dD' );

			}

			if ( $diff->h || $diff->i ) {

				$str .= 'T';
				$str .= $diff->h ? $diff->format( '%hH' ) : '';
				$str .= $diff->i ? $diff->format( '%iM' ) : '';
			}

			if ( $str === 'P' ) {
				$str = 'PT0M';
			}

			return $str;
		}

		/**
		 * Return readable time interval so that we can print this on user interface.
		 *
		 * @param DateInterval $diff - time interval.
		 * @return string
		 */
		public static function date_interval_to_readable( $diff ) {

			$arr = array();

			// days.
			if ( $diff->days ) {

				$arr[] = sprintf(
					/* translators: %d: number of days */
					__( '%dd', 'supportcandy' ),
					$diff->format( '%a' )
				);

			} elseif ( $diff->d ) {

				$arr[] = sprintf(
					/* translators: %d: number of days */
					__( '%dd', 'supportcandy' ),
					$diff->format( '%d' )
				);

			}

			// hours.
			if ( $diff->h ) {
				$arr[] = sprintf(
					/* translators: %d: number of hours */
					__( '%dh', 'supportcandy' ),
					$diff->format( '%h' )
				);
			}

			// minutes.
			if ( $diff->i ) {
				$arr[] = sprintf(
					/* translators: %d: number of minutes */
					__( '%dm', 'supportcandy' ),
					$diff->format( '%i' )
				);
			}

			return $arr ? implode( ' ', $arr ) : '0m';
		}

		/**
		 * Return time interval object from readable string (usually comes from user interface)
		 *
		 * @param string $str - string to date format.
		 * @return DateInterval
		 */
		public static function readable_to_date_interval( $str ) {

			// remove spaces in between.
			$str = str_replace( ' ', '', $str );

			// invalid if not given.
			if ( ! $str ) {
				return false;
			}

			// validate format.
			$flag = preg_match( '/^(\d*d)?(\d*h)?(\d*m)?$/', $str, $matches );
			if ( ! $flag ) {
				return false;
			}

			// build interval string.
			$str  = 'P';
			$str .= $matches[1] ? strtoupper( $matches[1] ) : '';
			if ( $matches[2] || $matches[3] ) {
				$str .= 'T';
				$str .= $matches[2] ? strtoupper( $matches[2] ) : '';
				$str .= $matches[3] ? strtoupper( $matches[3] ) : '';
			}

			// return dateinterval object.
			return new DateInterval( $str );
		}

		/**
		 * Return time ago string for highest unit. For example, if difference is 2hr 30min 34sec then return 2 hour ago.
		 *
		 * @param DateInterval $diff - date interval object.
		 * @return string
		 */
		public static function date_interval_highest_unit_ago( $diff ) {

			// return years if any.
			if ( $diff->y ) {
				return sprintf(
					/* translators: %d: number of years */
					__( '%d years ago', 'supportcandy' ),
					intval( $diff->format( '%y' ) )
				);
			}

			// return months if any.
			if ( $diff->m ) {
				return sprintf(
					/* translators: %d: number of months */
					__( '%d months ago', 'supportcandy' ),
					intval( $diff->format( '%m' ) )
				);
			}

			// return days if any.
			$days = $diff->days ? intval( $diff->format( '%a' ) ) : intval( $diff->format( '%d' ) );
			if ( $days ) {
				return sprintf(
					/* translators: %d: number of days */
					__( '%d days ago', 'supportcandy' ),
					$days
				);
			}

			// return hours if any.
			if ( $diff->h ) {
				return sprintf(
					/* translators: %d: number of hours */
					__( '%d hours ago', 'supportcandy' ),
					intval( $diff->format( '%h' ) )
				);
			}

			// return minutes if any.
			if ( $diff->i ) {
				return sprintf(
					/* translators: %d: number of minutes */
					__( '%d minutes ago', 'supportcandy' ),
					intval( $diff->format( '%i' ) )
				);
			}

			// return seconds if any.
			if ( $diff->s ) {
				return sprintf(
					/* translators: %d: number of seconds */
					__( '%d seconds ago', 'supportcandy' ),
					intval( $diff->format( '%s' ) )
				);
			}

			return __( 'Just now', 'supportcandy' );
		}

		/**
		 * Return day name
		 *
		 * @param int $day - week days.
		 * @return string
		 */
		public static function get_day_name( $day ) {

			$days = array(
				1 => wpsc__( 'Monday' ),
				2 => wpsc__( 'Tuesday' ),
				3 => wpsc__( 'Wednesday' ),
				4 => wpsc__( 'Thursday' ),
				5 => wpsc__( 'Friday' ),
				6 => wpsc__( 'Saturday' ),
				7 => wpsc__( 'Sunday' ),
			);
			return isset( $days[ $day ] ) ? $days[ $day ] : '';
		}

		/**
		 * Return month name
		 *
		 * @param int $month - month names.
		 * @return string
		 */
		public static function get_month_name( $month ) {

			$months = array(
				1  => wpsc__( 'January' ),
				2  => wpsc__( 'February' ),
				3  => wpsc__( 'March' ),
				4  => wpsc__( 'April' ),
				5  => wpsc__( 'May' ),
				6  => wpsc__( 'June' ),
				7  => wpsc__( 'July' ),
				8  => wpsc__( 'August' ),
				9  => wpsc__( 'September' ),
				10 => wpsc__( 'October' ),
				11 => wpsc__( 'November' ),
				12 => wpsc__( 'December' ),
			);
			return isset( $months[ $month ] ) ? $months[ $month ] : '';
		}

		/**
		 * Sanitize SQL key to allow only possible lowercase keys with joins.
		 *
		 * @param string $key - key to sanitize.
		 * @return string
		 */
		public static function sanitize_sql_key( $key ) {

			$sanitized_key = '';

			if ( is_scalar( $key ) ) {
				$key = strtolower( $key );
				if ( preg_match( '/^([a-z]{1,2}\.)?[a-z0-9_]+$/', $key ) ) {
					$sanitized_key = $key;
				}
			}

			return $sanitized_key;
		}

		/**
		 * Sanitize date string e.g. "2022-12-25" and return with datetime format
		 *
		 * @param string $date - date string to be sanitized.
		 * @return string
		 */
		public static function sanitize_date( $date ) {

			if ( ! $date ) {
				return $date;
			}

			if ( ! preg_match( '/\d{4}-\d{2}-\d{2}/', $date ) ) {
				return '';
			}

			$format = 'Y-m-d';
			$d = DateTime::createFromFormat( $format, $date );
			return $d && $d->format( $format ) == $date ? $date . ' 00:00:00' : '';
		}

		/**
		 * Sanitize date string e.g. "2022-12-25 12:00:00"
		 *
		 * @param string $date - date string to be sanitized.
		 * @return string
		 */
		public static function sanitize_datetime( $date ) {

			if ( ! $date ) {
				return $date;
			}

			if ( ! preg_match( '/\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}/', $date ) ) {
				return '';
			}

			$format = 'Y-m-d H:i';
			$d = DateTime::createFromFormat( $format, $date );
			return $d && $d->format( $format ) == $date ? $date . ':00' : '';
		}

		/**
		 * Sanitize time string e.g. "12:31"
		 *
		 * @param string $time - time string to be sanitized.
		 * @return string
		 */
		public static function sanitize_time( $time ) {

			if ( ! $time ) {
				return $time;
			}

			if ( ! preg_match( '/(\d{2}):(\d{2})/', $time, $matches ) ) {
				return '';
			}

			return intval( $matches[1] ) < 24 && intval( $matches[2] ) < 60 ? $time : '';
		}

		/**
		 * Sanitize email string
		 *
		 * @param string $email - email string to be sanitized.
		 * @return string
		 */
		public static function sanitize_email( $email ) {

			return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
		}

		/**
		 * Sanitize url string
		 *
		 * @param string $url - email string to be sanitized.
		 * @return string
		 */
		public static function sanitize_url( $url ) {

			return filter_var( $url, FILTER_VALIDATE_URL ) ? $url : '';
		}

		/**
		 * Sanitize attachment id came as user input
		 *
		 * @param integer $id - attachment id.
		 * @return integer|boolean
		 */
		public static function sanitize_attachment( $id ) {

			if ( ! $id ) {
				return false;
			}

			$attachment = new WPSC_Attachment( $id );
			return $attachment->id ? $id : false;
		}

		/**
		 * Sanitize option id provided by user
		 *
		 * @param integer           $id - option id.
		 * @param WPSC_Custom_Field $cf - custom field object.
		 * @param array             $options - array of option objects.
		 * @return integer|boolean
		 */
		public static function sanitize_option( $id, $cf, $options ) {

			$option = new WPSC_Option( $id );
			$options = array_filter(
				array_map(
					fn( $option ) => $option->id ? $option->id : false,
					$options
				)
			);
			return $option->id && in_array( $option->id, $options ) ? $id : false;
		}

		/**
		 * Get current language iso code. Use for datepicker library.
		 *
		 * @return string
		 */
		public static function get_locale_iso() {

			$locale = substr( get_locale(), 0, 2 );
			if ( $locale == 'el' ) {
				$locale = 'gr';
			}
			return $locale;
		}

		/**
		 * Get anonymous customer id.
		 *
		 * @return object
		 */
		public static function anonymous_customer() {

			global $wpdb;
			$id = get_option( 'wpsc-anonymous-user-id' );
			if ( ! $id ) {

				// add anonymous customer to customer table.
				$success = $wpdb->insert(
					$wpdb->prefix . 'psmsc_customers',
					array(
						'name'  => 'Anonymous',
						'email' => 'anonymous@anonymous.anonymous',
					)
				);
				if ( ! $success ) {
					return false;
				}

				// Store anonymous customer ID in option.
				$id = $wpdb->insert_id;
				update_option( 'wpsc-anonymous-user-id', $id );
			}

			$anonymous = new WPSC_Customer( $id );
			return $anonymous;
		}

		/**
		 * Calculate date range
		 *
		 * @param string $date - date string.
		 * @return array
		 */
		public static function get_dashboard_date_range( $date ) {

			$today = new DateTime();
			switch ( $date ) {
				case 'today':
					// Start of today at 00:00:00.
					$today_start = clone $today;
					$today_start->setTime( 0, 0, 0 );
					// End of today with the current time.
					$today_end = clone $today;
					return array( $today_start->format( 'Y-m-d H:i:s' ), $today_end->format( 'Y-m-d H:i:s' ) );

				case 'yesterday':
					// Start of yesterday at 00:00:00.
					$yesterday_start = clone $today;
					$yesterday_start->modify( '-1 day' )->setTime( 0, 0, 0 );
					// End of yesterday at 23:59:59.
					$yesterday_end = clone $yesterday_start;
					$yesterday_end->setTime( 23, 59, 59 );
					return array( $yesterday_start->format( 'Y-m-d H:i:s' ), $yesterday_end->format( 'Y-m-d H:i:s' ) );

				case 'last-7':
					// Calculate last 7 days from today's date.
					$last7_days_start = clone $today;
					$last7_days_start->modify( '-6 days' )->setTime( 0, 0, 0 );
					$last7_days_end = clone $today;
					$last7_days_end->setTime( 23, 59, 59 );
					return array( $last7_days_start->format( 'Y-m-d H:i:s' ), $last7_days_end->format( 'Y-m-d H:i:s' ) );

				case 'this-week':
					// Calculate this week's start and end (Sunday to Saturday).
					$week_start = clone $today;
					$week_start->modify( 'last Sunday' )->setTime( 0, 0, 0 );
					$week_end = clone $week_start;
					$week_end->modify( 'next Saturday' )->setTime( 23, 59, 59 );
					return array( $week_start->format( 'Y-m-d H:i:s' ), $week_end->format( 'Y-m-d H:i:s' ) );

				case 'last-week':
					// Calculate last week's start and end (Sunday to Saturday).
					$last_week_start = clone $today;
					$last_week_start->modify( 'last Sunday' )->sub( new DateInterval( 'P7D' ) )->setTime( 0, 0, 0 );
					$last_week_end = clone $last_week_start;
					$last_week_end->modify( 'next Saturday' )->setTime( 23, 59, 59 );
					return array( $last_week_start->format( 'Y-m-d H:i:s' ), $last_week_end->format( 'Y-m-d H:i:s' ) );

				case 'last-30-days':
					// Calculate last 30 days from today's date.
					$last30_days_start = clone $today;
					$last30_days_start->modify( '-29 days' )->setTime( 0, 0, 0 );
					return array( $last30_days_start->format( 'Y-m-d H:i:s' ), $today->format( 'Y-m-d H:i:s' ) );

				case 'this-month':
					// Calculate this month's start and end date.
					$start_month = clone $today;
					$start_month->modify( 'first day of this month' )->setTime( 0, 0, 0 );
					$end_month = clone $today;
					$end_month->setTime( 23, 59, 59 );
					return array( $start_month->format( 'Y-m-d H:i:s' ), $end_month->format( 'Y-m-d H:i:s' ) );

				case 'this-quarter':
					// Calculate this quarter's start and end date.
					$month = (int) $today->format( 'n' );
					$start_quarter = clone $today;
					$start_quarter->setDate( $today->format( 'Y' ), floor( ( $month - 1 ) / 3 ) * 3 + 1, 1 )->setTime( 0, 0, 0 );
					return array( $start_quarter->format( 'Y-m-d H:i:s' ), $today->format( 'Y-m-d H:i:s' ) );

				case 'this-year':
					// Calculate this year's start date to today.
					$start_year = clone $today;
					$start_year->setDate( $today->format( 'Y' ), 1, 1 )->setTime( 0, 0, 0 );
					return array( $start_year->format( 'Y-m-d H:i:s' ), $today->format( 'Y-m-d H:i:s' ) );

				case 'last-month':
					// Calculate last month's start and end date.
					$last_month_start = clone $today;
					$last_month_start->modify( 'first day of last month' )->setTime( 0, 0, 0 );
					$last_month_end = clone $today;
					$last_month_end->modify( 'last day of last month' )->setTime( 23, 59, 59 );
					return array( $last_month_start->format( 'Y-m-d H:i:s' ), $last_month_end->format( 'Y-m-d H:i:s' ) );

				case 'last-quarter':
					// Last quarter: from the first to the last day of the previous quarter.
					$current_month = (int) $today->format( 'n' );

					// Calculate the first month of the previous quarter.
					$last_quarter_start_month = 3 * ( floor( ( $current_month - 1 ) / 3 ) ) - 2;
					if ( $last_quarter_start_month <= 0 ) {
						// If the calculated month is 0 or negative, it means we are in Q1, so the last quarter is Q4 of the previous year.
						$last_quarter_start_month += 12;
						$start_last_quarter = ( clone $today )->setDate( $today->format( 'Y' ) - 1, $last_quarter_start_month, 1 )->setTime( 0, 0, 0 );
					} else {
						$start_last_quarter = ( clone $today )->setDate( $today->format( 'Y' ), $last_quarter_start_month, 1 )->setTime( 0, 0, 0 );
					}

					// Calculate the end of the last quarter.
					$end_last_quarter = clone $start_last_quarter;
					$end_last_quarter->modify( '+2 months' )->modify( 'last day of this month' )->setTime( 23, 59, 59 );

					return array( $start_last_quarter->format( 'Y-m-d H:i:s' ), $end_last_quarter->format( 'Y-m-d H:i:s' ) );

				case 'last-year':
					// Calculate last year's start and end date.
					$start_last_year = clone $today;
					$start_last_year->setDate( $today->format( 'Y' ) - 1, 1, 1 )->setTime( 0, 0, 0 );
					$end_last_year = clone $start_last_year;
					$end_last_year->setDate( $today->format( 'Y' ) - 1, 12, 31 )->setTime( 23, 59, 59 );
					return array( $start_last_year->format( 'Y-m-d H:i:s' ), $end_last_year->format( 'Y-m-d H:i:s' ) );
			}
		}

		/**
		 * Generate random colors.
		 *
		 * @return string
		 */
		public static function generate_random_color() {
			$min_luminance = 0.7; // Adjust this value based on your preference.

			do {
					$color = wp_rand( 0x000000, 0xFFFFFF );
					$red = ( $color >> 16 ) & 0xFF;
					$green = ( $color >> 8 ) & 0xFF;
					$blue = $color & 0xFF;

					// Calculate luminance (brightness).
					$luminance = ( 0.299 * $red + 0.587 * $green + 0.114 * $blue ) / 255;

			} while ( $luminance < $min_luminance );

			return '#' . dechex( $color );
		}

		/**
		 * Get ticket url depending on view using ticket id.
		 *
		 * @param int                                  $ticket_id - ticket id.
		 * @param string                               $view - view - frontend/backend.
		 * @param WPSC_Ticket|WPSC_Archive_Ticket|null $ticket - optional already loaded ticket object.
		 *        When supplied (and its id matches $ticket_id) it is used as is, which saves the
		 *        database query otherwise needed to detect archived tickets and read the auth code.
		 * @return string
		 */
		public static function get_ticket_url( $ticket_id, $view, $ticket = null ) {

			$ticket_id = absint( $ticket_id );
			$view      = (int) $view;
			$url       = '';

			if ( ! $ticket_id ) {
				return $url;
			}

			$page_settings = get_option( 'wpsc-gs-page-settings', array() );

			// Detect ticket type.
			$is_archive = false;
			$is_known   = ( $ticket instanceof WPSC_Ticket || $ticket instanceof WPSC_Archive_Ticket )
				&& absint( $ticket->id ) === $ticket_id;

			if ( $is_known ) {
				$is_archive = $ticket instanceof WPSC_Archive_Ticket;
			} else {
				$ticket = new WPSC_Ticket( $ticket_id );
				if ( ! $ticket->id ) {
					$ticket = new WPSC_Archive_Ticket( $ticket_id );
					if ( ! $ticket->id ) {
						return $url;
					}
					$is_archive = true;
				}
			}

			$type = $is_archive
				? 'wpsc-archive-tickets&section=archive-ticket-list'
				: 'wpsc-tickets&section=ticket-list';

			$admin_url = admin_url( 'admin.php?page=' . $type . '&id=' . $ticket_id );

			// Backend view always wins.
			if ( $view === 0 || $is_archive ) {
				return apply_filters( 'wpsc_get_ticket_url_by_view', $admin_url, $ticket_id, $view );
			}

			// Frontend view (normal tickets only).
			if ( $view === 1 ) {

				$ticket_url_page = $page_settings['ticket-url-page'] ?? '';
				$support_page    = absint( $page_settings['support-page'] ?? 0 );
				$open_page       = absint( $page_settings['open-ticket-page'] ?? 0 );

				if ( $ticket_url_page === 'support-page' && $support_page ) {

					$url = add_query_arg(
						array(
							'wpsc-section' => 'ticket-list',
							'ticket-id'    => $ticket_id,
						),
						get_permalink( $support_page )
					);

				} elseif ( $ticket_url_page === 'open-ticket-page' && $open_page && $ticket->auth_code ) {

					$url = add_query_arg(
						array(
							'ticket-id' => $ticket_id,
							'auth-code' => $ticket->auth_code,
						),
						get_permalink( $open_page )
					);
				}
			}

			if ( ! $url ) {
				$url = $admin_url;
			}

			return apply_filters( 'wpsc_get_ticket_url_by_view', $url, $ticket_id, $view );
		}

		/**
		 * Get unique, non-empty closed statuses from merged settings.
		 *
		 * Merges advanced and general settings, filters out empty values,
		 * ensures uniqueness, and returns an indexed array.
		 *
		 * @return array Unique, non-empty closed statuses.
		 */
		public static function get_closed_statuses() {

			$tl_ms_advance_settings = get_option( 'wpsc-tl-ms-advanced' );
			$general_settings = get_option( 'wpsc-gs-general' );

			// Merge, filter non-empty, get unique values, and convert all to string.
			$closed_statuses = array_unique(
				array_filter(
					array_merge(
						$tl_ms_advance_settings['closed-ticket-statuses'],
						(array) $general_settings['close-ticket-status']
					),
					function ( $statuses ) {
						return ! empty( $statuses );
					}
				)
			);
			return array_map( 'strval', $closed_statuses ); // Ensure indexed array.
		}

		/**
		 * Check whether any SupportCandy addon is active.
		 *
		 * @return bool
		 */
		public static function is_paid_customer() {

			$cache_key = 'wpsc_is_paid_customer';
			$cached_status = get_option( $cache_key, null );

			if ( null !== $cached_status ) {
				return (bool) $cached_status;
			}

			return self::update_paid_customer_status_option();
		}

		/**
		 * Update the paid customer status option based on active addons.
		 *
		 * @param string $plugin - Optional plugin path to exclude from check (used during activation/deactivation).
		 * @return bool Updated paid customer status.
		 */
		public static function update_paid_customer_status_option( $plugin = '' ) {
			$cache_key = 'wpsc_is_paid_customer';

			$addon_plugins = array(
				'wpsc-agentgroup/wpsc-agentgroup.php',
				'wpsc-assign-agent-rules/wpsc-assign-agent-rules.php',
				'wpsc-automatic-close-ticket/wpsc-automatic-close-ticket.php',
				'wpsc-canned-reply/wpsc-canned-reply.php',
				'wpsc-edd/wpsc-edd.php',
				'wpsc-email-marketing-tools/wpsc-email-marketing-tools-integration.php',
				'wpsc-email-piping/wpsc-email-piping.php',
				'wpsc-export-ticket/wpsc-export-ticket.php',
				'wpsc-gravity-forms/wpsc-gravity-form-integration.php',
				'wpsc-lms/wpsc-lms.php',
				'wpsc-pressapps-knowledge-base/wpsc-pressapps-knowledge-base.php',
				'wpsc-print-ticket/wpsc-print-ticket.php',
				'wpsc-private-credentials/wpsc_private_credentials.php',
				'wpsc-productivity-suite/wpsc-productivity-suite.php',
				'wpsc-reports/wpsc-reports.php',
				'wpsc-satisfaction-survey/wpsc-satisfaction-survey.php',
				'wpsc-schedule-tickets/wpsc-schedule-tickets.php',
				'wpsc-sla/wpsc-sla.php',
				'wpsc-slack/wpsc-slack.php',
				'wpsc-timer/wpsc-timer.php',
				'wpsc-ultimate-faq/wpsc-ultimate-faq.php',
				'wpsc-usergroup/wpsc-usergroup.php',
				'wpsc-webhooks/wpsc-webhooks.php',
				'wpsc-woocommerce/wpsc-woocommerce.php',
				'wpsc-workflows/wpsc-workflows.php',
			);

			$active_plugins = (array) get_option( 'active_plugins', array() );

			if ( current_filter() === 'deactivated_plugin' && ! empty( $plugin ) ) {
				$active_plugins = array_diff( $active_plugins, array( $plugin ) );
			}

			if ( is_multisite() ) {
				$active_network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
				$active_plugins = array_merge( $active_plugins, array_keys( $active_network_plugins ) );
			}

			$is_paid_customer = ! empty( array_intersect( $addon_plugins, $active_plugins ) );
			update_option( $cache_key, $is_paid_customer ? 1 : 0 );
			return (bool) $is_paid_customer;
		}

		/**
		 * Whether SupportCandy front-end scripts/styles should load on the current page,
		 * based on Settings -> General -> Page settings -> Load scripts.
		 *
		 * Modes:
		 * - all-pages: load on every front-end page (default for installs before 'auto' existed).
		 * - custom:    load only on the pages selected in settings.
		 * - auto:      load only on the support / open ticket page or a page whose content
		 *              contains a SupportCandy shortcode (default for new installs).
		 *
		 * Translation aware: if the current page is a WPML or Polylang translation of a
		 * page selected in the 'Custom' list (or of the support / open ticket page in
		 * 'auto' mode), scripts still load - the settings screen can only ever store the
		 * ID of the page in the language active while saving.
		 *
		 * @return bool
		 */
		public static function is_load_scripts_page() {

			$page_settings = get_option( 'wpsc-gs-page-settings' );
			$mode          = isset( $page_settings['load-scripts'] ) ? $page_settings['load-scripts'] : 'all-pages';

			$load = true;

			if ( $mode === 'custom' ) {

				$current_id = get_the_id();
				$pages      = isset( $page_settings['load-script-pages'] ) ? (array) $page_settings['load-script-pages'] : array();

				// Configured SupportCandy pages always load scripts, even if not picked in the list.
				$pages = array_merge( $pages, self::get_configured_page_ids( $page_settings ) );

				$load = $current_id && self::page_id_in_pages_or_translations( $current_id, $pages );

			} elseif ( $mode === 'auto' ) {

				$load = self::is_auto_load_scripts_page( $page_settings );
			}

			/**
			 * Filters whether SupportCandy front-end scripts and styles load on the current page.
			 *
			 * Use this to force loading where SupportCandy cannot detect its shortcode, e.g. when
			 * a shortcode is placed in a widget, a page-builder template or a theme file:
			 *
			 *     add_filter( 'wpsc_load_frontend_scripts', function ( $load ) {
			 *         return $load || is_page( 'help-center' );
			 *     } );
			 *
			 * @param bool   $load          Whether to load the scripts.
			 * @param array  $page_settings Page settings option (wpsc-gs-page-settings).
			 * @param string $mode          Load scripts mode: 'all-pages', 'custom' or 'auto'.
			 */
			return (bool) apply_filters( 'wpsc_load_frontend_scripts', $load, $page_settings, $mode );
		}

		/**
		 * Decide whether to load scripts in 'auto' mode. The result is cached per request
		 * because is_load_scripts_page() is called several times (head and footer).
		 *
		 * Uses the queried object rather than the global post so that secondary loops
		 * (related posts, widgets) cannot change the answer between head and footer.
		 *
		 * @param array $page_settings page settings option.
		 * @return bool
		 */
		private static function is_auto_load_scripts_page( $page_settings ) {

			static $cache = array();

			if ( ! is_singular() ) {
				return false;
			}

			$current_id = get_queried_object_id();
			if ( ! $current_id ) {
				return false;
			}

			if ( isset( $cache[ $current_id ] ) ) {
				return $cache[ $current_id ];
			}

			$load = false;

			// Configured SupportCandy pages (or their translations).
			$pages = self::get_configured_page_ids( $page_settings );
			if ( $pages && self::page_id_in_pages_or_translations( $current_id, $pages ) ) {
				$load = true;
			}

			// Any SupportCandy shortcode or block in the post content.
			if ( ! $load ) {
				$post = get_post( $current_id );
				if ( $post && self::content_has_supportcandy( $post->post_content ) ) {
					$load = true;
				}
			}

			$cache[ $current_id ] = $load;
			return $load;
		}

		/**
		 * IDs of the pages configured in page settings: support, ticket lookup, and the
		 * new ticket / ticket url pages when they point to a page.
		 *
		 * @param array $page_settings page settings option.
		 * @return array
		 */
		public static function get_configured_page_ids( $page_settings ) {

			$ids = array(
				isset( $page_settings['support-page'] ) ? intval( $page_settings['support-page'] ) : 0,
				isset( $page_settings['open-ticket-page'] ) ? intval( $page_settings['open-ticket-page'] ) : 0,
			);

			// Ticket url page is a pointer ('support-page' / 'open-ticket-page') to one of the above.
			// New ticket page is either the support page ('default') or an external url.
			if ( isset( $page_settings['new-ticket-page'] ) && $page_settings['new-ticket-page'] === 'custom' && ! empty( $page_settings['new-ticket-url'] ) ) {
				$id = url_to_postid( $page_settings['new-ticket-url'] );
				if ( $id ) {
					$ids[] = $id;
				}
			}

			return array_values( array_unique( array_filter( $ids ) ) );
		}

		/**
		 * Whether given post content contains a SupportCandy shortcode or block.
		 *
		 * @param string $content post content.
		 * @return bool
		 */
		public static function content_has_supportcandy( $content ) {

			if ( ! $content ) {
				return false;
			}

			foreach ( self::get_shortcodes() as $shortcode ) {
				if ( has_shortcode( $content, $shortcode ) ) {
					return true;
				}
			}

			foreach ( WPSC_Blocks::get_block_names() as $block ) {
				if ( has_block( $block, $content ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * SupportCandy front-end shortcodes. Used by 'auto' load scripts mode.
		 *
		 * @return array
		 */
		public static function get_shortcodes() {

			return apply_filters(
				'wpsc_frontend_shortcodes',
				array(
					'supportcandy',
					'wpsc_create_ticket',
					'wpsc_open_ticket',
					'wpsc_my_profile',
					'wpsc_agent_profile',
					'wpsc_unresolved_ticket_count',
				)
			);
		}

		/**
		 * Print copy-to-clipboard icon button for a read-only value
		 *
		 * @param string $value - value to copy.
		 * @return void
		 */
		public static function copy_button( $value ) {
			?>
			<button
				type="button"
				class="wpsc-copy-btn"
				data-copy="<?php echo esc_attr( $value ); ?>"
				data-copied="<?php esc_attr_e( 'Copied!', 'supportcandy' ); ?>"
				title="<?php esc_attr_e( 'Copy', 'supportcandy' ); ?>"
				aria-label="<?php esc_attr_e( 'Copy', 'supportcandy' ); ?>"
				onclick="wpsc_copy_value(this);">
				<span class="wpsc-copy-icon"><?php WPSC_Icons::get( 'copy' ); ?></span>
				<span class="wpsc-copied-icon"><?php WPSC_Icons::get( 'check' ); ?></span>
			</button>
			<?php
		}

		/**
		 * Check if given post id matches (directly or via translation) any of the given page ids.
		 *
		 * @param int   $current_id current post id.
		 * @param array $page_ids   selected page ids from settings.
		 * @return bool
		 */
		public static function page_id_in_pages_or_translations( $current_id, $page_ids ) {

			if ( in_array( $current_id, $page_ids ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict
				return true;
			}

			foreach ( $page_ids as $page_id ) {

				// WPML.
				if ( has_filter( 'wpml_object_id' ) ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook belongs to WPML's public API and is invoked on purpose; its name is fixed by WPML.
					$translated_id = apply_filters( 'wpml_object_id', $page_id, 'page', false );
					if ( $translated_id && (int) $translated_id === (int) $current_id ) {
						return true;
					}
				}

				// Polylang.
				if ( function_exists( 'pll_get_post_translations' ) ) {
					$translations = pll_get_post_translations( $page_id );
					if ( in_array( $current_id, $translations ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Get current active language code, if a multilingual plugin is active.
		 *
		 * @return string|null
		 */
		public static function get_current_language_code() {

			if ( has_filter( 'wpml_current_language' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook belongs to WPML's public API and is invoked on purpose; its name is fixed by WPML.
				$lang = apply_filters( 'wpml_current_language', null );
				return $lang ? $lang : null;
			}

			if ( function_exists( 'pll_current_language' ) ) {
				$lang = pll_current_language();
				return $lang ? $lang : null;
			}

			return null;
		}

		/**
		 * Print documentation button for setting header or tab container.
		 * In tab container, href is updated on tab click from the tab button's data-docs attribute.
		 *
		 * @param string $url - documentation url.
		 * @return void
		 */
		public static function docs_button( $url = '' ) {
			?>
			<a class="wpsc-docs-btn" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer" <?php echo $url ? '' : 'style="display:none;"'; ?>>
				<?php WPSC_Icons::get( 'info-circle' ); ?>
				<span><?php esc_attr_e( 'Docs', 'supportcandy' ); ?></span>
			</a>
			<?php
		}
	}
endif;

WPSC_Functions::init();
