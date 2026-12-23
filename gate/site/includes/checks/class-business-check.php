<?php
/**
 * Business data check (criterion eeat, no PHP points; issues only).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate\Checks;

use NguyenTu\SeoQaGate\Subject;
use NguyenTu\SeoQaGate\Document;
use NguyenTu\SeoQaGate\Context;
use NguyenTu\SeoQaGate\Check_Result;
use NguyenTu\SeoQaGate\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies phones, deprecated values, prices and addresses against the business profile.
 * Never invents data: an empty profile disables every business check.
 */
final class Business_Check extends Check {

	/**
	 * Business context words (folded). "gọi" is matched separately with diacritics (see has_context()).
	 */
	private const CONTEXT_WORDS = array( 'nguyen tu', 'hotline', 'lien he', 'zalo', 'whatsapp', 'dat xe', 'chung toi', 'cua hang' );

	/**
	 * Words (folded) that announce opening hours.
	 */
	private const HOURS_WORDS = array( 'mo cua', 'dong cua', 'gio lam viec', 'lam viec', 'hoat dong', 'phuc vu', 'opening hours', 'open' );

	/**
	 * Lowercase Vietnamese letters to base letter (length preserving).
	 */
	private const FLAT_GROUPS = array(
		'a' => 'àáảãạăằắẳẵặâầấẩẫậ',
		'e' => 'èéẻẽẹêềếểễệ',
		'i' => 'ìíỉĩị',
		'o' => 'òóỏõọôồốổỗộơờớởỡợ',
		'u' => 'ùúủũụưừứửữự',
		'y' => 'ỳýỷỹỵ',
		'd' => 'đ',
	);

	/**
	 * Cached flat map.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $flat_map = null;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'eeat';
	}

	/**
	 * PHP max points (none: AI judges E-E-A-T).
	 *
	 * @return float
	 */
	public static function max_points(): float {
		return 0.0;
	}

