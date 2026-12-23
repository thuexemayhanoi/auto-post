<?php
/**
 * Report value object.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Result of one evaluation.
 */
class Report {

	/** @var int|null */
	public ?int $id = null;
	/** @var int|null */
	public ?int $post_id = null;
	/** @var string */
	public string $hash = '';
	/** @var string */
	public string $status = Rules::STATUS_PENDING_REVIEW;
	/** @var float|null */
	public ?float $score = null;
	/** @var float */
	public float $earned = 0.0;
	/** @var float */
	public float $evaluated_max = 0.0;
	/** @var bool */
	public bool $allowed = true;
	/** @var string[] */
	public array $reasons = array();
	/** @var string */
	public string $mode = 'advisory';
	/** @var bool */
	public bool $legacy = false;
	/** @var bool */
	public bool $hold = false;
	/** @var int */
	public int $attempt = 1;
	/** @var int */
	public int $max_rounds = 3;
	/** @var array key => {max, php, ai} */
	public array $criteria = array();
	/** @var Issue[] */
	public array $issues = array();
	/** @var string[] */
	public array $missing = array();
	/** @var array */
	public array $conflicts = array();
	/** @var array */
	public array $parts = array();
	/** @var array */
	public array $subject = array();
	/** @var array */
	public array $ai_reviews = array();
	/** @var array|null */
	public ?array $live_check = null;
	/** @var string */
	public string $context = '';
	/** @var string */
	public string $created_gmt = '';

