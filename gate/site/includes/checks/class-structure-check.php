<?php
/**
 * Heading structure check (criterion "structure", 5 PHP points).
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
 * H1 count 1, no skipped levels 1, enough H2 1, no empty headings 1, no long headings 1.
 */
final class Structure_Check extends Check {

	const MAX = 5.0;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'structure';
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
		$r        = $this->result();
		$headings = $d->headings();
		$expected = max( 0, self::int_setting( $c, 'content_h1_expected', 0 ) );

		// H1 count (1).
		$h1 = 0;
		$h2 = 0;
		foreach ( $headings as $h ) {
			if ( 1 === (int) $h['level'] ) {
				++$h1;
			} elseif ( 2 === (int) $h['level'] ) {
				++$h2;
			}
		}
		if ( $h1 === $expected ) {
			$r->add( 'h1', 1, 1 );
		} else {
			$r->add( 'h1', 0, 1 );
			$r->issue(
				$this->issue(
					'CONTENT_H1',
					'warning',
					array(
						'message'  => 0 === $expected
							? sprintf( __( 'Nội dung có %d thẻ H1 trong khi theme đã in tiêu đề bài làm H1.', 'nguyentu-seo-qa-gate' ), $h1 )
							: sprintf( __( 'Nội dung có %1$d thẻ H1, yêu cầu %2$d.', 'nguyentu-seo-qa-gate' ), $h1, $expected ),
						'where'    => 'h1',
						'current'  => (string) $h1,
						'required' => (string) $expected,
						'fix'      => 0 === $expected
							? __( 'Đổi các thẻ H1 trong nội dung thành H2 (hoặc H3 nếu là mục con).', 'nguyentu-seo-qa-gate' )
							: __( 'Điều chỉnh để nội dung có đúng số thẻ H1 yêu cầu; các mục còn lại dùng H2/H3.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		// Skipped levels (1). The theme title acts as level 1.
		$prev  = 1;
		$skips = 0;
		foreach ( $headings as $h ) {
			$lvl = (int) $h['level'];
			if ( $lvl > $prev + 1 ) {
				++$skips;
				if ( $skips <= 5 ) {
					$r->issue(
						$this->issue(
							'HEADING_SKIP',
							'warning',
							array(
								'message'  => sprintf( __( 'Nhảy cấp tiêu đề từ H%1$d xuống H%2$d.', 'nguyentu-seo-qa-gate' ), $prev, $lvl ),
								'where'    => 'h#' . (int) $h['index'],
								'current'  => 'H' . $lvl . ': ' . mb_substr( (string) $h['text'], 0, 80, 'UTF-8' ),
								'required' => 'H' . ( $prev + 1 ) . ' ' . __( 'hoặc cao hơn', 'nguyentu-seo-qa-gate' ),
								'fix'      => sprintf( __( 'Đổi tiêu đề này thành H%d hoặc thêm tiêu đề cấp trung gian phù hợp.', 'nguyentu-seo-qa-gate' ), $prev + 1 ),
							)
						)
					);
				}
			}
			$prev = $lvl;
		}
		$r->add( 'hierarchy', 0 === $skips ? 1 : 0, 1 );

		// Enough H2 for long content (1).
		$wc = $d->word_count();
		if ( $wc >= 600 && $h2 < 2 ) {
			$r->add( 'h2_count', 0, 1 );
			$r->issue(
				$this->issue(
					'FEW_H2',
					'warning',
					array(
						'message'  => sprintf( __( 'Bài %1$d từ nhưng chỉ có %2$d thẻ H2.', 'nguyentu-seo-qa-gate' ), $wc, $h2 ),
						'where'    => 'h2',
						'current'  => (string) $h2,
						'required' => '>= 2',
						'fix'      => __( 'Chia nội dung thành các mục rõ ràng với tiêu đề H2 mô tả từng ý chính (giá, thủ tục, kinh nghiệm, FAQ...).', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		} else {
			$r->add( 'h2_count', 1, 1 );
		}

		// Empty (1) and long (1) headings.
		$empty = 0;
		$long  = 0;
		foreach ( $headings as $h ) {
			$text  = Text::normalize_ws( (string) $h['text'] );
			$where = 'h#' . (int) $h['index'];
			if ( '' === $text ) {
				++$empty;
				if ( $empty <= 5 ) {
					$r->issue(
						$this->issue(
							'HEADING_EMPTY',
							'error',
							array(
								'message'  => sprintf( __( 'Thẻ H%d trống, không có chữ.', 'nguyentu-seo-qa-gate' ), (int) $h['level'] ),
								'where'    => $where,
								'required' => __( 'Tiêu đề có nội dung', 'nguyentu-seo-qa-gate' ),
								'fix'      => __( 'Xóa thẻ tiêu đề trống hoặc nhập nội dung mô tả mục bên dưới.', 'nguyentu-seo-qa-gate' ),
							)
						)
					);
				}
				continue;
			}
			$len = Text::length( $text );
			if ( $len > 120 ) {
				++$long;
				if ( $long <= 5 ) {
					$r->issue(
						$this->issue(
							'HEADING_LONG',
							'warning',
							array(
								'message'  => sprintf( __( 'Tiêu đề H%1$d quá dài (%2$d ký tự).', 'nguyentu-seo-qa-gate' ), (int) $h['level'], $len ),
								'where'    => $where,
								'current'  => mb_substr( $text, 0, 120, 'UTF-8' ),
								'required' => '<= 120 ' . __( 'ký tự', 'nguyentu-seo-qa-gate' ),
								'fix'      => __( 'Rút gọn tiêu đề thành một cụm ngắn nêu ý chính; chuyển phần giải thích xuống đoạn văn.', 'nguyentu-seo-qa-gate' ),
							)
						)
					);
				}
			}
		}
		$r->add( 'no_empty', 0 === $empty ? 1 : 0, 1 );
		$r->add( 'no_long', 0 === $long ? 1 : 0, 1 );

		return $r;
	}
}