	/**
	 * Run.
	 *
	 * @param Subject  $s Subject.
	 * @param Document $d Document.
	 * @param Context  $c Context.
	 * @return Check_Result
	 */
	public function run( Subject $s, Document $d, Context $c ): Check_Result {
		$r = $this->result();
		$b = is_array( $c->business ) ? $c->business : array();

		if ( ! self::configured( $b ) ) {
			$r->issue(
				$this->issue(
					'BUSINESS_NOT_CONFIGURED',
					'info',
					array(
						'message' => __( 'Chưa cấu hình dữ liệu doanh nghiệp; bỏ qua kiểm tra số điện thoại, giá, địa chỉ.', 'nguyentu-seo-qa-gate' ),
						'fix'     => __( 'Nhập dữ liệu tại SEO QA Gate → Dữ liệu doanh nghiệp để bật kiểm tra.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
			return $r;
		}

		$text  = $d->text();
		$brand = Text::fold( (string) ( $b['brand'] ?? '' ) );

		$this->check_deprecated( $r, $s, $text, $b );
		if ( '' === $text ) {
			return $r;
		}
		$flat  = self::flat( $text );
		$spans = self::paragraph_spans( $d, $text );

		$this->check_phones( $r, $text, $b, $brand );
		$this->check_prices( $r, $text, $flat, $spans, $b, $brand );
		$this->check_address( $r, $text, $flat, $b );
		$this->check_hours( $r, $text, $flat, $spans, $b, $brand );

		return $r;
	}

	/**
	 * Profile configured: any phone, address or price row.
	 *
	 * @param array $b Business.
	 * @return bool
	 */
	private static function configured( array $b ): bool {
		return ! empty( $b['phones'] ) || '' !== trim( (string) ( $b['address'] ?? '' ) ) || ! empty( $b['prices'] )
			|| ( '' !== (string) ( $b['open_time'] ?? '' ) && '' !== (string) ( $b['close_time'] ?? '' ) );
	}

	/**
	 * Phone numbers.
	 *
	 * @param Check_Result $r     Result.
	 * @param string       $text  Text.
	 * @param array        $b     Business.
	 * @param string       $brand Folded brand.
	 */
	private function check_phones( Check_Result $r, string $text, array $b, string $brand ): void {
		$allowed = self::allowed_numbers( $b );
		$found   = array();
		foreach ( Text::phones( $text ) as $ph ) {
			$n = (string) $ph['normalized'];
			if ( isset( $allowed[ $n ] ) ) {
				continue;
			}
			$len    = mb_strlen( (string) $ph['raw'], 'UTF-8' );
			$start  = max( 0, (int) $ph['offset'] - 80 );
			$window = mb_substr( $text, $start, ( (int) $ph['offset'] - $start ) + $len + 80, 'UTF-8' );
			$ctx    = self::has_context( $window, $brand );
			if ( ! isset( $found[ $n ] ) ) {
				$found[ $n ] = array(
					'raw'     => (string) $ph['raw'],
					'context' => $ctx,
					'excerpt' => $window,
				);
			} elseif ( $ctx && ! $found[ $n ]['context'] ) {
				$found[ $n ]['context'] = true;
				$found[ $n ]['excerpt'] = $window;
			}
		}

		$allowed_list = implode( ', ', array_slice( array_keys( $allowed ), 0, 5 ) );
		foreach ( $found as $n => $f ) {
			if ( $f['context'] ) {
				$r->issue(
					$this->issue(
						'BUSINESS_PHONE_WRONG',
						'critical',
						array(
							'confirmed' => true,
							'message'   => __( 'Số điện thoại trong ngữ cảnh liên hệ doanh nghiệp không khớp dữ liệu doanh nghiệp.', 'nguyentu-seo-qa-gate' ),
							'where'     => 'text',
							'current'   => $f['raw'],
							'required'  => $allowed_list,
							'fix'       => sprintf(
								/* translators: %s: allowed phones */
								__( 'Thay số %1$s bằng số chính thức: %2$s.', 'nguyentu-seo-qa-gate' ),
								$f['raw'],
								$allowed_list
							),
							'data'      => array(
								'normalized' => $n,
								'excerpt'    => mb_substr( $f['excerpt'], 0, 200, 'UTF-8' ),
							),
						)
					)
				);
			} else {
				$r->issue(
					$this->issue(
						'PHONE_UNKNOWN',
						'warning',
						array(
							'message'  => __( 'Có số điện thoại không nằm trong dữ liệu doanh nghiệp.', 'nguyentu-seo-qa-gate' ),
							'where'    => 'text',
							'current'  => $f['raw'],
							'required' => $allowed_list,
							'fix'      => __( 'Kiểm tra lại số này; nếu là số của doanh nghiệp, dùng số chính thức hoặc bổ sung vào dữ liệu doanh nghiệp.', 'nguyentu-seo-qa-gate' ),
							'data'     => array( 'normalized' => $n ),
						)
					)
				);
			}
		}
	}

	/**
	 * Deprecated values (in content, title and meta).
	 *
	 * @param Check_Result $r    Result.
	 * @param Subject      $s    Subject.
	 * @param string       $text Text.
	 * @param array        $b    Business.
	 */
	private function check_deprecated( Check_Result $r, Subject $s, string $text, array $b ): void {
		$values = isset( $b['deprecated_values'] ) && is_array( $b['deprecated_values'] ) ? $b['deprecated_values'] : array();
		if ( empty( $values ) ) {
			return;
		}
		$fields = array(
			'text'  => $text,
			'title' => '' !== (string) $s->seo_title_resolved ? (string) $s->seo_title_resolved : (string) $s->title,
			'meta'  => (string) $s->meta_description,
		);
		$seen   = array();
		foreach ( $values as $val ) {
			$val = trim( (string) $val );
			if ( mb_strlen( $val, 'UTF-8' ) < 3 || isset( $seen[ $val ] ) ) {
				continue;
			}
			foreach ( $fields as $where => $hay ) {
				if ( '' !== $hay && false !== mb_stripos( $hay, $val, 0, 'UTF-8' ) ) {
					$seen[ $val ] = true;
					$r->issue(
						$this->issue(
							'BUSINESS_DEPRECATED_VALUE',
							'critical',
							array(
								'confirmed' => true,
								'message'   => __( 'Nội dung chứa thông tin doanh nghiệp đã ngừng sử dụng.', 'nguyentu-seo-qa-gate' ),
								'where'     => $where,
								'current'   => $val,
								'required'  => __( 'Không dùng giá trị cũ', 'nguyentu-seo-qa-gate' ),
								'fix'       => sprintf(
									/* translators: %s: deprecated value */
									__( 'Xóa hoặc thay "%s" bằng thông tin hiện hành trong dữ liệu doanh nghiệp.', 'nguyentu-seo-qa-gate' ),
									$val
								),
							)
						)
					);
					break;
				}
			}
		}
	}

	/**
	 * Price comparison against configured price rows.
	 *
	 * @param Check_Result $r     Result.
	 * @param string       $text  Text.
	 * @param string       $flat  Flat (lowercase, unaccented, same char offsets) text.
	 * @param array        $spans Paragraph spans.
	 * @param array        $b     Business.
	 * @param string       $brand Folded brand.
	 */
	private function check_prices( Check_Result $r, string $text, string $flat, array $spans, array $b, string $brand ): void {
		$rows = isset( $b['prices'] ) && is_array( $b['prices'] ) ? $b['prices'] : array();
		if ( empty( $rows ) ) {
			return;
		}
		$money = Text::money_mentions( $text );
		if ( empty( $money ) ) {
			return;
		}
		$flat_len = mb_strlen( $flat, 'UTF-8' );
		$reported = array();
		$checked  = array();
		$count    = 0;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$vehicle = trim( (string) ( $row['vehicle'] ?? '' ) );
			if ( '' === $vehicle ) {
				continue;
			}
			$needles = array( $vehicle );
			foreach ( (array) ( $row['aliases'] ?? array() ) as $al ) {
				$needles[] = (string) $al;
			}
			// [min, max]; max 0 = single price (profiles saved by 1.0 have no *_max keys).
			$conf = array();
			foreach ( array( 'day', 'week', 'month' ) as $p ) {
				$lo         = (int) ( $row[ $p ] ?? 0 );
				$hi         = (int) ( $row[ $p . '_max' ] ?? 0 );
				$conf[ $p ] = array( $lo, $hi > $lo ? $hi : 0 );
			}

			foreach ( self::mentions( $flat, $needles ) as $mention ) {
				list( $vstart, $vend ) = $mention;
				foreach ( $money as $m ) {
					$mo = (int) $m['offset'];
					if ( $mo < $vend || $mo > $vend + 100 || isset( $checked[ $mo ] ) ) {
						continue;
					}
					$mlen   = mb_strlen( (string) $m['raw'], 'UTF-8' );
					$period = self::period_after( $flat, $mo + $mlen );
					if ( '' === $period ) {
						$between = mb_substr( $flat, $vend, max( 0, $mo - $vend ), 'UTF-8' );
						$period  = self::period_before( $between );
					}
					if ( '' === $period || $conf[ $period ][0] <= 0 ) {
						continue;
					}
					$checked[ $mo ]                  = true;
					list( $expected, $expected_max ) = $conf[ $period ];
					$amount                          = (int) $m['amount'];
					if ( $expected_max > 0 ) {
						if ( $amount >= $expected * 0.99 && $amount <= $expected_max * 1.01 ) {
							continue;
						}
					} elseif ( abs( $amount - $expected ) <= $expected * 0.01 ) {
						continue;
					}
					$key = $vehicle . '|' . $period . '|' . $amount;
					if ( isset( $reported[ $key ] ) ) {
						continue;
					}
					$reported[ $key ] = true;

					$span = self::span_for( $spans, $mo );
					if ( null !== $span ) {
						$ctx_text = $span[2];
						$where    = 'p#' . $span[3];
					} else {
						$ws       = max( 0, $vstart - 150 );
						$ctx_text = mb_substr( $text, $ws, min( $flat_len, $mo + 150 ) - $ws, 'UTF-8' );
						$where    = 'text';
					}
					$period_vi = self::period_label( $period );
					$current   = (string) $m['raw'] . ' ' . $period_vi . ' (' . $vehicle . ')';
					$required  = self::vnd_range( $expected, $expected_max ) . ' ' . $period_vi;

					if ( self::has_context( $ctx_text, $brand ) ) {
						$r->issue(
							$this->issue(
								'BUSINESS_PRICE_WRONG',
								'critical',
								array(
									'confirmed' => true,
									'message'   => sprintf(
										/* translators: %s: vehicle */
										__( 'Giá thuê %s trong ngữ cảnh doanh nghiệp không khớp bảng giá đã cấu hình.', 'nguyentu-seo-qa-gate' ),
										$vehicle
									),
									'where'     => $where,
									'current'   => $current,
									'required'  => $required,
									'fix'       => sprintf(
										/* translators: 1: vehicle, 2: price */
										__( 'Sửa giá %1$s thành %2$s theo bảng giá hiện hành, hoặc xóa con số nếu không chắc chắn.', 'nguyentu-seo-qa-gate' ),
										$vehicle,
										$required
									),
									'data'      => array(
										'vehicle'      => $vehicle,
										'period'       => $period,
										'amount'       => $amount,
										'expected'     => $expected,
										'expected_max' => $expected_max,
									),
								)
							)
						);
					} else {
						$r->issue(
							$this->issue(
								'PRICE_REFERENCE',
								'warning',
								array(
									'message'  => sprintf(
										/* translators: %s: vehicle */
										__( 'Giá %s khác bảng giá doanh nghiệp; người đọc có thể hiểu nhầm là giá của cửa hàng.', 'nguyentu-seo-qa-gate' ),
										$vehicle
									),
									'where'    => $where,
									'current'  => $current,
									'required' => $required,
									'fix'      => __( 'Ghi rõ là giá tham khảo thị trường, hoặc dùng đúng giá trong bảng giá doanh nghiệp.', 'nguyentu-seo-qa-gate' ),
									'data'     => array(
										'vehicle'      => $vehicle,
										'period'       => $period,
										'amount'       => $amount,
										'expected'     => $expected,
										'expected_max' => $expected_max,
									),
								)
							)
						);
					}
					if ( ++$count >= 20 ) {
						return;
					}
				}
			}
		}
	}

	/**
	 * Address check (suspected only; AI may confirm).
	 *
	 * @param Check_Result $r    Result.
	 * @param string       $text Text.
	 * @param string       $flat Flat text.
	 * @param array        $b    Business.
	 */
	private function check_address( Check_Result $r, string $text, string $flat, array $b ): void {
		$address = trim( (string) ( $b['address'] ?? '' ) );
		if ( '' === $address ) {
			return;
		}
		$cands = array( ' ' . Text::fold( self::expand_abbr( $address ) ) . ' ' );
		foreach ( (array) ( $b['address_aliases'] ?? array() ) as $al ) {
			$al = trim( (string) $al );
			if ( '' !== $al ) {
				$cands[] = ' ' . Text::fold( self::expand_abbr( $al ) ) . ' ';
			}
		}

		$pos      = 0;
		$loops    = 0;
		$reported = array();
		while ( $loops < 10 && false !== ( $p = mb_strpos( $flat, 'dia chi', $pos, 'UTF-8' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			++$loops;
			$pos    = $p + 7;
			$window = mb_substr( $text, $p + 7, 120, 'UTF-8' );
			if ( ! preg_match( '/\d+[A-Za-z]?\s*(ngõ|ngách|phố|đường|p\.|ng\.)/iu', $window, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$start   = mb_strlen( substr( $window, 0, (int) $m[0][1] ), 'UTF-8' );
			$snippet = mb_substr( $window, $start, 80, 'UTF-8' );
			$cut     = preg_split( '/[,;|\n]/u', $snippet );
			$snippet = trim( is_array( $cut ) ? (string) $cut[0] : $snippet );
			$words   = Text::words( Text::fold( self::expand_abbr( $snippet ) ) );
			if ( empty( $words ) ) {
				continue;
			}
			$key = ' ' . implode( ' ', array_slice( $words, 0, 3 ) ) . ' ';
			$ok  = false;
			foreach ( $cands as $cand ) {
				if ( false !== strpos( $cand, $key ) ) {
					$ok = true;
					break;
				}
			}
			if ( $ok || isset( $reported[ $key ] ) ) {
				continue;
			}
			$reported[ $key ] = true;
			$r->issue(
				$this->issue(
					'ADDRESS_SUSPECT',
					'error',
					array(
						'suspected' => true,
						'message'   => __( 'Địa chỉ trong bài có thể không khớp địa chỉ doanh nghiệp đã cấu hình.', 'nguyentu-seo-qa-gate' ),
						'where'     => 'text',
						'current'   => $snippet,
						'required'  => $address,
						'fix'       => __( 'Nếu đây là địa chỉ cửa hàng, sửa đúng theo dữ liệu doanh nghiệp; nếu là địa điểm khác, ghi rõ để tránh hiểu nhầm.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
			if ( count( $reported ) >= 5 ) {
				return;
			}
		}
	}

	/**
	 * Opening hours check (suspected only, never critical): "mở cửa 8h–22h" in business context
	 * that differs from the configured hours.
	 *
	 * @param Check_Result $r     Result.
	 * @param string       $text  Text.
	 * @param string       $flat  Flat text.
	 * @param array        $spans Paragraph spans.
	 * @param array        $b     Business.
	 * @param string       $brand Folded brand.
	 */
	private function check_hours( Check_Result $r, string $text, string $flat, array $spans, array $b, string $brand ): void {
		$open  = self::hm_minutes( (string) ( $b['open_time'] ?? '' ) );
		$close = self::hm_minutes( (string) ( $b['close_time'] ?? '' ) );
		if ( $open < 0 || $close < 0 ) {
			return;
		}
		if ( 0 === $close ) {
			$close = 1440;
		}
		$lower = mb_strtolower( $text, 'UTF-8' );
		$unit  = '(?:h(?![\p{L}])|giờ|gio(?![\p{L}])|g(?![\p{L}])|:)';
		$part  = '(?:\s*(sáng|sang|trưa|trua|chiều|chieu|tối|đêm|dem|a\.m\.|p\.m\.|am|pm)(?![\p{L}]))?';
		$side  = '(\d{1,2})(?:\s*(' . $unit . ')\s*(\d{2})?)?' . $part;
		$sep   = '\s*(?:–|—|-|~|đến|den|tới|toi|to)\s*';
		$re    = '/(?<![\p{N}.,:\/])' . $side . $sep . $side . '(?![\p{N}\/%])/u';
		if ( ! preg_match_all( $re, $lower, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		$required = (string) $b['open_time'] . '–' . (string) $b['close_time'];
		$reported = 0;
		foreach ( $all as $m ) {
			// At least one side must carry an hour marker ("9h", "21:00", "8 giờ"): plain "2-3" is not a time.
			$u1 = isset( $m[2] ) ? (string) $m[2][0] : '';
			$u2 = isset( $m[6] ) ? (string) $m[6][0] : '';
			if ( '' === $u1 && '' === $u2 ) {
				continue;
			}
			$start = mb_strlen( substr( $lower, 0, (int) $m[0][1] ), 'UTF-8' );
			$from  = max( 0, $start - 60 );
			$pre   = ' ' . mb_substr( $flat, $from, $start - $from, 'UTF-8' ) . ' ';
			$kw    = false;
			foreach ( self::HOURS_WORDS as $w ) {
				if ( false !== strpos( $pre, $w ) ) {
					$kw = true;
					break;
				}
			}
			if ( ! $kw ) {
				continue;
			}
			$span = self::span_for( $spans, $start );
			if ( null !== $span ) {
				$ctx_text = $span[2];
				$where    = 'p#' . $span[3];
			} else {
				$ctx_text = mb_substr( $text, $from, 200, 'UTF-8' );
				$where    = 'text';
			}
			if ( ! self::has_context( $ctx_text, $brand ) ) {
				continue;
			}
			$a = self::clock_minutes( (string) $m[1][0], isset( $m[3] ) ? (string) $m[3][0] : '', isset( $m[4] ) ? (string) $m[4][0] : '' );
			$z = self::clock_minutes( (string) $m[5][0], isset( $m[7] ) ? (string) $m[7][0] : '', isset( $m[8] ) ? (string) $m[8][0] : '' );
			if ( $a < 0 || $z < 0 ) {
				continue;
			}
			if ( 0 === $z ) {
				$z = 1440;
			}
			if ( $a === $open && $z === $close ) {
				continue;
			}
			$r->issue(
				$this->issue(
					'BUSINESS_HOURS_SUSPECT',
					'error',
					array(
						'suspected' => true,
						'message'   => __( 'Giờ mở cửa trong bài có thể không khớp giờ mở cửa doanh nghiệp đã cấu hình.', 'nguyentu-seo-qa-gate' ),
						'where'     => $where,
						'current'   => trim( mb_substr( $text, $start, mb_strlen( (string) $m[0][0], 'UTF-8' ), 'UTF-8' ) ),
						'required'  => $required,
						'fix'       => __( 'Nếu đây là giờ mở cửa của cửa hàng, sửa đúng theo dữ liệu doanh nghiệp; nếu là địa điểm khác, ghi rõ để tránh hiểu nhầm.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
			if ( ++$reported >= 3 ) {
				return;
			}
		}
	}

	/**
	 * Allowed numbers (normalized 0xxxxxxxxx) as a set.
	 *
	 * @param array $b Business.
	 * @return array<string,bool>
	 */
	private static function allowed_numbers( array $b ): array {
		$raw = array();
		foreach ( array( 'phones', 'other_numbers' ) as $k ) {
			foreach ( (array) ( $b[ $k ] ?? array() ) as $v ) {
				$raw[] = (string) $v;
			}
		}
		$raw[] = (string) ( $b['zalo'] ?? '' );
		$raw[] = (string) ( $b['whatsapp'] ?? '' );
		$out   = array();
		foreach ( $raw as $v ) {
			$digits = (string) preg_replace( '/\D/', '', $v );
			if ( '' === $digits ) {
				continue;
			}
			if ( 0 === strpos( $digits, '84' ) && strlen( $digits ) >= 11 ) {
				$digits = '0' . substr( $digits, 2 );
			} elseif ( '0' !== $digits[0] && 9 === strlen( $digits ) ) {
				$digits = '0' . $digits;
			}
			$out[ $digits ] = true;
		}
		return $out;
	}

	/**
	 * Business context present in a text window.
	 *
	 * @param string $window Original-text window.
	 * @param string $brand  Folded brand.
	 * @return bool
	 */
	private static function has_context( string $window, string $brand ): bool {
		if ( '' === $window ) {
			return false;
		}
		$f     = ' ' . Text::fold( $window ) . ' ';
		$words = self::CONTEXT_WORDS;
		if ( '' !== $brand ) {
			$words[] = $brand;
		}
		foreach ( $words as $w ) {
			if ( false !== strpos( $f, ' ' . $w . ' ' ) ) {
				return true;
			}
		}
		// "gọi" folds to "goi" like "gói" (package); match it with diacritics to avoid false criticals.
		return 1 === preg_match( '/(?<!\p{L})gọi(?!\p{L})/u', Text::lower( $window ) );
	}

	/**
	 * Lowercase and unaccent with identical character offsets.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function flat( string $s ): string {
		if ( null === self::$flat_map ) {
			$map = array();
			foreach ( self::FLAT_GROUPS as $base => $chars ) {
				foreach ( mb_str_split( $chars, 1, 'UTF-8' ) as $ch ) {
					$map[ $ch ] = $base;
				}
			}
			self::$flat_map = $map;
		}
		return strtr( mb_strtolower( $s, 'UTF-8' ), self::$flat_map );
	}

	/**
	 * Vehicle mentions (word boundaries) as [start, end] char offsets.
	 *
	 * @param string $flat    Flat text.
	 * @param array  $needles Names.
	 * @return array
	 */
	private static function mentions( string $flat, array $needles ): array {
		$out  = array();
		$seen = array();
		foreach ( $needles as $n ) {
			$fn = trim( self::flat( trim( (string) $n ) ) );
			if ( mb_strlen( $fn, 'UTF-8' ) < 2 || isset( $seen[ $fn ] ) ) {
				continue;
			}
			$seen[ $fn ] = true;
			$re          = '/(?<![\p{L}\p{N}])' . preg_quote( $fn, '/' ) . '(?![\p{L}\p{N}])/u';
			if ( ! preg_match_all( $re, $flat, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $m[0] as $hit ) {
				$start = mb_strlen( substr( $flat, 0, (int) $hit[1] ), 'UTF-8' );
				$out[] = array( $start, $start + mb_strlen( $fn, 'UTF-8' ) );
				if ( count( $out ) >= 200 ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/**
	 * Period word right after a money mention.
	 *
	 * @param string $flat Flat text.
	 * @param int    $from Char offset after the amount.
	 * @return string day|week|month|''
	 */
	private static function period_after( string $flat, int $from ): string {
		$w = mb_substr( $flat, $from, 30, 'UTF-8' );
		if ( preg_match( '/^[\s:\-–]*(?:(?:\/|moi|mot|1|per|a|tren|cho|theo)\s*){0,2}(ngay|tuan|thang|day|week|month)(?![\p{L}\p{N}])/u', $w, $m ) ) {
			return self::period_key( $m[1] );
		}
		return '';
	}

	/**
	 * Period word between the vehicle mention and the amount ("thuê theo ngày: 150k").
	 *
	 * @param string $between Flat segment.
	 * @return string
	 */
	private static function period_before( string $between ): string {
		if ( preg_match_all( '/(?:theo|thue|gia|moi|1)\s+(ngay|tuan|thang)(?![\p{L}\p{N}])/u', $between, $m ) ) {
			return self::period_key( (string) end( $m[1] ) );
		}
		return '';
	}

	/**
	 * Map folded period word to key.
	 *
	 * @param string $w Word.
	 * @return string
	 */
	private static function period_key( string $w ): string {
		if ( 'ngay' === $w || 'day' === $w ) {
			return 'day';
		}
		if ( 'tuan' === $w || 'week' === $w ) {
			return 'week';
		}
		if ( 'thang' === $w || 'month' === $w ) {
			return 'month';
		}
		return '';
	}

	/**
	 * Vietnamese label of a period.
	 *
	 * @param string $p Period key.
	 * @return string
	 */
	private static function period_label( string $p ): string {
		if ( 'week' === $p ) {
			return __( '/tuần', 'nguyentu-seo-qa-gate' );
		}
		if ( 'month' === $p ) {
			return __( '/tháng', 'nguyentu-seo-qa-gate' );
		}
		return __( '/ngày', 'nguyentu-seo-qa-gate' );
	}

	/**
	 * Format VND.
	 *
	 * @param int $v Amount.
	 * @return string
	 */
	private static function vnd( int $v ): string {
		return number_format( $v, 0, ',', '.' ) . 'đ';
	}

	/**
	 * Format a VND price or range.
	 *
	 * @param int $lo Min.
	 * @param int $hi Max (0 = single price).
	 * @return string
	 */
	private static function vnd_range( int $lo, int $hi ): string {
		if ( $hi > $lo ) {
			return number_format( $lo, 0, ',', '.' ) . '–' . self::vnd( $hi );
		}
		return self::vnd( $lo );
	}

	/**
	 * "HH:MM" to minutes since midnight (-1 when invalid).
	 *
	 * @param string $t Time.
	 * @return int
	 */
	private static function hm_minutes( string $t ): int {
		if ( ! preg_match( '/^(\d{2}):(\d{2})$/', $t, $m ) ) {
			return -1;
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}

	/**
	 * Clock value with an optional day-part word to minutes (-1 when invalid).
	 *
	 * @param string $h    Hour digits.
	 * @param string $mi   Minute digits ('' = 0).
	 * @param string $part Day-part word (lowercase).
	 * @return int
	 */
	private static function clock_minutes( string $h, string $mi, string $part ): int {
		$hour = (int) $h;
		$min  = '' === $mi ? 0 : (int) $mi;
		if ( $hour > 24 || $min > 59 || ( 24 === $hour && $min > 0 ) ) {
			return -1;
		}
		$pm = array( 'chiều', 'chieu', 'tối', 'đêm', 'dem', 'pm', 'p.m.' );
		if ( in_array( $part, $pm, true ) && $hour < 12 ) {
			$hour += 12;
		} elseif ( in_array( $part, array( 'sáng', 'sang', 'am', 'a.m.' ), true ) && 12 === $hour ) {
			$hour = 0;
		}
		return $hour * 60 + $min;
	}

	/**
	 * Paragraph spans in document text: [start, end, text, index].
	 *
	 * @param Document $d    Document.
	 * @param string   $text Text.
	 * @return array
	 */
	private static function paragraph_spans( Document $d, string $text ): array {
		$spans  = array();
		$cursor = 0;
		foreach ( $d->paragraphs() as $p ) {
			$pt = (string) ( $p['text'] ?? '' );
			if ( '' === $pt ) {
				continue;
			}
			$pos = mb_strpos( $text, $pt, $cursor, 'UTF-8' );
			if ( false === $pos ) {
				continue;
			}
			$len     = mb_strlen( $pt, 'UTF-8' );
			$spans[] = array( $pos, $pos + $len, $pt, (int) $p['index'] );
			$cursor  = $pos + $len;
		}
		return $spans;
	}

	/**
	 * Span containing an offset.
	 *
	 * @param array $spans  Spans.
	 * @param int   $offset Char offset.
	 * @return array|null
	 */
	private static function span_for( array $spans, int $offset ): ?array {
		foreach ( $spans as $sp ) {
			if ( $offset >= $sp[0] && $offset < $sp[1] ) {
				return $sp;
			}
		}
		return null;
	}

	/**
	 * Expand common address abbreviations.
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function expand_abbr( string $s ): string {
		$r = preg_replace(
			array( '/(?<!\p{L})p\.\s*/iu', '/(?<!\p{L})ng\.\s*/iu', '/(?<!\p{L})đ\.\s*/iu' ),
			array( 'phố ', 'ngõ ', 'đường ' ),
			$s
		);
		return null === $r ? $s : $r;
	}
}
