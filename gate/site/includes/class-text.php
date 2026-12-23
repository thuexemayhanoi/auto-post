<?php
/**
 * Unicode text helpers (pure PHP, Vietnamese aware).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Static text helpers. All methods are pure and safe to unit test without WordPress
 * (remove_accents() is used only when it exists).
 */
final class Text {

	/**
	 * Vietnamese diacritic groups: base letter => every accented variant of that base.
	 * Covers all vowels with 5 tones, the modified vowels ă â ê ô ơ ư (with tones) and đ, upper and lower case.
	 */
	private const VI_GROUPS = array(
		'a' => 'àáảãạăằắẳẵặâầấẩẫậ',
		'A' => 'ÀÁẢÃẠĂẰẮẲẴẶÂẦẤẨẪẬ',
		'e' => 'èéẻẽẹêềếểễệ',
		'E' => 'ÈÉẺẼẸÊỀẾỂỄỆ',
		'i' => 'ìíỉĩị',
		'I' => 'ÌÍỈĨỊ',
		'o' => 'òóỏõọôồốổỗộơờớởỡợ',
		'O' => 'ÒÓỎÕỌÔỒỐỔỖỘƠỜỚỞỠỢ',
		'u' => 'ùúủũụưừứửữự',
		'U' => 'ÙÚỦŨỤƯỪỨỬỮỰ',
		'y' => 'ỳýỷỹỵ',
		'Y' => 'ỲÝỶỸỴ',
		'd' => 'đ',
		'D' => 'Đ',
	);

	/**
	 * Narrow characters for pixel width (5px).
	 */
	private const NARROW = "ilj.,:;|!'`";

	/**
	 * Popcount of a nibble.
	 */
	private const POPCOUNT = array( 0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4 );

	/**
	 * Cached strtr() map accented char => base char.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $vi_map = null;

	/**
	 * Cached regex char class with every Vietnamese-specific letter.
	 *
	 * @var string|null
	 */
	private static ?string $vi_class = null;