	/**
	 * Blocking issues (confirmed criticals).
	 *
	 * @return Issue[]
	 */
	public function critical(): array {
		$out = array();
		foreach ( $this->issues as $i ) {
			if ( $i instanceof Issue && $i->is_blocking() ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	/**
	 * Issues of one severity.
	 *
	 * @param string $severity Severity.
	 * @return Issue[]
	 */
	private function by_severity( string $severity ): array {
		$out = array();
		foreach ( $this->issues as $i ) {
			if ( $i instanceof Issue && $severity === $i->severity && ! $i->is_blocking() ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	/**
	 * Map issues to arrays.
	 *
	 * @param Issue[] $issues Issues.
	 * @return array
	 */
	private static function issues_to_array( array $issues ): array {
		return array_map(
			static function ( Issue $i ) {
				return $i->to_array();
			},
			$issues
		);
	}

	/**
	 * Compact (or verbose) array.
	 *
	 * @param bool $verbose Include infos, parts, subject, ai_reviews.
	 * @return array
	 */
	public function to_array( bool $verbose = false ): array {
		$out = array( 'v' => 1 );
		if ( null !== $this->id ) {
			$out['id'] = $this->id;
		}
		if ( null !== $this->post_id ) {
			$out['post_id'] = $this->post_id;
		}
		$out['hash']   = $this->hash;
		$out['status'] = $this->status;
		if ( null !== $this->score ) {
			$out['score'] = round( $this->score, 2 );
		} else {
			$out['partial'] = array(
				'earned' => round( $this->earned, 2 ),
				'max'    => round( $this->evaluated_max, 2 ),
			);
		}
		$out['allowed'] = $this->allowed;
		$out['mode']    = $this->mode;
		if ( $this->legacy ) {
			$out['legacy'] = true;
		}
		if ( $this->hold ) {
			$out['hold'] = true;
		}
		$out['attempt']    = $this->attempt;
		$out['max_rounds'] = $this->max_rounds;

		$criteria = array();
		foreach ( $this->criteria as $key => $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$e = array( 'max' => isset( $c['max'] ) ? (float) $c['max'] : 0 );
			foreach ( array( 'php', 'ai' ) as $side ) {
				if ( isset( $c[ $side ] ) && is_array( $c[ $side ] ) && 2 === count( $c[ $side ] ) ) {
					$e[ $side ] = array( round( (float) $c[ $side ][0], 2 ), round( (float) $c[ $side ][1], 2 ) );
				}
			}
			$criteria[ $key ] = $e;
		}
		if ( ! empty( $criteria ) ) {
			$out['criteria'] = $criteria;
		}

		$crit = self::issues_to_array( $this->critical() );
		if ( ! empty( $crit ) ) {
			$out['critical'] = $crit;
		}
		$errors = self::issues_to_array( $this->by_severity( 'error' ) );
		if ( ! empty( $errors ) ) {
			$out['errors'] = $errors;
		}
		$warnings = self::issues_to_array( $this->by_severity( 'warning' ) );
		if ( ! empty( $warnings ) ) {
			$out['warnings'] = $warnings;
		}
		if ( ! empty( $this->missing ) ) {
			$out['missing'] = array_values( $this->missing );
		}
		if ( ! empty( $this->conflicts ) ) {
			$out['conflicts'] = array_values( $this->conflicts );
		}
		if ( ! empty( $this->live_check ) ) {
			$out['live_check'] = $this->live_check;
		}
		$out['next'] = $this->next();

		if ( $verbose ) {
			$infos = self::issues_to_array( $this->by_severity( 'info' ) );
			if ( ! empty( $infos ) ) {
				$out['infos'] = $infos;
			}
			if ( ! empty( $this->parts ) ) {
				$out['parts'] = $this->parts;
			}
			if ( ! empty( $this->subject ) ) {
				$out['subject'] = $this->subject;
			}
			if ( ! empty( $this->ai_reviews ) ) {
				$out['ai_reviews'] = $this->ai_reviews;
			}
			if ( ! empty( $this->reasons ) ) {
				$out['reasons'] = array_values( $this->reasons );
			}
			$out['earned']        = round( $this->earned, 2 );
			$out['evaluated_max'] = round( $this->evaluated_max, 2 );
			if ( '' !== $this->context ) {
				$out['context'] = $this->context;
			}
			if ( '' !== $this->created_gmt ) {
				$out['created_gmt'] = $this->created_gmt;
			}
		}

		return $out;
	}

	/**
	 * One-line vi instruction of what to do next.
	 *
	 * @return string
	 */
	public function next(): string {
		if ( $this->hold ) {
			return __( 'HOLD: đã quá số vòng sửa, giữ bản nháp và chuyển bài khác', 'nguyentu-seo-qa-gate' );
		}
		$crit = $this->critical();
		if ( ! empty( $crit ) ) {
			$codes = array_values(
				array_unique(
					array_map(
						static function ( Issue $i ) {
							return $i->code;
						},
						$crit
					)
				)
			);
			return __( 'Sửa lỗi critical trước: ', 'nguyentu-seo-qa-gate' ) . implode( ', ', $codes );
		}
		if ( ! empty( $this->missing ) ) {
			/* translators: 1: AI part keys, 2: hash prefix. */
			return sprintf( __( 'Gửi AI review (submit-review) cho: %1$s với hash %2$s', 'nguyentu-seo-qa-gate' ), implode( ', ', $this->missing ), substr( $this->hash, 0, 12 ) );
		}
		$threshold = 85.0;
		try {
			$threshold = (float) Settings::get( 'threshold' );
		} catch ( \Throwable $e ) {
			$threshold = 85.0;
		}
		if ( null !== $this->score && $this->score < $threshold ) {
			$low = $this->low_criteria();
			return __( 'Tối ưu các mục điểm thấp: ', 'nguyentu-seo-qa-gate' ) . ( empty( $low ) ? '-' : implode( ', ', $low ) );
		}
		if ( null === $this->score ) {
			return __( 'Kiểm định lại sau khi các phần PHP được đánh giá đầy đủ', 'nguyentu-seo-qa-gate' );
		}
		return __( 'Đạt chuẩn, có thể xuất bản', 'nguyentu-seo-qa-gate' );
	}

	/**
	 * Criteria with the lowest earned ratio (< 80%), up to 4 keys.
	 *
	 * @return string[]
	 */
	private function low_criteria(): array {
		$ratios = array();
		foreach ( $this->criteria as $key => $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$e = 0.0;
			$m = 0.0;
			foreach ( array( 'php', 'ai' ) as $side ) {
				if ( isset( $c[ $side ] ) && is_array( $c[ $side ] ) && 2 === count( $c[ $side ] ) ) {
					$e += (float) $c[ $side ][0];
					$m += (float) $c[ $side ][1];
				}
			}
			if ( $m > 0 && ( $e / $m ) < 0.8 ) {
				$ratios[ $key ] = $e / $m;
			}
		}
		asort( $ratios );
		return array_slice( array_keys( $ratios ), 0, 4 );
	}

	/**
	 * Rebuild from a stored row (data = Report::to_array( true )).
	 *
	 * @param array $row Row (data decoded or JSON string).
	 * @return Report
	 */
	public static function from_row( array $row ): Report {
		$r    = new self();
		$data = $row['data'] ?? array();
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$id         = $row['id'] ?? ( $data['id'] ?? null );
		$r->id      = null !== $id && (int) $id > 0 ? (int) $id : null;
		$pid        = $row['post_id'] ?? ( $data['post_id'] ?? null );
		$r->post_id = null !== $pid && (int) $pid > 0 ? (int) $pid : null;
		$r->hash    = (string) ( $row['content_hash'] ?? ( $data['hash'] ?? '' ) );
		$r->status  = (string) ( $row['status'] ?? ( $data['status'] ?? Rules::STATUS_PENDING_REVIEW ) );

		if ( array_key_exists( 'score', $row ) ) {
			$r->score = null === $row['score'] ? null : (float) $row['score'];
		} else {
			$r->score = isset( $data['score'] ) ? (float) $data['score'] : null;
		}

		if ( isset( $data['earned'] ) ) {
			$r->earned = (float) $data['earned'];
		} elseif ( isset( $row['earned'] ) ) {
			$r->earned = (float) $row['earned'];
		} elseif ( isset( $data['partial']['earned'] ) ) {
			$r->earned = (float) $data['partial']['earned'];
		} elseif ( null !== $r->score ) {
			$r->earned = $r->score;
		}
		if ( isset( $data['evaluated_max'] ) ) {
			$r->evaluated_max = (float) $data['evaluated_max'];
		} elseif ( isset( $row['evaluated_max'] ) ) {
			$r->evaluated_max = (float) $row['evaluated_max'];
		} elseif ( isset( $data['partial']['max'] ) ) {
			$r->evaluated_max = (float) $data['partial']['max'];
		}

		$r->allowed    = array_key_exists( 'allowed', $row ) ? (bool) $row['allowed'] : ! empty( $data['allowed'] );
		$r->legacy     = array_key_exists( 'legacy', $row ) ? (bool) $row['legacy'] : ! empty( $data['legacy'] );
		$r->mode       = (string) ( $row['mode'] ?? ( $data['mode'] ?? 'advisory' ) );
		$r->hold       = ! empty( $data['hold'] );
		$r->attempt    = isset( $data['attempt'] ) ? max( 1, (int) $data['attempt'] ) : 1;
		$r->max_rounds = isset( $data['max_rounds'] ) ? max( 1, (int) $data['max_rounds'] ) : 3;
		$r->reasons    = isset( $data['reasons'] ) && is_array( $data['reasons'] ) ? array_map( 'strval', $data['reasons'] ) : array();

		$r->criteria = array();
		if ( isset( $data['criteria'] ) && is_array( $data['criteria'] ) ) {
			foreach ( $data['criteria'] as $key => $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				$r->criteria[ (string) $key ] = array(
					'max' => isset( $c['max'] ) ? (float) $c['max'] : 0.0,
					'php' => isset( $c['php'] ) && is_array( $c['php'] ) ? $c['php'] : null,
					'ai'  => isset( $c['ai'] ) && is_array( $c['ai'] ) ? $c['ai'] : null,
				);
			}
		}

		$r->issues = array();
		foreach ( array( 'critical', 'errors', 'warnings', 'infos' ) as $group ) {
			if ( empty( $data[ $group ] ) || ! is_array( $data[ $group ] ) ) {
				continue;
			}
			foreach ( $data[ $group ] as $a ) {
				if ( is_array( $a ) ) {
					$r->issues[] = Issue::from_array( $a );
				}
			}
		}

		$r->missing     = isset( $data['missing'] ) && is_array( $data['missing'] ) ? array_values( array_map( 'strval', $data['missing'] ) ) : array();
		$r->conflicts   = isset( $data['conflicts'] ) && is_array( $data['conflicts'] ) ? array_values( $data['conflicts'] ) : array();
		$r->parts       = isset( $data['parts'] ) && is_array( $data['parts'] ) ? $data['parts'] : array();
		$r->subject     = isset( $data['subject'] ) && is_array( $data['subject'] ) ? $data['subject'] : array();
		$r->ai_reviews  = isset( $data['ai_reviews'] ) && is_array( $data['ai_reviews'] ) ? $data['ai_reviews'] : array();
		$r->live_check  = isset( $data['live_check'] ) && is_array( $data['live_check'] ) ? $data['live_check'] : null;
		$r->context     = (string) ( $row['context'] ?? ( $data['context'] ?? '' ) );
		$r->created_gmt = (string) ( $row['created_gmt'] ?? ( $data['created_gmt'] ?? '' ) );

		return $r;
	}
}
