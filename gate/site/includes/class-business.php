<?php
/**
 * Business profile (phones, address, prices) used by Business_Check.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and sanitizes the option `ntqa_business`. Never invents data.
 */
final class Business {

	/**
	 * Option name.
	 */
	const OPTION = 'ntqa_business';

	/**
	 * Max list sizes to keep the option small.
	 */
	const MAX_LIST  = 50;
	const MAX_ROWS  = 100;
	const MAX_PRICE = 1000000000;

	/**
	 * Per-request cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default (empty) profile.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'brand'             => '',
			'phones'            => array(),
			'zalo'              => '',
			'whatsapp'          => '',
			'other_numbers'     => array(),
			'address'           => '',
			'address_aliases'   => array(),
			'website'           => '',
			'maps_url'          => '',
			'open_time'         => '',
			'close_time'        => '',
			'prices'            => array(),
			'delivery_policy'   => '',
			'deposit_policy'    => '',
			'deprecated_values' => array(),
			'updated_gmt'       => '',
			'updated_by'        => 0,
		);
	}

	/**
	 * Get the profile merged with defaults.
	 *
	 * @return array
	 */
	public static function get(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		self::$cache = array_merge( self::defaults(), array_intersect_key( $raw, self::defaults() ) );
		return self::$cache;
	}

