<?php
/**
 * QA engine: runs PHP checks, merges AI reviews, classifies and persists.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Static evaluation service.
 */
final class Engine {

	/**
	 * Slow evaluation threshold in seconds.
	 */
	private const SLOW_SECONDS = 8.0;

	/**
	 * Check classes in fixed order (SPEC §22).
	 *
	 * @return string[]
	 */
	private static function check_classes(): array {
		return array(
			Checks\Title_Check::class,
			Checks\Meta_Check::class,
			Checks\Structure_Check::class,
			Checks\Content_Check::class,
			Checks\Word_Count_Check::class,
			Checks\Link_Check::class,
			Checks\Duplicate_Check::class,
			Checks\Business_Check::class,
			Checks\Technical_Check::class,
			Checks\Aeo_Check::class,
			Checks\Cta_Check::class,
		);
	}

	/**
	 * Evaluate a stored post.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $opts    Engine options (+ overrides).
	 * @return Report|\WP_Error
	 */
	public static function evaluate_post( int $post_id, array $opts = array() ) {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'ntqa_not_found', __( 'Không tìm thấy bài viết.', 'nguyentu-seo-qa-gate' ), array( 'status' => 404 ) );
		}
		try {
			$overrides = isset( $opts['overrides'] ) && is_array( $opts['overrides'] ) ? $opts['overrides'] : array();
			$subject   = Subject::from_post( $post, $overrides );
			$legacy    = Legacy::is_legacy( $post );

			$opts['legacy'] = $legacy;
			if ( $legacy ) {
				$opts['mode'] = 'advisory';
			}
			unset( $opts['overrides'] );
			return self::evaluate( $subject, $opts );
		} catch ( \Throwable $e ) {
			Log::add( 'internal_error', 'evaluate_post: ' . $e->getMessage(), array(), $post_id );
			return new \WP_Error( 'ntqa_internal', __( 'Lỗi nội bộ khi kiểm định.', 'nguyentu-seo-qa-gate' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Evaluate a subject.
	 *
	 * @param Subject $s    Subject.
	 * @param array   $opts mode, context, persist, legacy, override, intentional_noindex.
	 * @return Report
	 */
	public static function evaluate( Subject $s, array $opts = array() ): Report {
		$t0 = microtime( true );

		try {
			$settings = Settings::all();
		} catch ( \Throwable $e ) {
			$settings = Settings::defaults();
		}

		$legacy = array_key_exists( 'legacy', $opts ) && null !== $opts['legacy']
			? (bool) $opts['legacy']
			: ( $s->post_id ? Legacy::is_legacy( (int) $s->post_id ) : false );

		$mode = isset( $opts['mode'] ) && is_string( $opts['mode'] ) && '' !== $opts['mode'] ? $opts['mode'] : (string) ( $settings['mode'] ?? 'advisory' );
		$mode = sanitize_key( $mode );
		if ( ! in_array( $mode, array( 'off', 'advisory', 'critical_only', 'strict' ), true ) ) {
			$mode = 'advisory';
		}
		if ( $legacy ) {
			$mode = 'advisory';
		}

		$context_label = isset( $opts['context'] ) && is_string( $opts['context'] ) && '' !== $opts['context'] ? substr( sanitize_key( $opts['context'] ), 0, 30 ) : 'manual';
		$persist       = array_key_exists( 'persist', $opts ) ? (bool) $opts['persist'] : ( null !== $s->post_id );
		$override      = ! empty( $opts['override'] );
		$hash          = $s->content_hash();

		$ctx = Context::build(
			$s,
			array(
				'legacy'              => $legacy,
				'mode'                => $mode,
				'intentional_noindex' => ! empty( $opts['intentional_noindex'] ),
			)
		);

		$doc = null;
		try {
			$doc = Document::from_html( $s->content );
		} catch ( \Throwable $e ) {
			Log::add( 'internal_error', 'Document parse: ' . $e->getMessage(), array(), $s->post_id );
		}

		$criteria_def = Rules::criteria();
		$php_earned   = array();
		$php_eval     = array();
		$issues       = array();
		$conflicts    = array();
		$parts        = array();

		foreach ( self::check_classes() as $class ) {
			$crit = '';
			try {
				$crit = (string) $class::criterion();
			} catch ( \Throwable $e ) {
				$crit = '';
			}
			try {
				if ( null === $doc ) {
					throw new \RuntimeException( 'document unavailable' );
				}
				$check  = new $class();
				$result = $check->run( $s, $doc, $ctx );
				if ( ! $result instanceof Check_Result ) {
					throw new \RuntimeException( 'invalid check result' );
				}
			} catch ( \Throwable $e ) {
				$max               = isset( $criteria_def[ $crit ] ) ? (float) $criteria_def[ $crit ]['php_max'] : 0.0;
				$result            = new Check_Result( $crit, $max );
				$result->evaluated = false;
				$short             = substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
				$result->issue(
					new Issue(
						'CHECK_ERROR',
						'info',
						array(
							'criterion' => $crit,
							'message'   => __( 'Một bước kiểm tra gặp lỗi nội bộ; phần điểm này chưa được đánh giá.', 'nguyentu-seo-qa-gate' ),
							'data'      => array( 'check' => $short ),
						)
					)
				);
				Log::add( 'internal_error', 'check ' . $short . ': ' . $e->getMessage(), array(), $s->post_id );
			}

			$key = '' !== $result->criterion ? $result->criterion : $crit;
			if ( '' !== $key ) {
				$php_earned[ $key ] = ( $php_earned[ $key ] ?? 0.0 ) + $result->points();
				$php_eval[ $key ]   = ( $php_eval[ $key ] ?? true ) && $result->evaluated;
				foreach ( $result->parts as $part => $pv ) {
					$parts[ $key ][ $part ] = $pv;
				}
			}
			foreach ( $result->issues as $issue ) {
				if ( $issue instanceof Issue ) {
					$issues[] = $issue;
				}
			}
			foreach ( $result->conflicts as $cf ) {
				if ( ! is_array( $cf ) ) {
					continue;
				}
				$ck = ( $cf['post_id'] ?? 0 ) . '|' . ( $cf['reason'] ?? '' );
				if ( ! isset( $conflicts[ $ck ] ) ) {
					$conflicts[ $ck ] = $cf;
				}
			}
		}

		// Merge AI reviews (oldest first: later reviews overwrite per part).
		$ai_parts    = Rules::ai_parts();
		$ai_codes    = Rules::ai_critical_codes();
		$code_labels = Rules::critical_codes();
		$ai_scores   = array();
		$ai_crit     = array(); // reviewer => Issue[] (latest review of each reviewer wins).
		$ai_meta     = array();
		try {
			$reviews = Store::reviews_for_hash( $hash );
		} catch ( \Throwable $e ) {
			$reviews = array();
		}
		foreach ( $reviews as $row ) {
			$data     = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
			$reviewer = isset( $row['reviewer'] ) ? (string) $row['reviewer'] : 'ai';
			if ( isset( $data['scores'] ) && is_array( $data['scores'] ) ) {
				foreach ( $data['scores'] as $part => $val ) {
					$part = (string) $part;
					if ( ! isset( $ai_parts[ $part ] ) || ! is_numeric( $val ) ) {
						continue;
					}
					$ai_scores[ $part ] = round( max( 0.0, min( (float) $val, $ai_parts[ $part ] ) ), 2 );
				}
			}
			if ( isset( $data['critical'] ) && is_array( $data['critical'] ) ) {
				$list = array();
				foreach ( $data['critical'] as $c ) {
					if ( ! is_array( $c ) || empty( $c['code'] ) || ! is_scalar( $c['code'] ) ) {
						continue;
					}
					$code = strtoupper( (string) $c['code'] );
					if ( ! in_array( $code, $ai_codes, true ) ) {
						continue;
					}
					$evidence      = isset( $c['evidence'] ) && is_scalar( $c['evidence'] ) ? trim( (string) $c['evidence'] ) : '';
					$list[ $code ] = new Issue(
						$code,
						'critical',
						array(
							'confirmed' => mb_strlen( $evidence, 'UTF-8' ) >= 20,
							'criterion' => '',
							'message'   => $code_labels[ $code ] ?? $code,
							'where'     => 'ai:' . $reviewer,
							'current'   => $evidence,
						)
					);
				}
				$ai_crit[ $reviewer ] = array_values( $list );
			}
			$ai_meta[] = array(
				'reviewer' => $reviewer,
				'created'  => isset( $row['created_gmt'] ) ? (string) $row['created_gmt'] : '',
			);
		}
		foreach ( $ai_crit as $list ) {
			foreach ( $list as $issue ) {
				// Keep criterion empty for AI criticals (Issue keeps '' as given).
				$issues[] = $issue;
			}
		}

		// Totals.
		$criteria      = array();
		$earned        = 0.0;
		$evaluated_max = 0.0;
		$all_php_ok    = true;
		$missing       = array();
		foreach ( $criteria_def as $key => $c ) {
			$php = null;
			if ( $c['php_max'] > 0 ) {
				$pmax = (float) $c['php_max'];
				$ev   = $php_eval[ $key ] ?? false;
				$pe   = $ev ? round( min( max( 0.0, $php_earned[ $key ] ?? 0.0 ), $pmax ), 2 ) : 0.0;
				$php  = array( $pe, $pmax );
				if ( $ev ) {
					$earned        += $pe;
					$evaluated_max += $pmax;
				} else {
					$all_php_ok = false;
				}
			}
			$ai = null;
			if ( $c['ai_max'] > 0 ) {
				if ( isset( $ai_scores[ $key ] ) ) {
					$ai             = array( $ai_scores[ $key ], (float) $c['ai_max'] );
					$earned        += $ai_scores[ $key ];
					$evaluated_max += (float) $c['ai_max'];
				} else {
					$missing[] = $key;
				}
			}
			$criteria[ $key ] = array(
				'max' => (float) $c['max'],
				'php' => $php,
				'ai'  => $ai,
			);
		}

		$report                = new Report();
		$report->post_id       = $s->post_id;
		$report->hash          = $hash;
		$report->earned        = round( $earned, 2 );
		$report->evaluated_max = round( $evaluated_max, 2 );
		if ( empty( $missing ) && $all_php_ok ) {
			$report->score  = round( max( 0.0, min( 100.0, $earned ) ), 2 );
			$report->status = Rules::classify( $report->score );
		} else {
			$report->score  = null;
			$report->status = Rules::STATUS_PENDING_REVIEW;
		}
		$report->mode        = $mode;
		$report->legacy      = $legacy;
		$report->criteria    = $criteria;
		$report->missing     = $missing;
		$report->conflicts   = array_values( $conflicts );
		$report->parts       = $parts;
		$report->subject     = $s->to_summary();
		$report->ai_reviews  = $ai_meta;
		$report->context     = $context_label;
		$report->created_gmt = current_time( 'mysql', true );
		$report->max_rounds  = max( 1, (int) ( $settings['max_rounds'] ?? 3 ) );

		$elapsed = microtime( true ) - $t0;
		if ( $elapsed > self::SLOW_SECONDS ) {
			$issues[] = new Issue(
				'SLOW_EVALUATION',
				'info',
				array(
					'message' => __( 'Kiểm định chạy chậm bất thường.', 'nguyentu-seo-qa-gate' ),
					'current' => round( $elapsed, 2 ) . ' s',
				)
			);
		}
		$report->issues = $issues;

		// Gate decision.
		try {
			$decision = Gate::decide( $report, $mode, $legacy, $override );
		} catch ( \Throwable $e ) {
			Log::add( 'internal_error', 'Gate::decide: ' . $e->getMessage(), array(), $s->post_id );
			$decision = array(
				'allowed' => true,
				'reasons' => array(),
			);
		}
		$report->allowed = $legacy ? true : ! empty( $decision['allowed'] );
		$report->reasons = isset( $decision['reasons'] ) && is_array( $decision['reasons'] ) ? array_values( array_map( 'strval', $decision['reasons'] ) ) : array();

		// Rounds.
		if ( $s->post_id ) {
			try {
				$last    = Store::last_allowed( (int) $s->post_id );
				$since   = $last ? $last['created_gmt'] : '1970-01-01 00:00:00';
				$last_id = $last ? (int) $last['id'] : 0;
				$blocked = 0;
				foreach ( Store::reports_since( (int) $s->post_id, $since ) as $row ) {
					if ( 0 === (int) $row['allowed'] && (int) $row['id'] > $last_id ) {
						++$blocked;
					}
				}
				$report->attempt = $blocked + 1;
			} catch ( \Throwable $e ) {
				$report->attempt = 1;
			}
		}
		if ( ! $report->allowed && $report->attempt > $report->max_rounds ) {
			$report->hold   = true;
			$report->status = Rules::STATUS_HOLD;
		}

		$filtered = apply_filters( 'ntqa_report', $report, $s );
		if ( $filtered instanceof Report ) {
			$report = $filtered;
		}

		if ( $persist ) {
			$id = Store::save_report( $report );
			if ( $id > 0 ) {
				$report->id = $id;
				do_action( 'ntqa_report_saved', $id, $report );
			}
		}

		return $report;
	}
}
