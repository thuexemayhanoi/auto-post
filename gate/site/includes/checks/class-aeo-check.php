<?php
/**
 * AEO/GEO check (criterion "aeo_geo", 2 PHP points).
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
 * FAQ section 1, direct answer in the first paragraph 1.
 */
final class Aeo_Check extends Check {

	const MAX = 2.0;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'aeo_geo';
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
		$r = $this->result();

		// FAQ section (1).
		$faq       = false;
		$questions = 0;
		foreach ( $d->headings() as $h ) {
			$t = (string) $h['text'];
			if ( preg_match( '/(faq|câu hỏi thường gặp|hỏi\s*(?:&|và|-|–)?\s*đáp)/iu', $t ) ) {
				$faq = true;
				break;
			}
			if ( preg_match( '/[?？]\s*$/u', $t ) ) {
				++$questions;
			}
		}
		if ( $faq || $questions >= 2 ) {
			$r->add( 'faq', 1, 1 );
		} else {
			$r->add( 'faq', 0, 1 );
			$r->issue(
				$this->issue(
					'FAQ_MISSING',
					'info',
					array(
						'message'  => __( 'Bài chưa có mục câu hỏi thường gặp (FAQ).', 'nguyentu-seo-qa-gate' ),
						'where'    => 'headings',
						'required' => __( 'Mục "Câu hỏi thường gặp" hoặc >= 2 tiêu đề dạng câu hỏi', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Thêm mục H2 "Câu hỏi thường gặp" với 3–5 câu hỏi thực tế của khách (giấy tờ, đặt cọc, giao xe...) và câu trả lời ngắn gọn.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		// Direct answer (1).
		$first = $d->first_paragraph_text();
		$wc    = Text::word_count( $first );
		$ok    = false;
		if ( '' !== $first && $wc >= 25 && $wc <= 90 ) {
			$text   = $d->text();
			$needle = mb_substr( $first, 0, 40, 'UTF-8' );
			$pos    = mb_strpos( $text, $needle, 0, 'UTF-8' );
			$before = false === $pos ? 0 : Text::word_count( mb_substr( $text, 0, (int) $pos, 'UTF-8' ) );
			$ok     = false !== $pos && ( $before + $wc ) <= 150;
		}
		if ( $ok ) {
			$r->add( 'direct_answer', 1, 1 );
		} else {
			$r->add( 'direct_answer', 0, 1 );
			$r->issue(
				$this->issue(
					'DIRECT_ANSWER',
					'info',
					array(
						'message'  => __( 'Đoạn mở đầu chưa trả lời trực tiếp, ngắn gọn câu hỏi chính của người tìm kiếm.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'p#1',
						'current'  => sprintf( __( '%d từ', 'nguyentu-seo-qa-gate' ), $wc ),
						'required' => __( 'Đoạn đầu 25–90 từ, nằm trong 150 từ đầu tiên', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Mở bài bằng 1 đoạn 25–90 từ trả lời thẳng vào ý chính (ví dụ: giá thuê, cách thuê, điều kiện) trước khi đi vào chi tiết.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		return $r;
	}
}
