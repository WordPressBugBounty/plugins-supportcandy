<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly!
}

if ( ! class_exists( 'WPSC_ACB_Read_Current_Page' ) ) :

	/**
	 * Lets the assistant read the rest of a long page the customer is viewing.
	 *
	 * The "Current Page" prompt block only carries the first
	 * WPSC_ACB_Chats::PAGE_SUMMARY_CHARS characters of a page. When the page is
	 * longer, this tool is registered for that turn (and only then, so the
	 * tool definition costs no tokens on any other turn) and returns the
	 * passages that best match the customer's question, capped at
	 * MAX_RESULT_CHARS so one call stays cheap. The page is never taken from the
	 * model's arguments - it is the post validated by WPSC_ACB_Chats.
	 */
	final class WPSC_ACB_Read_Current_Page {

		/**
		 * Maximum characters returned to the model per call.
		 */
		const MAX_RESULT_CHARS = 3000;

		/**
		 * Approximate passage size in characters.
		 */
		const PASSAGE_CHARS = 350;

		/**
		 * Common English function and question words that say nothing about which passage answers a question.
		 * Other languages are covered by the "appears in at most half of the passages" rule instead.
		 */
		const STOP_WORDS = array( 'the', 'and', 'for', 'are', 'was', 'how', 'can', 'you', 'our', 'has', 'have', 'does', 'did', 'what', 'when', 'where', 'which', 'who', 'why', 'with', 'from', 'that', 'this', 'will', 'would', 'could', 'should', 'your', 'about', 'there', 'their', 'tell', 'much', 'many', 'please', 'any', 'not', 'but', 'all', 'its', 'his', 'her', 'they', 'them', 'get', 'got', 'use', 'out', 'per', 'via', 'too', 'into', 'than', 'then', 'some', 'been', 'being', 'were', 'also', 'here', 'more', 'most', 'other', 'only', 'over', 'such', 'very', 'know', 'want', 'need', 'give', 'show', 'find' );

		/**
		 * Initialize the tool.
		 */
		public static function init() {

			add_filter( 'wpsc_acb_tool_registry', array( __CLASS__, 'register_tool' ) );
		}

		/**
		 * Register the tool, only while the current page's text was cut short.
		 *
		 * @param array $registry Current tool registry.
		 * @return array
		 */
		public static function register_tool( $registry ) {

			if ( ! class_exists( 'WPSC_ACB_Chats' ) || WPSC_ACB_Chats::$truncated_page_id <= 0 ) {
				return $registry;
			}

			$registry['read_current_page'] = array(
				'name'        => 'read_current_page',
				'description' => 'Read more text from the page the customer is viewing, when the answer is not in the Current Page details. Pass the customer\'s question as query.',
				'parameters'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'query' => array(
							'type'        => 'string',
							'description' => 'The customer\'s question or the key words to look for.',
						),
					),
					'required'             => array( 'query' ),
					'additionalProperties' => false,
				),
				'handler'     => 'execute_tool_read_current_page',
				'class'       => __CLASS__,
			);

			return $registry;
		}

		/**
		 * Return the page passages most relevant to the query.
		 *
		 * @param array  $args         Tool arguments.
		 * @param string $session_uuid Session UUID (unused).
		 * @return array
		 */
		public static function execute_tool_read_current_page( $args, $session_uuid ) {

			$post = WPSC_ACB_Chats::$truncated_page_id > 0 ? get_post( WPSC_ACB_Chats::$truncated_page_id ) : null;
			if ( ! $post ) {
				return array(
					'success' => false,
					'error'   => 'page_unavailable',
				);
			}

			$query = mb_substr( sanitize_text_field( (string) ( $args['query'] ?? '' ) ), 0, 300 );
			$text = WPSC_ACB_Chats::get_page_plain_text( $post );

			if ( mb_strlen( $text ) <= self::MAX_RESULT_CHARS ) {
				return array(
					'success' => true,
					'found'   => true,
					'text'    => $text,
				);
			}

			$matched = self::find_passages( $text, $query, self::MAX_RESULT_CHARS );

			// No passage shares a word with the query (e.g. a paraphrase): hand back the text that follows what the prompt already showed.
			if ( '' === $matched ) {
				return array(
					'success' => true,
					'found'   => false,
					'text'    => mb_substr( $text, WPSC_ACB_Chats::PAGE_SUMMARY_CHARS, self::MAX_RESULT_CHARS ),
					'note'    => 'No passage matched the query; this is the page text after the part already shown.',
				);
			}

			return array(
				'success' => true,
				'found'   => true,
				'text'    => $matched,
			);
		}

		/**
		 * The passages of a text that best match a query, in page order, or '' when nothing matches.
		 * Only passages scoring close to the best one are kept, so weak matches on common words never pad
		 * the result, and the top passage must contain at least one distinctive query word (one that
		 * appears in at most half of the passages).
		 *
		 * @param string $text      Plain text.
		 * @param string $query     Query text.
		 * @param int    $max_chars Maximum characters returned.
		 * @return string
		 */
		public static function find_passages( $text, $query, $max_chars ) {

			$passages = self::split_passages( $text );
			if ( empty( $passages ) ) {
				return '';
			}

			list( $scores, $distinctive ) = self::score_passages( $passages, $query );
			$best = max( $scores );
			if ( $best <= 0 || max( $distinctive ) < 1 ) {
				return '';
			}

			arsort( $scores );
			$threshold = $best * 0.5;
			$picked = array();
			$length = 0;
			foreach ( array_keys( $scores ) as $index ) {
				if ( $scores[ $index ] < $threshold || $length + mb_strlen( $passages[ $index ] ) > $max_chars ) {
					continue;
				}
				$picked[] = $index;
				$length += mb_strlen( $passages[ $index ] ) + 5;
			}
			sort( $picked );

			return implode( ' ... ', array_map( fn( $i ) => $passages[ $i ], $picked ) );
		}

		/**
		 * Split text into passages of roughly PASSAGE_CHARS, on sentence ends where possible.
		 *
		 * @param string $text Plain text.
		 * @return string[]
		 */
		private static function split_passages( $text ) {

			$sentences = preg_split( '/(?<=[.!?。！？])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
			$passages = array();
			$current = '';
			foreach ( $sentences as $sentence ) {
				if ( '' !== $current && mb_strlen( $current ) + mb_strlen( $sentence ) > self::PASSAGE_CHARS ) {
					$passages[] = $current;
					$current = '';
				}
				$current .= ( '' === $current ? '' : ' ' ) . $sentence;
			}
			if ( '' !== $current ) {
				$passages[] = $current;
			}

			return $passages;
		}

		/**
		 * Score each passage by the query words (or their stems) it contains, rarer words counting more.
		 *
		 * @param string[] $passages Passages.
		 * @param string   $query    Query text.
		 * @return array{0: float[], 1: int[]} Scores, and the number of distinctive query words matched, per passage (keyed like $passages).
		 */
		private static function score_passages( $passages, $query ) {

			preg_match_all( '/[\p{L}\p{N}]{3,}/u', mb_strtolower( $query ), $matches );
			$matches[0] = array_diff( $matches[0], self::STOP_WORDS );
			$lower = array_map( 'mb_strtolower', $passages );
			$count = count( $passages );
			$scores = array_fill( 0, $count, 0.0 );
			$distinctive = array_fill( 0, $count, 0 );
			$terms = array_unique( $matches[0] );

			foreach ( $terms as $term ) {

				// Light stemming: "founded"/"founding" both match "found".
				$stem = mb_strlen( $term ) > 5 ? mb_substr( $term, 0, mb_strlen( $term ) - 2 ) : $term;
				$hits = array();
				foreach ( $lower as $index => $passage ) {
					if ( false !== mb_strpos( $passage, $stem ) ) {
						$hits[] = $index;
					}
				}
				if ( empty( $hits ) ) {
					continue;
				}
				$weight = log( 1 + $count / count( $hits ) );
				$is_distinctive = 1 === $count || count( $hits ) / $count <= 0.5;
				foreach ( $hits as $index ) {
					$scores[ $index ] += $weight;
					if ( $is_distinctive ) {
						++$distinctive[ $index ];
					}
				}
			}

			return array( $scores, $distinctive );
		}
	}

endif;
WPSC_ACB_Read_Current_Page::init();