	/**
	 * Whether the profile holds anything usable.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		$b = self::get();
		return ! empty( $b['phones'] ) || '' !== trim( (string) $b['address'] ) || ! empty( $b['prices'] )
			|| ( '' !== (string) $b['open_time'] && '' !== (string) $b['close_time'] );
	}

	/**
	 * Sanitize and save a profile.
	 *
	 * @param array $in Raw input.
	 * @return array Saved profile.
	 */
	public static function update( array $in ): array {
		$data                = self::sanitize( $in );
		$data['updated_gmt'] = (string) current_time( 'mysql', true );
		$data['updated_by']  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $data, '', 'no' );
		} else {
			update_option( self::OPTION, $data, false );
		}

		self::$cache = null;
		return self::get();
	}

	/**
	 * Strict sanitization of a profile array.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function sanitize( array $in ): array {
		$out = self::defaults();

		$out['brand'] = self::text( $in['brand'] ?? '', 191 );

		$out['phones']        = self::phone_list( $in['phones'] ?? array() );
		$out['other_numbers'] = self::phone_list( $in['other_numbers'] ?? array() );
		$out['zalo']          = self::one_phone( $in['zalo'] ?? '' );
		$out['whatsapp']      = self::one_phone( $in['whatsapp'] ?? '' );

		$out['address']         = self::text( $in['address'] ?? '', 300 );
		$out['address_aliases'] = self::text_list( $in['address_aliases'] ?? array(), 300, 1 );

		$out['website']  = self::url( $in['website'] ?? '' );
		$out['maps_url'] = self::url( $in['maps_url'] ?? '' );

		// Opening hours, every day of the week ("HH:MM"; '' = unknown, hours check off).
		$out['open_time']  = self::time_hm( $in['open_time'] ?? '' );
		$out['close_time'] = self::time_hm( $in['close_time'] ?? '' );
		if ( '24:00' === $out['open_time'] ) {
			$out['open_time'] = '00:00';
		}

		$out['prices'] = self::price_rows( $in['prices'] ?? array() );

		$out['delivery_policy'] = self::textarea( $in['delivery_policy'] ?? '', 2000 );
		$out['deposit_policy']  = self::textarea( $in['deposit_policy'] ?? '', 2000 );

		// Short values would match everywhere; require at least 3 chars.
		$out['deprecated_values'] = self::text_list( $in['deprecated_values'] ?? array(), 191, 3 );

		$gmt                = isset( $in['updated_gmt'] ) ? (string) $in['updated_gmt'] : '';
		$out['updated_gmt'] = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $gmt ) ? $gmt : '';
		$out['updated_by']  = isset( $in['updated_by'] ) ? absint( $in['updated_by'] ) : 0;

		return $out;
	}

	/**
	 * All numbers the business legitimately uses (normalized 0xxxxxxxxx).
	 *
	 * @return string[]
	 */
	public static function allowed_numbers(): array {
		$b    = self::get();
		$list = array_merge(
			(array) $b['phones'],
			array( (string) $b['zalo'], (string) $b['whatsapp'] ),
			(array) $b['other_numbers']
		);
		$list = array_filter( array_map( 'strval', $list ), static fn( $v ) => '' !== $v );
		return array_values( array_unique( $list ) );
	}

	/**
	 * Build a sanitized candidate from the theme helpers. Never saves.
	 *
	 * @return array|null Null when the theme exposes nothing usable.
	 */
	public static function import_from_theme(): ?array {
		try {
			$has_business = function_exists( 'nt_business' );
			$has_prices   = function_exists( 'nt_price_rows' );
			if ( ! $has_business && ! $has_prices ) {
				return null;
			}

			$candidate = self::get();
			$found     = false;

			if ( $has_business ) {
				$brand = self::theme_value( 'brand' );
				if ( '' !== $brand ) {
					$candidate['brand'] = $brand;
					$found              = true;
				}

				$phone      = self::theme_value( 'phone' );
				$phone_intl = self::theme_value( 'phone_intl' );
				$hotline    = self::theme_value( 'hotline' );

				$phones = array_values( array_filter( array( $phone, $phone_intl, $hotline ), static fn( $v ) => '' !== $v ) );
				if ( ! empty( $phones ) ) {
					$candidate['phones'] = array_merge( $phones, (array) $candidate['phones'] );
					$found               = true;
				}

				$zalo = self::theme_value( 'zalo' );
				if ( '' === $zalo ) {
					$zalo = $phone;
				}
				if ( '' !== $zalo ) {
					$candidate['zalo'] = $zalo;
				}

				$whatsapp = self::theme_value( 'whatsapp' );
				if ( '' === $whatsapp ) {
					$whatsapp = $phone_intl;
				}
				if ( '' !== $whatsapp ) {
					$candidate['whatsapp'] = $whatsapp;
				}

				$address = '';
				if ( function_exists( 'nt_address' ) ) {
					$address = self::scalar_string( self::safe_call( 'nt_address' ) );
				}
				if ( '' === $address ) {
					$address = self::theme_value( 'address' );
				}
				if ( '' !== $address ) {
					$candidate['address'] = wp_strip_all_tags( $address );
					$found                = true;
				}

				$maps = self::theme_value( 'maps_url' );
				if ( '' !== $maps ) {
					$candidate['maps_url'] = $maps;
				}

				$candidate['website'] = home_url( '/' );

				$open  = self::theme_value( 'open' );
				$close = self::theme_value( 'close' );
				if ( '' !== self::time_hm( $open ) && '' !== self::time_hm( $close ) ) {
					$candidate['open_time']  = $open;
					$candidate['close_time'] = $close;
				}
			}

			if ( $has_prices ) {
				$rows = self::safe_call( 'nt_price_rows' );
				if ( is_array( $rows ) ) {
					$mapped = array();
					foreach ( $rows as $key => $row ) {
						$m = self::map_theme_price_row( $row, $key );
						if ( null !== $m ) {
							$mapped[] = $m;
						}
					}
					if ( ! empty( $mapped ) ) {
						$candidate['prices'] = $mapped;
						$found               = true;
					}
				}
			}

			if ( ! $found ) {
				return null;
			}

			return self::sanitize( $candidate );
		} catch ( \Throwable $e ) {
			Log::add( 'internal_error', 'Business::import_from_theme failed: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Reset the per-request cache.
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/*
	---------------------------------------------------------------------
	 * Private helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Call a theme function safely.
	 *
	 * @param string $fn   Function name.
	 * @param array  $args Arguments.
	 * @return mixed|null
	 */
	private static function safe_call( string $fn, array $args = array() ) {
		if ( ! function_exists( $fn ) ) {
			return null;
		}
		try {
			return call_user_func_array( $fn, $args );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Read one nt_business() key as a string ('' on any failure).
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function theme_value( string $key ): string {
		return trim( self::scalar_string( self::safe_call( 'nt_business', array( $key ) ) ) );
	}

	/**
	 * Convert scalar to string, anything else to ''.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function scalar_string( $v ): string {
		if ( is_string( $v ) || is_int( $v ) || is_float( $v ) ) {
			return (string) $v;
		}
		return '';
	}

	/**
	 * Map one theme price row defensively.
	 *
	 * @param mixed      $row Row.
	 * @param int|string $key Array key (may be the vehicle name).
	 * @return array|null
	 */
	private static function map_theme_price_row( $row, $key ): ?array {
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}

		$vehicle = '';
		foreach ( array( 'vehicle', 'name', 'title', 'model', 'label' ) as $k ) {
			if ( isset( $row[ $k ] ) && '' !== self::scalar_string( $row[ $k ] ) ) {
				$vehicle = trim( wp_strip_all_tags( self::scalar_string( $row[ $k ] ) ) );
				break;
			}
		}
		if ( '' === $vehicle && is_string( $key ) && ! is_numeric( $key ) ) {
			$vehicle = trim( $key );
		}
		if ( '' === $vehicle ) {
			return null;
		}

		$pick = static function ( array $row, array $keys ): array {
			foreach ( $keys as $k ) {
				if ( isset( $row[ $k ] ) ) {
					$v = self::parse_money_range( $row[ $k ] );
					if ( $v[0] > 0 ) {
						return $v;
					}
				}
			}
			return array( 0, 0 );
		};

		$day   = $pick( $row, array( 'day', 'daily', 'price_day', 'per_day', 'price' ) );
		$week  = $pick( $row, array( 'week', 'weekly', 'price_week', 'per_week' ) );
		$month = $pick( $row, array( 'month', 'monthly', 'price_month', 'per_month' ) );

		if ( 0 === $day[0] && 0 === $week[0] && 0 === $month[0] ) {
			return null;
		}

		$aliases = array();
		if ( isset( $row['aliases'] ) ) {
			$aliases = $row['aliases'];
		} elseif ( isset( $row['alias'] ) ) {
			$aliases = $row['alias'];
		}

		return array(
			'vehicle'   => $vehicle,
			'aliases'   => $aliases,
			'day'       => $day[0],
			'day_max'   => $day[1],
			'week'      => $week[0],
			'week_max'  => $week[1],
			'month'     => $month[0],
			'month_max' => $month[1],
		);
	}

	/**
	 * Parse an amount (int, numeric string, or money string like "150.000đ").
	 *
	 * @param mixed $v Value.
	 * @return int VND, 0 when unknown.
	 */
	private static function parse_money( $v ): int {
		if ( is_int( $v ) ) {
			return self::clamp_price( $v );
		}
		if ( is_float( $v ) ) {
			return self::clamp_price( (int) round( $v ) );
		}
		if ( ! is_string( $v ) ) {
			return 0;
		}
		$s = trim( wp_strip_all_tags( html_entity_decode( $v, ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $s ) {
			return 0;
		}
		if ( preg_match( '/^\d+$/', $s ) ) {
			return self::clamp_price( (int) $s );
		}

		$mentions = Text::money_mentions( $s );
		if ( ! empty( $mentions ) && isset( $mentions[0]['amount'] ) ) {
			return self::clamp_price( (int) $mentions[0]['amount'] );
		}

		// Plain thousand-separated number such as "150.000" or "1,200,000".
		if ( preg_match( '/^\d{1,3}(?:[.,\s]\d{3})+$/', $s ) ) {
			return self::clamp_price( (int) preg_replace( '/\D/', '', $s ) );
		}

		return 0;
	}

	/**
	 * Parse a price or a price range ("900.000–1.200.000đ", "1,8-2 triệu", "từ 150k đến 200k").
	 *
	 * @param mixed $v Value.
	 * @return int[] [min, max] in VND; max 0 = single price; [0, 0] = unknown.
	 */
	public static function parse_money_range( $v ): array {
		if ( is_int( $v ) || is_float( $v ) ) {
			return array( self::parse_money( $v ), 0 );
		}
		if ( ! is_string( $v ) ) {
			return array( 0, 0 );
		}
		$s = trim( wp_strip_all_tags( html_entity_decode( $v, ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $s ) {
			return array( 0, 0 );
		}
		$s     = trim( (string) preg_replace( '/^(?:từ|tu|from)\s+/iu', '', $s ) );
		$parts = preg_split( '/\s*(?:–|—|-|~|\s(?:đến|den|tới|toi|to)\s)\s*/u', $s, 2 );
		if ( ! is_array( $parts ) || 2 !== count( $parts ) || '' === trim( $parts[0] ) || '' === trim( $parts[1] ) ) {
			return array( self::parse_money( $s ), 0 );
		}
		$left  = trim( $parts[0] );
		$right = trim( $parts[1] );
		$max   = self::parse_money( $right );
		if ( $max <= 0 ) {
			return array( 0, 0 );
		}
		$min      = self::parse_money( $left );
		$right_mm = Text::money_mentions( $right );
		if ( empty( Text::money_mentions( $left ) ) && ! empty( $right_mm ) ) {
			// "900.000–1.200.000đ", "2-3 triệu": the left side shares the right side's unit.
			$unit = trim( (string) preg_replace( '/^[\d.,\s\x{00A0}]+/u', '', (string) $right_mm[0]['raw'] ) );
			if ( '' !== $unit ) {
				$min = self::parse_money( $left . $unit );
			}
		}
		if ( $min <= 0 ) {
			return array( 0, 0 );
		}
		if ( $min > $max ) {
			list( $min, $max ) = array( $max, $min );
		}
		if ( $min === $max ) {
			return array( $min, 0 );
		}
		// A range wider than 10x is a parsing accident, not a price list: treat as unknown.
		if ( $max > $min * 10 ) {
			return array( 0, 0 );
		}
		return array( $min, $max );
	}

	/**
	 * Normalize a clock time to "HH:MM" ('' when invalid).
	 *
	 * @param mixed $v Value such as "9:00", "09:00", "9h", "21h30", "21 giờ".
	 * @return string
	 */
	public static function time_hm( $v ): string {
		if ( ! is_string( $v ) && ! is_int( $v ) ) {
			return '';
		}
		$s = mb_strtolower( trim( (string) $v ), 'UTF-8' );
		if ( '' === $s || ! preg_match( '/^(\d{1,2})(?:\s*(?:[:h.]|giờ|gio)\s*(\d{2})?)?$/u', $s, $m ) ) {
			return '';
		}
		$h  = (int) $m[1];
		$mi = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0;
		if ( $h > 24 || $mi > 59 || ( 24 === $h && $mi > 0 ) ) {
			return '';
		}
		return sprintf( '%02d:%02d', $h, $mi );
	}

	/**
	 * Clamp to a sane VND range.
	 *
	 * @param int $v Value.
	 * @return int
	 */
	private static function clamp_price( int $v ): int {
		if ( $v < 0 ) {
			return 0;
		}
		return min( $v, self::MAX_PRICE );
	}

	/**
	 * Sanitize price rows.
	 *
	 * @param mixed $rows Raw rows.
	 * @return array
	 */
	private static function price_rows( $rows ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			if ( ! is_array( $row ) ) {
				continue;
			}
			$vehicle = self::text( $row['vehicle'] ?? '', 191 );
			if ( '' === $vehicle ) {
				continue;
			}
			$item = array(
				'vehicle' => $vehicle,
				'aliases' => self::text_list( $row['aliases'] ?? array(), 191, 2 ),
			);
			foreach ( array( 'day', 'week', 'month' ) as $p ) {
				list( $min, $max ) = self::parse_money_range( $row[ $p ] ?? 0 );
				if ( 0 === $max && isset( $row[ $p . '_max' ] ) ) {
					$max = self::parse_money( $row[ $p . '_max' ] );
				}
				if ( $min <= 0 || $max <= $min || $max > $min * 10 ) {
					$max = 0;
				}
				$item[ $p ]          = $min;
				$item[ $p . '_max' ] = $max;
			}
			if ( 0 === $item['day'] && 0 === $item['week'] && 0 === $item['month'] ) {
				continue;
			}
			$out[] = $item;
			if ( count( $out ) >= self::MAX_ROWS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Turn a list-ish input (array or comma/newline string) into raw strings.
	 *
	 * @param mixed $in Input.
	 * @return string[]
	 */
	private static function raw_list( $in ): array {
		if ( is_string( $in ) ) {
			$in = preg_split( '/[\r\n,;]+/', $in );
		}
		if ( ! is_array( $in ) ) {
			return array();
		}
		$out = array();
		foreach ( $in as $v ) {
			$s = self::scalar_string( $v );
			if ( '' !== trim( $s ) ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * Normalize a single phone value ('' when invalid).
	 *
	 * @param mixed $raw Raw value.
	 * @return string
	 */
	private static function one_phone( $raw ): string {
		$s = self::scalar_string( $raw );
		if ( '' === trim( $s ) ) {
			return '';
		}
		$found = Text::phones( $s );
		if ( ! empty( $found ) && ! empty( $found[0]['normalized'] ) ) {
			return (string) $found[0]['normalized'];
		}
		return '';
	}

	/**
	 * Normalize a list of phones, drop invalid, dedupe.
	 *
	 * @param mixed $in Input.
	 * @return string[]
	 */
	private static function phone_list( $in ): array {
		$out = array();
		foreach ( self::raw_list( $in ) as $raw ) {
			foreach ( Text::phones( $raw ) as $p ) {
				if ( ! empty( $p['normalized'] ) ) {
					$out[] = (string) $p['normalized'];
				}
			}
		}
		$out = array_values( array_unique( $out ) );
		return array_slice( $out, 0, self::MAX_LIST );
	}

	/**
	 * Sanitize a list of short texts.
	 *
	 * @param mixed $in      Input.
	 * @param int   $max_len Max length per item.
	 * @param int   $min_len Min length per item.
	 * @return string[]
	 */
	private static function text_list( $in, int $max_len, int $min_len ): array {
		$out = array();
		foreach ( self::raw_list( $in ) as $raw ) {
			$t = self::text( $raw, $max_len );
			if ( mb_strlen( $t, 'UTF-8' ) >= $min_len ) {
				$out[] = $t;
			}
		}
		$out = array_values( array_unique( $out ) );
		return array_slice( $out, 0, self::MAX_LIST );
	}

	/**
	 * Single-line text.
	 *
	 * @param mixed $v   Value.
	 * @param int   $max Max length.
	 * @return string
	 */
	private static function text( $v, int $max ): string {
		$s = sanitize_text_field( self::scalar_string( $v ) );
		return mb_substr( trim( $s ), 0, $max, 'UTF-8' );
	}

	/**
	 * Multi-line text.
	 *
	 * @param mixed $v   Value.
	 * @param int   $max Max length.
	 * @return string
	 */
	private static function textarea( $v, int $max ): string {
		$s = sanitize_textarea_field( self::scalar_string( $v ) );
		return mb_substr( trim( $s ), 0, $max, 'UTF-8' );
	}

	/**
	 * URL (http/https only).
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function url( $v ): string {
		$s = trim( self::scalar_string( $v ) );
		if ( '' === $s ) {
			return '';
		}
		return (string) esc_url_raw( $s, array( 'http', 'https' ) );
	}
}
