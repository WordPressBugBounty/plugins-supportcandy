<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_REST_Threads' ) ) :

	/**
	 * Thread by id: get, edit, soft delete and edit history. Same rules as the ticket screen.
	 */
	final class WPSC_REST_Threads {

		/**
		 * Ticket loaded by the permission check.
		 *
		 * @var WPSC_Ticket
		 */
		private static $ticket;

		/**
		 * Thread loaded by the permission check.
		 *
		 * @var WPSC_Thread
		 */
		private static $thread;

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

			// get, edit and delete a thread.
			register_rest_route(
				'supportcandy/v2',
				'/tickets/(?P<id>\d+)/threads/(?P<thread_id>\d+)',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( __CLASS__, 'get_thread' ),
						'permission_callback' => fn( $request ) => self::authorize( $request, 'read' ),
					),
					array(
						'methods'             => WP_REST_Server::EDITABLE,
						'callback'            => array( __CLASS__, 'edit_thread' ),
						'permission_callback' => fn( $request ) => self::authorize( $request, 'eth' ),
					),
					array(
						'methods'             => WP_REST_Server::DELETABLE,
						'callback'            => array( __CLASS__, 'delete_thread' ),
						'permission_callback' => fn( $request ) => self::authorize( $request, 'dth' ),
					),
				)
			);

			// thread edit history.
			register_rest_route(
				'supportcandy/v2',
				'/tickets/(?P<id>\d+)/threads/(?P<thread_id>\d+)/history',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_history' ),
					'args'                => array(
						'order' => array(
							'default'           => 'DESC',
							'validate_callback' => function ( $param, $request, $key ) {
								return is_string( $param ) && in_array( strtoupper( $param ), array( 'ASC', 'DESC' ), true );
							},
							'sanitize_callback' => function ( $param, $request, $key ) {
								return strtoupper( $param );
							},
						),
					),
					'permission_callback' => fn( $request ) => self::authorize( $request, 'vl' ),
				)
			);
		}

		/**
		 * Same body for every denial so that ticket and thread ids cannot be probed.
		 *
		 * @return WP_Error
		 */
		private static function denied() {

			return new WP_Error( 'unauthorized', 'You are not authorized!', array( 'status' => 403 ) );
		}

		/**
		 * Authorize the request. Keeps the loaded ticket and thread for the handler.
		 *
		 * @param WP_REST_Request $request - request object.
		 * @param string          $ability - read, eth, dth or vl.
		 * @return bool|WP_Error
		 */
		private static function authorize( $request, $ability ) {

			self::$ticket = null;
			self::$thread = null;

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
			}

			$current_user = WPSC_Current_User::$current_user;

			// (a) ticket exists.
			$ticket = new WPSC_Ticket( (int) $request->get_param( 'id' ) );
			if ( ! $ticket->id ) {
				return self::denied();
			}
			WPSC_Individual_Ticket::$ticket = $ticket;

			// (b) ticket is active.
			if ( ! $ticket->is_active ) {
				return self::denied();
			}

			// (c) agent with view, or the ticket's customer (read only).
			$is_agent    = $current_user->is_agent && WPSC_Individual_Ticket::has_ticket_cap( 'view' );
			$is_customer = ! $is_agent && WPSC_Individual_Ticket::is_customer();
			if ( ! $is_agent && ! ( $is_customer && 'read' === $ability ) ) {
				return self::denied();
			}

			// (d) thread exists and belongs to this ticket.
			$thread = new WPSC_Thread( (int) $request->get_param( 'thread_id' ) );
			if ( ! $thread->id || ! $thread->ticket || (int) $thread->ticket->id !== (int) $ticket->id ) {
				return self::denied();
			}

			// (e) visibility by type and state.
			if ( ! in_array( $thread->type, array( 'report', 'reply', 'note', 'log' ), true ) ) {
				return self::denied();
			}
			if ( 'note' === $thread->type && ! ( $is_agent && WPSC_Individual_Ticket::has_ticket_cap( 'pn' ) ) ) {
				return self::denied();
			}
			if ( 'log' === $thread->type && ! ( $is_agent && WPSC_Individual_Ticket::has_ticket_cap( 'vl' ) ) ) {
				return self::denied();
			}
			if ( ! $thread->is_active && ! ( $is_agent && WPSC_Individual_Ticket::has_ticket_cap( 'vl' ) ) ) {
				return self::denied();
			}

			// (f) capability per ability.
			if ( 'read' !== $ability && ! WPSC_Individual_Ticket::has_ticket_cap( $ability ) ) {
				return self::denied();
			}
			if ( in_array( $ability, array( 'eth', 'dth' ), true ) && WPSC_Ticket_Restrictions_Manager::is_restricted( $ticket ) ) {
				return self::denied();
			}

			self::$ticket = $ticket;
			self::$thread = $thread;
			return true;
		}

		/**
		 * Response item of a thread: the list item shape plus is_active.
		 *
		 * @param WPSC_Thread $thread - thread object.
		 * @return array
		 */
		private static function format_thread( $thread ) {

			global $wpdb;

			// raw row, exactly what the list route works with (to_array() would turn a null seen into an empty string).
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}psmsc_threads WHERE id = %d", $thread->id ), ARRAY_A );

			$item = WPSC_REST_Individual_Ticket::modify_thread_response(
				array( 'results' => array( $row ) ),
				self::$ticket,
				WPSC_Current_User::$current_user
			)['results'][0];

			$item['is_active'] = (bool) $thread->is_active;
			return $item;
		}

		/**
		 * Single thread
		 *
		 * @return WP_REST_Response
		 */
		public static function get_thread() {

			return new WP_REST_Response( self::format_thread( self::$thread ), 200 );
		}

		/**
		 * Edit thread body and attachments
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_Error|WP_REST_Response
		 */
		public static function edit_thread( $request ) {

			$ticket       = self::$ticket;
			$thread       = self::$thread;
			$current_user = WPSC_Current_User::$current_user;

			if ( 'log' === $thread->type ) {
				return new WP_Error( 'invalid_thread_type', 'Log threads cannot be edited!', array( 'status' => 400 ) );
			}
			if ( ! $thread->is_active ) {
				return new WP_Error( 'invalid_thread_state', 'Thread is deleted!', array( 'status' => 400 ) );
			}

			// body is validated after authorization.
			$body = $request->get_param( 'body' );
			if ( ! is_string( $body ) || '' === trim( $body ) ) {
				return new WP_Error( 'invalid_value', 'Body cannot be empty!', array( 'status' => 400 ) );
			}

			// same sanitization as add-thread.
			$is_html     = wp_strip_all_tags( $body ) !== $body;
			$new_content = $is_html ? wp_kses_post( $body ) : str_replace( PHP_EOL, '<br />', $body );

			$prev_content     = $thread->body;
			$prev_attachments = array_map( fn( $attachment ) => (int) $attachment->id, $thread->attachments );

			// attachments (replace semantics, absent = unchanged).
			$new_attachments = array();
			$new_ids         = $prev_attachments;
			$attachments_raw = $request->get_param( 'attachments' );
			if ( null !== $attachments_raw ) {

				if ( ! is_string( $attachments_raw ) && ! is_int( $attachments_raw ) ) {
					return new WP_Error( 'invalid_value', 'Invalid attachments!', array( 'status' => 400 ) );
				}

				$new_ids = array();
				foreach ( array_unique( array_filter( array_map( 'intval', explode( ',', sanitize_text_field( (string) $attachments_raw ) ) ) ) ) as $id ) {

					$attachment = new WPSC_Attachment( $id );
					if (
						! $attachment->id ||
						( $attachment->ticket_id && (int) $attachment->ticket_id !== (int) $ticket->id ) ||
						( $attachment->source_id && (int) $attachment->source_id !== (int) $thread->id )
					) {
						continue;
					}

					// already part of this ticket, otherwise only the uploader may bind a not-yet-bound attachment.
					if ( ! $attachment->ticket_id && ! WPSC_Attachment::can_claim( $attachment ) ) {
						continue;
					}

					$new_ids[] = $id;
				}
			}

			$content_changed     = $prev_content != $new_content; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
			$attachments_changed = (bool) ( array_diff( $prev_attachments, $new_ids ) || array_diff( $new_ids, $prev_attachments ) );

			// nothing changed: write nothing.
			if ( ! $content_changed && ! $attachments_changed ) {
				return new WP_REST_Response( self::format_thread( $thread ), 200 );
			}

			if ( $attachments_changed ) {
				foreach ( $new_ids as $id ) {
					$attachment            = new WPSC_Attachment( $id );
					$attachment->is_active = 1;
					$attachment->ticket_id = $ticket->id;
					$attachment->source    = $thread->type;
					$attachment->source_id = $thread->id;
					$attachment->save();
					$new_attachments[] = $attachment;
				}
				$thread->attachments = $new_attachments;
			}
			if ( $content_changed ) {
				$thread->body = $new_content;
			}

			// log in the same format as the ticket screen, so that its "View change" modal can render it.
			WPSC_Log::insert(
				array(
					'type'         => 'thread',
					'ref_id'       => $thread->id,
					'modified_by'  => $current_user->customer->id,
					'body'         => wp_json_encode(
						array(
							'type' => 'modify',
							'prev' => array(
								'content'     => str_replace( PHP_EOL, '', $prev_content ),
								'attachments' => $prev_attachments,
							),
							'new'  => array(
								'content'     => str_replace( PHP_EOL, '', $new_content ),
								'attachments' => $new_ids,
							),
						)
					),
					'date_created' => ( new DateTime() )->format( 'Y-m-d H:i:s' ),
				)
			);
			$thread->save();

			return new WP_REST_Response( self::format_thread( $thread ), 200 );
		}

		/**
		 * Soft delete a thread
		 *
		 * @return WP_Error|WP_REST_Response
		 */
		public static function delete_thread() {

			$thread       = self::$thread;
			$current_user = WPSC_Current_User::$current_user;

			if ( 'log' === $thread->type ) {
				return new WP_Error( 'invalid_thread_type', 'Log threads cannot be deleted!', array( 'status' => 400 ) );
			}
			if ( ! $thread->is_active ) {
				return new WP_Error( 'invalid_thread_state', 'Thread is already deleted!', array( 'status' => 400 ) );
			}

			$thread->is_active = 0;
			$thread->save();

			WPSC_Log::insert(
				array(
					'type'         => 'thread',
					'ref_id'       => $thread->id,
					'modified_by'  => $current_user->customer->id,
					'body'         => wp_json_encode( array( 'type' => 'delete' ) ),
					'date_created' => ( new DateTime() )->format( 'Y-m-d H:i:s' ),
				)
			);

			return new WP_REST_Response(
				array(
					'id'      => (int) $thread->id,
					'deleted' => true,
				),
				200
			);
		}

		/**
		 * Thread history (modify, delete and restore entries)
		 *
		 * @param WP_REST_Request $request - request object.
		 * @return WP_REST_Response
		 */
		public static function get_history( $request ) {

			$logs = WPSC_Log::find(
				array(
					'meta_query' => array(
						'relation' => 'AND',
						array(
							'slug'    => 'type',
							'compare' => '=',
							'val'     => 'thread',
						),
						array(
							'slug'    => 'ref_id',
							'compare' => '=',
							'val'     => self::$thread->id,
						),
					),
					'orderby'    => 'date_created',
					'order'      => $request->get_param( 'order' ),
				),
				false
			);

			// entries written within the same second share a date: break ties by id so the order is stable.
			$direction = $request->get_param( 'order' );
			usort(
				$logs['results'],
				function ( $a, $b ) use ( $direction ) {
					$cmp = strcmp( $a['date_created'], $b['date_created'] );
					if ( 0 === $cmp ) {
						$cmp = (int) $a['id'] <=> (int) $b['id'];
					}
					return 'ASC' === $direction ? $cmp : -$cmp;
				}
			);

			$results = array();
			foreach ( $logs['results'] as $log ) {

				$body = json_decode( $log['body'], true );
				if ( ! is_array( $body ) || ! isset( $body['type'] ) || ! in_array( $body['type'], array( 'modify', 'delete', 'restore' ), true ) ) {
					continue;
				}

				$item = array(
					'id'           => (int) $log['id'],
					'type'         => $body['type'],
					'modified_by'  => (int) $log['modified_by'],
					'date_created' => $log['date_created'],
				);
				if ( 'modify' === $body['type'] ) {
					$item['prev'] = isset( $body['prev'] ) ? $body['prev'] : null;
					$item['new']  = isset( $body['new'] ) ? $body['new'] : null;
				}
				$results[] = $item;
			}

			return new WP_REST_Response(
				array(
					'total_items' => count( $results ),
					'results'     => $results,
				),
				200
			);
		}
	}

	WPSC_REST_Threads::init();
endif;
