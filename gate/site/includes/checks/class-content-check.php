<?php
/**
 * Content quality check (criterion "content_quality", 5 PHP points).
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
 * Placeholders 2, shortcodes 1, HTML 1, repeated paragraphs 1; keyword stuffing penalty; language check.
 * Image placeholders are never reported.
 */
final class Content_Check extends Check {

	const MAX = 5.0;

	/**
	 * Placeholder / AI leftover patterns (case-insensitive, unicode).
	 * Ambiguous Vietnamese phrases ("tôi là ai" = "who am I") require an upper-case "AI".
	 */
	private const PATTERNS = array(
		'/lorem\s+ipsum/iu',
		'/(?<![\p{L}\p{N}])(?:TODO|TBD)(?![\p{L}\p{N}])/iu',
		'/\{\{[^{}\n]{0,120}\}\}/u',
		'/\[\[[^\[\]\n]{0,120}\]\]/u',
		'/\[insert[^\]\n]{0,120}\]/iu',
		'/(?<![\p{L}\p{N}])as an ai(?![\p{L}\p{N}])/iu',
		'/(?<![\p{L}\p{N}])(?:tôi|mình|em)\s+(?:chỉ\s+)?là\s+một\s+(?:mô hình|trợ lý)\s+(?:(?-i:AI)|ngôn ngữ)(?![\p{L}\p{N}])/iu',
		'/(?<![\p{L}\p{N}])tôi\s+là\s+(?:một\s+)?(?-i:AI)(?![\p{L}\p{N}])/iu',
		'/here is (?:the|your) article/iu',
		'/ghi chú cho biên tập/iu',
		'/note to editor/iu',
		'/(?<![\p{L}\p{N}])x{3,}(?![\p{L}\p{N}])/iu',
		'/\(cần bổ sung\)/iu',
		'/\[cần bổ sung[^\]\n]{0,120}\]/iu',
	);

