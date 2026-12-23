<?php
/**
 * Result of one check: points per part + issues.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Accumulates sub-scores (parts), penalties, issues and conflicts.
 */
class Check_Result {

	/** @var string */
	public $criterion = '';

	/** @var float */
	public $max = 0.0;

	/** @var bool */
	public $evaluated = true;

	/** @var Issue[] */
	public $issues = array();

	/** @var array part => [earned, max] */
	public $parts = array();

	/** @var array list of {post_id, url, reason} */
	public $conflicts = array();

	/** @var float */
	private $penalty = 0.0;

	/**
	 * Constructor.
	 *
	 * @param string $criterion Criterion key.
	 * @param float  $max       Max PHP points.
	 */
	public function __construct( string $criterion, float $max ) {
		$this->criterion = $criterion;
		$this->max       = max( 0.0, $max );
	}

	/**
	 * Record a sub-score.
	 *
	 * @param string $part   Part name.
	 * @param float  $earned Points earned.
	 * @param float  $max    Part max.
	 */
	public function add( string $part, float $earned, float $max ): void {
		$max                  = max( 0.0, $max );
		$earned               = max( 0.0, min( $earned, $max ) );
		$this->parts[ $part ] = array( round( $earned, 2 ), round( $max, 2 ) );
	}

	/**
	 * Subtract points from the total.
	 *
	 * @param float $points Points (positive).
	 */
	public function penalize( float $points ): void {
		if ( $points > 0 ) {
			$this->penalty += $points;
		}
	}

	/**
	 * Add an issue; fills criterion when missing.
	 *
	 * @param Issue $i Issue.
	 */
	public function issue( Issue $i ): void {
		if ( '' === $i->criterion ) {
			$i->criterion = $this->criterion;
		}
		$this->issues[] = $i;
	}

	/**
	 * Add a conflict entry.
	 *
	 * @param int    $post_id Conflicting post ID.
	 * @param string $url     URL.
	 * @param string $reason  Reason code.
	 */
	public function conflict( int $post_id, string $url, string $reason ): void {
		$this->conflicts[] = array(
			'post_id' => $post_id,
			'url'     => $url,
			'reason'  => $reason,
		);
	}

	/**
	 * Total penalty applied.
	 *
	 * @return float
	 */
	public function penalty(): float {
		return $this->penalty;
	}

	/**
	 * Final points: sum of parts minus penalties, clamped to 0..max.
	 *
	 * @return float
	 */
	public function points(): float {
		if ( ! $this->evaluated ) {
			return 0.0;
		}
		$sum = 0.0;
		foreach ( $this->parts as $p ) {
			$sum += (float) $p[0];
		}
		$sum -= $this->penalty;
		return round( max( 0.0, min( $sum, $this->max ) ), 2 );
	}
}