	/**
	 * Keep a raw single-line value for QA (HTML is kept so META_HTML can be detected; output is always escaped).
	 * Removes invalid UTF-8 and control characters, collapses whitespace and caps the length.
	 *
	 * @param string $s   Input.
	 * @param int    $max Maximum characters.
	 * @return string
	 */
	public static function clean_raw( string $s, int $max = 1000 ): string {
		if ( function_exists( 'wp_check_invalid_utf8' ) ) {
			$s = (string) wp_check_invalid_utf8( $s, true );
		}
		$s = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s );
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		return function_exists( 'mb_substr' ) ? (string) mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}

	/**
	 * Length in characters after entity decoding and trim.
	 *
	 * @param string $s Input.
	 * @return int
	 */
	public static function length( string $s ): int {
		$s = trim( self::decode( self::utf8( $s ) ) );
		return mb_strlen( $s, 'UTF-8' );
	}

	/**
	 * Decode entities, collapse whitespace (incl. NBSP and zero-width), trim.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function normalize_ws( string $s ): string {
		if ( '' === $s ) {
			return '';
		}
		$s = self::decode( self::utf8( $s ) );
		return self::collapse( $s );
	}

	/**
	 * Lowercase (UTF-8) with NFC normalization when intl is available.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function lower( string $s ): string {
		if ( '' === $s ) {
			return '';
		}
		return mb_strtolower( self::nfc( self::utf8( $s ) ), 'UTF-8' );
	}

	/**
	 * Lowercase, remove Vietnamese (and other) diacritics, punctuation to single spaces.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	public static function fold( string $s ): string {
		if ( '' === $s ) {
			return '';
		}
		$s = self::lower( self::decode( self::utf8( $s ) ) );
		$s = strtr( $s, self::map() );
		if ( function_exists( 'remove_accents' ) ) {
			$s = (string) remove_accents( $s );
		}
		// Remove any combining marks left (NFD input without intl).
		$r = preg_replace( '/\p{Mn}+/u', '', $s );
		$s = null === $r ? $s : $r;
		$s = mb_strtolower( $s, 'UTF-8' );
		$r = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		$s = null === $r ? $s : $r;
		return trim( $s );
	}

	/**
	 * Split text into words (letters/numbers); digit group separators inside numbers are kept together.
	 *
	 * @param string $s Input.
	 * @return string[]
	 */
	public static function words( string $s ): array {
		if ( '' === $s ) {
			return array();
		}
		$s     = self::normalize_ws( $s );
		$r     = preg_replace( '/(?<=\p{N})[.,](?=\p{N})/u', '', $s );
		$s     = null === $r ? $s : $r;
		$parts = preg_split( '/[^\p{L}\p{N}\p{Mn}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? array_values( $parts ) : array();
	}

	/**
	 * Word count of (plain or lightly tagged) text.
	 *
	 * @param string $s Input.
	 * @return int
	 */
	public static function word_count( string $s ): int {
		if ( '' === $s ) {
			return 0;
		}
		$r = preg_replace( '#</?[a-z][^>]*>#i', ' ', $s );
		return count( self::words( null === $r ? $s : $r ) );
	}

	/**
	 * True when the needle appears in the haystack: exact lower-case match on word boundaries,
	 * or accent-insensitive (fold) match on word boundaries.
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	public static function contains_phrase( string $haystack, string $needle ): bool {
		$needle = self::normalize_ws( $needle );
		if ( '' === $needle || '' === $haystack ) {
			return false;
		}
		$lh = self::lower( self::normalize_ws( $haystack ) );
		$ln = self::lower( $needle );
		$re = '/(?<![\p{L}\p{N}])' . preg_quote( $ln, '/' ) . '(?![\p{L}\p{N}])/u';
		if ( 1 === @preg_match( $re, $lh ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}
		$fn = self::fold( $needle );
		if ( '' === $fn ) {
			return false;
		}
		$fh = ' ' . implode( ' ', self::words( self::fold( $haystack ) ) ) . ' ';
		return false !== strpos( $fh, ' ' . $fn . ' ' );
	}

	/**
	 * Count non-overlapping occurrences of needle (fold based, word boundaries).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return int
	 */
	public static function count_phrase( string $haystack, string $needle ): int {
		$n  = self::words( self::fold( $needle ) );
		$nc = count( $n );
		if ( 0 === $nc ) {
			return 0;
		}
		$h     = self::words( self::fold( $haystack ) );
		$hc    = count( $h );
		$count = 0;
		for ( $i = 0; $i <= $hc - $nc; $i++ ) {
			if ( $h[ $i ] !== $n[0] ) {
				continue;
			}
			$ok = true;
			for ( $j = 1; $j < $nc; $j++ ) {
				if ( $h[ $i + $j ] !== $n[ $j ] ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				++$count;
				$i += $nc - 1;
			}
		}
		return $count;
	}

	/**
	 * Approximate Google SERP title width (20px Arial). Reference only.
	 *
	 * @param string $s Input.
	 * @return int
	 */
	public static function pixel_width( string $s ): int {
		$s = self::normalize_ws( $s );
		if ( '' === $s ) {
			return 0;
		}
		$map   = self::map();
		$width = 0;
		foreach ( mb_str_split( $s, 1, 'UTF-8' ) as $ch ) {
			if ( ' ' === $ch ) {
				$width += 6;
				continue;
			}
			$base = $map[ $ch ] ?? $ch;
			if ( 1 === strlen( $base ) && false !== strpos( self::NARROW, $base ) ) {
				$width += 5;
			} elseif ( 'f' === $base || 't' === $base || 'r' === $base ) {
				$width += 7;
			} elseif ( mb_strtolower( $ch, 'UTF-8' ) !== $ch ) {
				$width += 13;
			} elseif ( 'm' === $base || 'w' === $base ) {
				$width += 15;
			} elseif ( 1 === strlen( $base ) && ctype_digit( $base ) ) {
				$width += 11;
			} else {
				$width += 10;
			}
		}
		return $width;
	}

	/**
	 * 64-bit simhash as 16 hex chars from 3-word shingles of fold(text).
	 * Features are the first 8 bytes of md5(shingle). Bits are processed nibble by nibble
	 * (equivalent to two 32-bit halves) so the output is identical on 32 and 64 bit PHP.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function simhash( string $text ): string {
		$words = self::words( self::fold( $text ) );
		$n     = count( $words );
		if ( 0 === $n ) {
			return '0000000000000000';
		}
		$shingles = array();
		if ( $n < 3 ) {
			$shingles[] = implode( ' ', $words );
		} else {
			for ( $i = 0; $i <= $n - 3; $i++ ) {
				$shingles[] = $words[ $i ] . ' ' . $words[ $i + 1 ] . ' ' . $words[ $i + 2 ];
			}
		}
		$v = array_fill( 0, 64, 0 );
		foreach ( $shingles as $sh ) {
			$hex = substr( md5( $sh ), 0, 16 );
			for ( $k = 0; $k < 16; $k++ ) {
				$nib = (int) hexdec( $hex[ $k ] );
				for ( $b = 0; $b < 4; $b++ ) {
					$idx = ( $k * 4 ) + $b;
					if ( ( $nib >> ( 3 - $b ) ) & 1 ) {
						++$v[ $idx ];
					} else {
						--$v[ $idx ];
					}
				}
			}
		}
		$out = '';
		for ( $k = 0; $k < 16; $k++ ) {
			$nib = 0;
			for ( $b = 0; $b < 4; $b++ ) {
				if ( $v[ ( $k * 4 ) + $b ] > 0 ) {
					$nib |= 1 << ( 3 - $b );
				}
			}
			$out .= dechex( $nib );
		}
		return $out;
	}

	/**
	 * Hamming distance between two 16-hex simhashes.
	 *
	 * @param string $hex_a A.
	 * @param string $hex_b B.
	 * @return int
	 */
	public static function hamming( string $hex_a, string $hex_b ): int {
		$a = self::hex16( $hex_a );
		$b = self::hex16( $hex_b );
		$d = 0;
		for ( $k = 0; $k < 16; $k++ ) {
			$d += self::POPCOUNT[ ( (int) hexdec( $a[ $k ] ) ) ^ ( (int) hexdec( $b[ $k ] ) ) ];
		}
		return $d;
	}

	/**
	 * Four 16-bit bands of a simhash.
	 *
	 * @param string $hex Simhash.
	 * @return int[]
	 */
	public static function bands( string $hex ): array {
		$h = self::hex16( $hex );
		return array(
			(int) hexdec( substr( $h, 0, 4 ) ),
			(int) hexdec( substr( $h, 4, 4 ) ),
			(int) hexdec( substr( $h, 8, 4 ) ),
			(int) hexdec( substr( $h, 12, 4 ) ),
		);
	}

	/**
	 * Share of letters that are Vietnamese-specific (ăâđêôơư and tone-marked vowels).
	 *
	 * @param string $text Text.
	 * @return float 0..1
	 */
	public static function vi_ratio( string $text ): float {
		if ( '' === $text ) {
			return 0.0;
		}
		$text    = self::nfc( self::utf8( $text ) );
		$letters = (int) preg_match_all( '/\p{L}/u', $text );
		if ( $letters <= 0 ) {
			return 0.0;
		}
		$vi = (int) preg_match_all( '/[' . self::vi_class() . ']/u', $text );
		return min( 1.0, $vi / $letters );
	}

	/**
	 * Vietnamese phone numbers in text. Offsets are character (not byte) offsets.
	 *
	 * @param string $text Text.
	 * @return array<int,array{raw:string,normalized:string,offset:int}>
	 */
	public static function phones( string $text ): array {
		if ( '' === $text ) {
			return array();
		}
		$text = self::utf8( $text );
		$sep  = '[ \x{00A0}.\-]';
		$re   = '/(?<!\d)(?<!\d[.\-])(\+84|84|0)' . $sep . '?(?:(2)(?:' . $sep . '?\d){9}|([35789])(?:' . $sep . '?\d){8})(?![.\-]?\d)/u';
		if ( ! preg_match_all( $re, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $match ) {
			$raw    = $match[0][0];
			$prefix = $match[1][0];
			$digits = (string) preg_replace( '/\D/', '', $raw );
			if ( '0' !== $prefix ) {
				$digits = '0' . substr( $digits, 2 );
			}
			$len = strlen( $digits );
			$ok  = ( 10 === $len && 1 === preg_match( '/^0[35789]\d{8}$/', $digits ) )
				|| ( 11 === $len && 1 === preg_match( '/^02\d{9}$/', $digits ) );
			if ( ! $ok ) {
				continue;
			}
			$out[] = array(
				'raw'        => $raw,
				'normalized' => $digits,
				'offset'     => mb_strlen( substr( $text, 0, (int) $match[0][1] ), 'UTF-8' ),
			);
		}
		return $out;
	}

	/**
	 * Money mentions in VND. Offsets are character offsets. Numbers without currency/multiplier are ignored.
	 *
	 * @param string $text Text.
	 * @return array<int,array{raw:string,amount:int,offset:int}>
	 */
	public static function money_mentions( string $text ): array {
		if ( '' === $text ) {
			return array();
		}
		$text = self::utf8( $text );
		$re   = '/(?<![\p{N}.,])(\d{1,3}(?:[.,]\d{3})+|\d+(?:[.,]\d+)?)[ \x{00A0}]*(triệu|trieu|tr|nghìn|nghin|ngàn|ngan|vnđ|vnd|đồng|k|đ|₫)(?![\p{L}\p{N}])/iu';
		if ( ! preg_match_all( $re, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $match ) {
			$num  = $match[1][0];
			$unit = mb_strtolower( $match[2][0], 'UTF-8' );
			if ( 1 === preg_match( '/^\d{1,3}(?:[.,]\d{3})+$/', $num ) ) {
				$val = (float) preg_replace( '/\D/', '', $num );
			} else {
				$val = (float) str_replace( ',', '.', $num );
			}
			$mult = 1;
			if ( in_array( $unit, array( 'triệu', 'trieu', 'tr' ), true ) ) {
				$mult = 1000000;
			} elseif ( in_array( $unit, array( 'nghìn', 'nghin', 'ngàn', 'ngan', 'k' ), true ) ) {
				$mult = 1000;
			}
			$amount = (int) round( $val * $mult );
			// Plain currency amounts below 1.000đ are not real prices in VND (avoids "5 Đồng Nai").
			if ( $amount <= 0 || ( 1 === $mult && $amount < 1000 ) ) {
				continue;
			}
			$out[] = array(
				'raw'    => $match[0][0],
				'amount' => $amount,
				'offset' => mb_strlen( substr( $text, 0, (int) $match[0][1] ), 'UTF-8' ),
			);
		}
		return $out;
	}

	/**
	 * Map of accented Vietnamese chars to their base letter.
	 *
	 * @return array<string,string>
	 */
	private static function map(): array {
		if ( null === self::$vi_map ) {
			$map = array();
			foreach ( self::VI_GROUPS as $base => $chars ) {
				foreach ( mb_str_split( $chars, 1, 'UTF-8' ) as $ch ) {
					$map[ $ch ] = $base;
				}
			}
			self::$vi_map = $map;
		}
		return self::$vi_map;
	}

	/**
	 * Regex char class content with all Vietnamese-specific letters.
	 *
	 * @return string
	 */
	private static function vi_class(): string {
		if ( null === self::$vi_class ) {
			self::$vi_class = implode( '', self::VI_GROUPS );
		}
		return self::$vi_class;
	}

	/**
	 * Ensure valid UTF-8.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function utf8( string $s ): string {
		if ( '' === $s || mb_check_encoding( $s, 'UTF-8' ) ) {
			return $s;
		}
		return (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' );
	}

	/**
	 * NFC normalization when intl exists.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function nfc( string $s ): string {
		if ( '' !== $s && class_exists( '\Normalizer' ) ) {
			$n = \Normalizer::normalize( $s, \Normalizer::FORM_C );
			if ( is_string( $n ) ) {
				return $n;
			}
		}
		return $s;
	}

	/**
	 * Decode HTML entities.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function decode( string $s ): string {
		if ( false === strpos( $s, '&' ) ) {
			return $s;
		}
		return html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Collapse whitespace without decoding.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function collapse( string $s ): string {
		$r = preg_replace( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', $s );
		return trim( null === $r ? $s : $r );
	}

	/**
	 * Normalize a hex string to 16 lowercase hex chars.
	 *
	 * @param string $hex Input.
	 * @return string
	 */
	private static function hex16( string $hex ): string {
		$h = strtolower( (string) preg_replace( '/[^0-9a-fA-F]/', '', $hex ) );
		if ( strlen( $h ) > 16 ) {
			$h = substr( $h, 0, 16 );
		}
		return str_pad( $h, 16, '0', STR_PAD_LEFT );
	}
}