	/**
	 * Image placeholder words: matches containing them are ignored (SPEC rule 1).
	 */
	private const IMAGE_WORDS = '/(hình|ảnh|image|img|photo|picture| alt|gallery|banner|thumbnail)/iu';

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'content_quality';
	}

	/**
	 * Max PHP points.
	 *
	 * @return float
	 */
	public static function max_points(): float {
		return self::MAX;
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
		$r     = $this->result();
		$text  = $d->text();
		$paras = $d->paragraphs();

		$this->check_placeholders( $r, $text, $paras );
		$this->check_shortcodes( $r, $d );
		$this->check_html( $r, $d );
		$this->check_repeated( $r, $paras );
		$this->check_density( $r, $s, $d );
		$this->check_thin( $r, $d );
		$this->check_language( $r, $s, $d, $c );

		return $r;
	}

	/**
	 * Placeholders and AI leftovers (2 points).
	 *
	 * @param Check_Result $r     Result.
	 * @param string       $text  Visible text.
	 * @param array        $paras Paragraphs.
	 */
	private function check_placeholders( Check_Result $r, string $text, array $paras ): void {
		$found = array();
		if ( '' !== $text ) {
			foreach ( self::PATTERNS as $re ) {
				if ( ! @preg_match_all( $re, $text, $m ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					continue;
				}
				foreach ( $m[0] as $hit ) {
					if ( preg_match( self::IMAGE_WORDS, $hit ) ) {
						continue;
					}
					$found[] = $hit;
				}
			}
		}
		// AI preamble leftovers at the start of a paragraph.
		foreach ( $paras as $p ) {
			$pt = (string) $p['text'];
			// A paragraph that starts with an AI preamble ("Dưới đây là bài viết ...") is a leftover (error, never critical).
			if ( preg_match( '/^\s*(?:dưới đây là|sau đây là)\s+(?:một\s+)?bài viết/iu', $pt ) ) {
				$found[] = mb_substr( $pt, 0, 80, 'UTF-8' );
			}
		}

		if ( empty( $found ) ) {
			$r->add( 'placeholders', 2, 2 );
			return;
		}
		$r->add( 'placeholders', 0, 2 );
		$n = 0;
		foreach ( $found as $hit ) {
			++$n;
			if ( $n > 10 ) {
				break;
			}
			$r->issue(
				$this->issue(
					'PLACEHOLDER',
					'error',
					array(
						'message'  => __( 'Nội dung còn chữ giữ chỗ / dấu vết AI chưa được biên tập.', 'nguyentu-seo-qa-gate' ),
						'where'    => self::find_paragraph( $paras, $hit ),
						'current'  => mb_substr( $hit, 0, 120, 'UTF-8' ),
						'required' => __( 'Không có chữ giữ chỗ hoặc câu dẫn của AI', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Xóa hoặc thay bằng nội dung thật, đã kiểm chứng; bỏ các câu dẫn như "Dưới đây là bài viết...", ghi chú biên tập.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}
	}

	/**
	 * Broken shortcodes (1 point, -0.5 each).
	 *
	 * @param Check_Result $r Result.
	 * @param Document     $d Document.
	 */
	private function check_shortcodes( Check_Result $r, Document $d ): void {
		$tokens  = $d->shortcode_tokens();
		$closing = array();
		foreach ( $tokens as $t ) {
			if ( ! empty( $t['closing'] ) ) {
				$closing[ $t['tag'] ] = true;
			}
		}
		$broken = array();
		foreach ( $tokens as $t ) {
			$tag = (string) $t['tag'];
			if ( isset( $broken[ $tag ] ) || preg_match( '/(gallery|image|img|photo|caption|picture)/i', $tag ) ) {
				continue;
			}
			if ( function_exists( 'shortcode_exists' ) && shortcode_exists( $tag ) ) {
				continue;
			}
			$suspicious = false !== strpos( $tag, '_' ) || false !== strpos( $tag, '-' ) || isset( $closing[ $tag ] );
			if ( $suspicious ) {
				$broken[ $tag ] = (string) $t['raw'];
			}
		}
		$pts = max( 0.0, 1.0 - 0.5 * count( $broken ) );
		$r->add( 'shortcodes', $pts, 1 );
		foreach ( array_slice( $broken, 0, 10, true ) as $tag => $raw ) {
			$r->issue(
				$this->issue(
					'SHORTCODE_BROKEN',
					'warning',
					array(
						'message'  => sprintf( __( 'Shortcode [%s] không được đăng ký, sẽ hiển thị nguyên văn cho người đọc.', 'nguyentu-seo-qa-gate' ), $tag ),
						'where'    => 'shortcode:' . $tag,
						'current'  => mb_substr( $raw, 0, 120, 'UTF-8' ),
						'required' => __( 'Shortcode đã đăng ký hoặc xóa bỏ', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Xóa shortcode này hoặc kích hoạt plugin cung cấp nó; kiểm tra lỗi gõ tên shortcode.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}
	}

	/**
	 * HTML errors (1 point).
	 *
	 * @param Check_Result $r Result.
	 * @param Document     $d Document.
	 */
	private function check_html( Check_Result $r, Document $d ): void {
		$errors = $d->html_errors();
		if ( empty( $errors ) ) {
			$r->add( 'html', 1, 1 );
			return;
		}
		$r->add( 'html', 0, 1 );
		$first = $errors[0];
		$r->issue(
			$this->issue(
				'HTML_ERROR',
				'warning',
				array(
					'message'  => sprintf( __( 'Mã HTML của nội dung có %d lỗi cú pháp.', 'nguyentu-seo-qa-gate' ), count( $errors ) ),
					'where'    => 'html:' . (int) $first['line'],
					'current'  => mb_substr( (string) $first['message'], 0, 160, 'UTF-8' ),
					'required' => __( 'HTML hợp lệ, thẻ đóng mở đầy đủ', 'nguyentu-seo-qa-gate' ),
					'fix'      => __( 'Mở tab Văn bản/HTML, sửa thẻ chưa đóng hoặc lồng sai (ví dụ <p> trong <p>, </div> thừa).', 'nguyentu-seo-qa-gate' ),
					'data'     => array( 'errors' => array_slice( $errors, 0, 5 ) ),
				)
			)
		);
	}

	/**
	 * Repeated paragraphs (1 point).
	 *
	 * @param Check_Result $r     Result.
	 * @param array        $paras Paragraphs.
	 */
	private function check_repeated( Check_Result $r, array $paras ): void {
		$seen = array();
		foreach ( $paras as $p ) {
			$norm = Text::lower( Text::normalize_ws( (string) $p['text'] ) );
			if ( mb_strlen( $norm, 'UTF-8' ) < 40 ) {
				continue;
			}
			$seen[ $norm ][] = (int) $p['index'];
		}
		$repeats = array();
		foreach ( $seen as $norm => $idx ) {
			if ( count( $idx ) >= 2 ) {
				$repeats[ $norm ] = $idx;
			}
		}
		if ( empty( $repeats ) ) {
			$r->add( 'repetition', 1, 1 );
			return;
		}
		$r->add( 'repetition', 0, 1 );
		foreach ( array_slice( $repeats, 0, 5, true ) as $norm => $idx ) {
			$r->issue(
				$this->issue(
					'PARAGRAPH_REPEATED',
					'error',
					array(
						'message'  => sprintf( __( 'Đoạn văn bị lặp lại %d lần.', 'nguyentu-seo-qa-gate' ), count( $idx ) ),
						'where'    => implode(
							', ',
							array_map(
								static function ( $i ) {
									return 'p#' . $i;
								},
								$idx
							)
						),
						'current'  => mb_substr( (string) $norm, 0, 120, 'UTF-8' ),
						'required' => __( 'Mỗi đoạn văn chỉ xuất hiện một lần', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Xóa đoạn lặp hoặc viết lại thành nội dung mới bổ sung thông tin khác.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}
	}

	/**
	 * Keyword density penalty.
	 *
	 * @param Check_Result $r Result.
	 * @param Subject      $s Subject.
	 * @param Document     $d Document.
	 */
	private function check_density( Check_Result $r, Subject $s, Document $d ): void {
		$kw = Text::normalize_ws( (string) $s->focus_keyword );
		$wc = $d->word_count();
		if ( '' === $kw || $wc < 50 ) {
			return;
		}
		$count   = Text::count_phrase( $d->text(), $kw );
		$density = $count * 100 / $wc;
		if ( $density <= 3 ) {
			return;
		}
		$r->penalize( 1 );
		$r->issue(
			$this->issue(
				'KW_STUFFING',
				'warning',
				array(
					'message'  => sprintf( __( 'Từ khóa chính xuất hiện %1$d lần / %2$d từ (mật độ %3$s%%), có dấu hiệu nhồi từ khóa.', 'nguyentu-seo-qa-gate' ), $count, $wc, number_format( $density, 1, ',', '.' ) ),
					'where'    => 'content',
					'current'  => number_format( $density, 1, ',', '.' ) . '%',
					'required' => '<= 3%',
					'fix'      => sprintf( __( 'Giảm số lần lặp nguyên cụm "%s", thay bằng từ đồng nghĩa, biến thể hoặc đại từ tự nhiên.', 'nguyentu-seo-qa-gate' ), $kw ),
				)
			)
		);
	}

	/**
	 * Thin content note (no points).
	 *
	 * @param Check_Result $r Result.
	 * @param Document     $d Document.
	 */
	private function check_thin( Check_Result $r, Document $d ): void {
		$wc = $d->word_count();
		if ( $wc >= 300 ) {
			return;
		}
		$r->issue(
			$this->issue(
				'THIN_CONTENT',
				'warning',
				array(
					'message'  => sprintf( __( 'Nội dung khá mỏng (%d từ).', 'nguyentu-seo-qa-gate' ), $wc ),
					'where'    => 'content',
					'current'  => (string) $wc,
					'required' => __( 'Tham khảo 1200–5000 từ tùy search intent', 'nguyentu-seo-qa-gate' ),
					'fix'      => __( 'Bổ sung thông tin hữu ích thật sự: giá, thủ tục, kinh nghiệm thực tế, câu hỏi thường gặp; không viết dài lan man.', 'nguyentu-seo-qa-gate' ),
				)
			)
		);
	}

	/**
	 * Language check (confirmed critical WRONG_LANGUAGE or warning LANGUAGE_MIXED).
	 *
	 * @param Check_Result $r Result.
	 * @param Subject      $s Subject.
	 * @param Document     $d Document.
	 * @param Context      $c Context.
	 */
	private function check_language( Check_Result $r, Subject $s, Document $d, Context $c ): void {
		// Only an explicit language (request, multilingual plugin or setting) may produce a confirmed critical.
		// A language guessed from the WordPress locale is reported as suspected and never blocks.
		$expected = (string) $s->language;
		if ( '' === $expected && $s->post_id && function_exists( 'pll_get_post_language' ) ) {
			$expected = (string) pll_get_post_language( (int) $s->post_id, 'slug' );
		}
		if ( '' === $expected && $s->post_id && has_filter( 'wpml_post_language_details' ) ) {
			$details  = apply_filters( 'wpml_post_language_details', null, (int) $s->post_id );
			$expected = is_array( $details ) && isset( $details['language_code'] ) ? (string) $details['language_code'] : '';
		}
		if ( '' === $expected ) {
			$expected = isset( $c->settings['expected_language'] ) ? (string) $c->settings['expected_language'] : '';
		}
		$explicit = '' !== $expected;
		if ( '' === $expected && function_exists( 'get_locale' ) ) {
			$expected = (string) get_locale();
		}
		$expected = strtolower( substr( $expected, 0, 2 ) );
		$text     = $d->text();
		$wc       = $d->word_count();
		if ( '' === $text || 0 === $wc ) {
			return;
		}
		$ratio = Text::vi_ratio( $text );
		$pct   = number_format( $ratio * 100, 1, ',', '.' ) . '%';

		if ( 'vi' === $expected ) {
			if ( $wc >= 150 && $ratio < 0.01 ) {
				$r->issue(
					$this->issue(
						'WRONG_LANGUAGE',
						'critical',
						array(
							'confirmed' => $explicit,
							'message'   => __( 'Nội dung không phải tiếng Việt trong khi bài cần viết bằng tiếng Việt.', 'nguyentu-seo-qa-gate' ),
							'where'     => 'content',
							'current'   => sprintf( __( 'Tỷ lệ chữ tiếng Việt %s', 'nguyentu-seo-qa-gate' ), $pct ),
							'required'  => __( 'Tiếng Việt có dấu', 'nguyentu-seo-qa-gate' ),
							'fix'       => __( 'Viết lại toàn bộ nội dung bằng tiếng Việt có dấu, đúng chính tả.', 'nguyentu-seo-qa-gate' ),
						)
					)
				);
			} elseif ( $wc >= 50 && $ratio < 0.05 ) {
				$r->issue(
					$this->issue(
						'LANGUAGE_MIXED',
						'warning',
						array(
							'message'  => __( 'Nội dung có nhiều đoạn không dấu hoặc tiếng nước ngoài.', 'nguyentu-seo-qa-gate' ),
							'where'    => 'content',
							'current'  => sprintf( __( 'Tỷ lệ chữ tiếng Việt %s', 'nguyentu-seo-qa-gate' ), $pct ),
							'required' => __( 'Tiếng Việt có dấu nhất quán', 'nguyentu-seo-qa-gate' ),
							'fix'      => __( 'Thêm dấu cho các đoạn viết không dấu và dịch các đoạn tiếng nước ngoài sang tiếng Việt.', 'nguyentu-seo-qa-gate' ),
						)
					)
				);
			}
		} elseif ( 'en' === $expected ) {
			if ( $wc >= 80 && $ratio > 0.08 ) {
				$r->issue(
					$this->issue(
						'WRONG_LANGUAGE',
						'critical',
						array(
							'confirmed' => $explicit,
							'message'   => __( 'Nội dung là tiếng Việt trong khi bài cần viết bằng tiếng Anh.', 'nguyentu-seo-qa-gate' ),
							'where'     => 'content',
							'current'   => sprintf( __( 'Tỷ lệ chữ tiếng Việt %s', 'nguyentu-seo-qa-gate' ), $pct ),
							'required'  => __( 'Tiếng Anh', 'nguyentu-seo-qa-gate' ),
							'fix'       => __( 'Viết lại nội dung bằng tiếng Anh hoặc đặt đúng ngôn ngữ của bài.', 'nguyentu-seo-qa-gate' ),
						)
					)
				);
			} elseif ( $wc >= 50 && $ratio > 0.02 ) {
				$r->issue(
					$this->issue(
						'LANGUAGE_MIXED',
						'warning',
						array(
							'message'  => __( 'Bài tiếng Anh nhưng có khá nhiều đoạn tiếng Việt.', 'nguyentu-seo-qa-gate' ),
							'where'    => 'content',
							'current'  => sprintf( __( 'Tỷ lệ chữ tiếng Việt %s', 'nguyentu-seo-qa-gate' ), $pct ),
							'required' => __( 'Tiếng Anh nhất quán', 'nguyentu-seo-qa-gate' ),
							'fix'      => __( 'Dịch các đoạn tiếng Việt sang tiếng Anh, chỉ giữ tên riêng/địa danh.', 'nguyentu-seo-qa-gate' ),
						)
					)
				);
			}
		}
	}

	/**
	 * Locate the paragraph containing a snippet.
	 *
	 * @param array  $paras Paragraphs.
	 * @param string $hit   Snippet.
	 * @return string
	 */
	private static function find_paragraph( array $paras, string $hit ): string {
		$needle = mb_strtolower( mb_substr( $hit, 0, 60, 'UTF-8' ), 'UTF-8' );
		if ( '' === $needle ) {
			return 'content';
		}
		foreach ( $paras as $p ) {
			if ( false !== mb_strpos( mb_strtolower( (string) $p['text'], 'UTF-8' ), $needle, 0, 'UTF-8' ) ) {
				return 'p#' . (int) $p['index'];
			}
		}
		return 'content';
	}
}
