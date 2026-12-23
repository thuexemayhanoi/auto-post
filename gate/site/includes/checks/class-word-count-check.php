<?php
/**
 * Word count gate for new posts (criterion "content_quality", 0 PHP points).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate\Checks;

use NguyenTu\SeoQaGate\Subject;
use NguyenTu\SeoQaGate\Document;
use NguyenTu\SeoQaGate\Context;
use NguyenTu\SeoQaGate\Check_Result;

defined( 'ABSPATH' ) || exit;

/**
 * New (non-legacy) posts of an enforced post type must have MIN..MAX words.
 * Outside that range: confirmed critical WORD_COUNT_OUT_OF_RANGE (blocks only in critical_only/strict).
 * Legacy posts and post types outside enforced_post_types are never checked. Awards no points.
 */
final class Word_Count_Check extends Check {

	const MIN = 1500;
	const MAX = 5000;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'content_quality';
	}

	/**
	 * Max PHP points (none: this check only gates).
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
		if ( $c->legacy || ! in_array( (string) $s->post_type, self::array_setting( $c, 'enforced_post_types' ), true ) ) {
			return $r;
		}

		$wc = $d->word_count();
		if ( $wc >= self::MIN && $wc <= self::MAX ) {
			return $r;
		}

		$short = $wc < self::MIN;
		$r->issue(
			$this->issue(
				'WORD_COUNT_OUT_OF_RANGE',
				'critical',
				array(
					'confirmed' => true,
					'message'   => $short
						/* translators: 1: word count, 2: minimum. */
						? sprintf( __( 'Bài viết chỉ có %1$d từ, chưa đủ mức tối thiểu %2$d từ để qua cổng.', 'nguyentu-seo-qa-gate' ), $wc, self::MIN )
						/* translators: 1: word count, 2: maximum. */
						: sprintf( __( 'Bài viết dài %1$d từ, vượt mức tối đa %2$d từ để qua cổng.', 'nguyentu-seo-qa-gate' ), $wc, self::MAX ),
					'where'     => 'content',
					'current'   => (string) $wc,
					/* translators: 1: minimum, 2: maximum. */
					'required'  => sprintf( __( '%1$d–%2$d từ', 'nguyentu-seo-qa-gate' ), self::MIN, self::MAX ),
					'fix'       => $short
						? __( 'Bổ sung nội dung hữu ích thật sự (giá, thủ tục, kinh nghiệm thực tế, câu hỏi thường gặp) cho đủ số từ; không viết lan man để kéo dài.', 'nguyentu-seo-qa-gate' )
						: __( 'Cắt bớt phần lặp ý, lan man, hoặc tách thành bài riêng và liên kết nội bộ sang bài đó.', 'nguyentu-seo-qa-gate' ),
					'data'      => array(
						'words' => $wc,
						'min'   => self::MIN,
						'max'   => self::MAX,
					),
				)
			)
		);

		return $r;
	}
}
