<?php
/**
 * Abstract base class of every PHP check.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate\Checks;

use NguyenTu\SeoQaGate\Subject;
use NguyenTu\SeoQaGate\Document;
use NguyenTu\SeoQaGate\Context;
use NguyenTu\SeoQaGate\Check_Result;
use NguyenTu\SeoQaGate\Issue;

defined( 'ABSPATH' ) || exit;

/**
 * Base check. Concrete checks award PHP points of exactly one criterion (never above php_max)
 * and record their sub-scores as parts.
 */
abstract class Check {

	/**
	 * Run the check.
	 *
	 * @param Subject  $s Subject.
	 * @param Document $d Parsed document.
	 * @param Context  $c Context.
	 * @return Check_Result
	 */
	abstract public function run( Subject $s, Document $d, Context $c ): Check_Result;

	/**
	 * Criterion key of this check.
	 *
	 * @return string
	 */
	abstract public static function criterion(): string;

	/**
	 * PHP max points of this check (matches Rules::criteria() php_max).
	 *
	 * @return float
	 */
	abstract public static function max_points(): float;

	/**
	 * New empty result for this check.
	 *
	 * @return Check_Result
	 */
	protected function result(): Check_Result {
		return new Check_Result( static::criterion(), static::max_points() );
	}

	/**
	 * Build an issue with the criterion filled automatically.
	 *
	 * @param string $code     UPPER_SNAKE code.
	 * @param string $severity critical|error|warning|info.
	 * @param array  $args     Issue args.
	 * @return Issue
	 */
	protected function issue( string $code, string $severity, array $args = array() ): Issue {
		if ( ! isset( $args['criterion'] ) || '' === $args['criterion'] ) {
			$args['criterion'] = static::criterion();
		}
		return new Issue( $code, $severity, $args );
	}

	/**
	 * Read an integer setting with a default.
	 *
	 * @param Context $c       Context.
	 * @param string  $key     Key.
	 * @param int     $default Default.
	 * @return int
	 */
	protected static function int_setting( Context $c, string $key, int $default ): int {
		if ( isset( $c->settings[ $key ] ) && is_numeric( $c->settings[ $key ] ) ) {
			return (int) $c->settings[ $key ];
		}
		return $default;
	}

	/**
	 * Read an array setting.
	 *
	 * @param Context $c   Context.
	 * @param string  $key Key.
	 * @return array
	 */
	protected static function array_setting( Context $c, string $key ): array {
		return ( isset( $c->settings[ $key ] ) && is_array( $c->settings[ $key ] ) ) ? $c->settings[ $key ] : array();
	}

	/**
	 * Keep index rows of OTHER posts only (max 10).
	 *
	 * @param mixed    $rows    Rows from Index lookups.
	 * @param int|null $exclude Own post ID.
	 * @return array
	 */
	protected static function other_rows( $rows, ?int $exclude ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			if ( ! is_array( $row ) || empty( $row['post_id'] ) ) {
				continue;
			}
			$pid = (int) $row['post_id'];
			if ( null !== $exclude && $pid === (int) $exclude ) {
				continue;
			}
			$out[] = array(
				'post_id'   => $pid,
				'url'       => isset( $row['url'] ) ? (string) $row['url'] : '',
				'seo_title' => isset( $row['seo_title'] ) ? (string) $row['seo_title'] : '',
			);
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * URLs (or IDs when no URL) of rows.
	 *
	 * @param array $rows Rows.
	 * @return string[]
	 */
	protected static function row_urls( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = '' !== $row['url'] ? $row['url'] : '#' . $row['post_id'];
		}
		return $out;
	}
}
