<?php
/**
 * Issue value object.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * One QA finding. A critical that is not confirmed is downgraded to
 * severity "error" with suspected = true; only confirmed criticals block.
 */
class Issue {

	const SEVERITIES = array( 'critical', 'error', 'warning', 'info' );

	/** @var string */
	public $code = '';
	/** @var string */
	public $severity = 'warning';
	/** @var bool */
	public $confirmed = false;
	/** @var bool */
	public $suspected = false;
	/** @var string */
	public $criterion = '';
	/** @var string */
	public $message = '';
	/** @var string */
	public $where = '';
	/** @var string */
	public $current = '';
	/** @var string */
	public $required = '';
	/** @var string */
	public $fix = '';
	/** @var array */
	public $data = array();

	/**
	 * Constructor.
	 *
	 * @param string $code     UPPER_SNAKE code.
	 * @param string $severity critical|error|warning|info.
	 * @param array  $args     confirmed, criterion, message, where, current, required, fix, data, suspected.
	 */
	public function __construct( string $code, string $severity, array $args = array() ) {
		$code       = strtoupper( (string) preg_replace( '/[^A-Za-z0-9_]/', '_', $code ) );
		$this->code = '' === trim( $code, '_' ) ? 'UNKNOWN' : substr( $code, 0, 64 );

		$severity       = strtolower( $severity );
		$this->severity = in_array( $severity, self::SEVERITIES, true ) ? $severity : 'warning';

		$this->confirmed = ! empty( $args['confirmed'] );
		$this->suspected = ! empty( $args['suspected'] );

		$this->criterion = isset( $args['criterion'] ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $args['criterion'] ) ), 0, 32 ) : '';
		$this->message   = self::str( $args['message'] ?? '', 500 );
		$this->where     = self::str( $args['where'] ?? '', 191 );
		$this->current   = self::str( $args['current'] ?? '', 300 );
		$this->required  = self::str( $args['required'] ?? '', 300 );
		$this->fix       = self::str( $args['fix'] ?? '', 500 );
		$this->data      = ( isset( $args['data'] ) && is_array( $args['data'] ) ) ? $args['data'] : array();

		if ( 'critical' === $this->severity ) {
			if ( ! $this->confirmed ) {
				$this->severity  = 'error';
				$this->suspected = true;
			} else {
				$this->suspected = false;
			}
		} else {
			// "confirmed" is only meaningful for criticals.
			$this->confirmed = false;
		}
	}

	/**
	 * Whether this issue blocks under critical_only/strict modes.
	 *
	 * @return bool
	 */
	public function is_blocking(): bool {
		return 'critical' === $this->severity && $this->confirmed;
	}

	/**
	 * Compact array (empty fields omitted).
	 *
	 * @return array
	 */
	public function to_array(): array {
		$out = array(
			'code'     => $this->code,
			'severity' => $this->severity,
		);
		if ( $this->confirmed ) {
			$out['confirmed'] = true;
		}
		if ( $this->suspected ) {
			$out['suspected'] = true;
		}
		foreach ( array( 'criterion', 'message', 'where', 'current', 'required', 'fix' ) as $f ) {
			if ( '' !== $this->$f ) {
				$out[ $f ] = $this->$f;
			}
		}
		if ( ! empty( $this->data ) ) {
			$out['data'] = $this->data;
		}
		return $out;
	}

	/**
	 * Rebuild from an array produced by to_array().
	 *
	 * @param array $a Array.
	 * @return Issue
	 */
	public static function from_array( array $a ): Issue {
		$code     = isset( $a['code'] ) ? (string) $a['code'] : 'UNKNOWN';
		$severity = isset( $a['severity'] ) ? (string) $a['severity'] : 'warning';
		return new self( $code, $severity, $a );
	}

	/**
	 * Cast to a trimmed, length-limited string.
	 *
	 * @param mixed $v   Value.
	 * @param int   $max Max length.
	 * @return string
	 */
	private static function str( $v, int $max ): string {
		if ( is_array( $v ) || is_object( $v ) ) {
			return '';
		}
		$s = trim( (string) $v );
		if ( mb_strlen( $s, 'UTF-8' ) > $max ) {
			$s = mb_substr( $s, 0, $max - 1, 'UTF-8' ) . '…';
		}
		return $s;
	}
}
