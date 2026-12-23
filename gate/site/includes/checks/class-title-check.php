<?php
/**
 * SEO title check (criterion "title", 6 PHP points).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate\Checks;

use NguyenTu\SeoQaGate\Subject;
use NguyenTu\SeoQaGate\Document;
use NguyenTu\SeoQaGate\Context;
use NguyenTu\SeoQaGate\Check_Result;
use NguyenTu\SeoQaGate\Text;
use NguyenTu\SeoQaGate\Index;

defined( 'ABSPATH' ) || exit;

/**
 * Length 2, keyword 2, keyword position 1, uniqueness 1. Never truncates.
 */
final class Title_Check extends Check {

	const MAX = 6.0;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'title';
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
		$raw   = '' !== trim( (string) $s->seo_title_resolved ) ? (string) $s->seo_title_resolved : (string) $s->title;
		$title = Text::normalize_ws( $raw );
		$min   = max( 10, self::int_setting( $c, 'title_min', 50 ) );
		$max   = max( $min, self::int_setting( $c, 'title_max', 66 ) );
		$len   = Text::length( $title );
		$range = $min . '–' . $max . ' ' . __( 'ký tự', 'nguyentu-seo-qa-gate' );

		// Length (2).
		if ( 0 === $len ) {
			$r->add( 'length', 0, 2 );
			$r->issue(
				$this->issue(
					'TITLE_EMPTY',
					'error',
					array(
						'message'  => __( 'Tiêu đề SEO đang trống.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'title',
						'current'  => '0',
						'required' => $range,
						'fix'      => __( 'Nhập tiêu đề SEO chứa từ khóa chính, nêu rõ dịch vụ/địa điểm và lợi ích chính.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		} elseif ( $len >= $min && $len <= $max ) {
			$r->add( 'length', 2, 2 );
		} else {
			$off   = $len < $min ? $min - $len : $len - $max;
			$short = $len < $min;
			$r->add( 'length', $off <= 5 ? 1 : 0, 2 );
			$r->issue(
				$this->issue(
					'TITLE_LENGTH',
					'warning',
					array(
						'message'  => $short
							? sprintf( __( 'Tiêu đề SEO quá ngắn (%1$d ký tự, thiếu %2$d ký tự).', 'nguyentu-seo-qa-gate' ), $len, $off )
							: sprintf( __( 'Tiêu đề SEO quá dài (%1$d ký tự, thừa %2$d ký tự), có thể bị Google cắt.', 'nguyentu-seo-qa-gate' ), $len, $off ),
						'where'    => 'title',
						'current'  => $len . ' ' . __( 'ký tự', 'nguyentu-seo-qa-gate' ),
						'required' => $range,
						'fix'      => $short
							? __( 'Bổ sung địa điểm, lợi ích hoặc điểm khác biệt (ví dụ: giá, giao xe tận nơi) để tiêu đề đạt độ dài khuyến nghị.', 'nguyentu-seo-qa-gate' )
							: __( 'Viết lại tiêu đề gọn hơn: bỏ từ thừa, giữ từ khóa chính ở đầu; không cắt cụt giữa chừng.', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'title' => $title ),
					)
				)
			);
		}

		// Keyword presence (2) and position (1).
		$kw = Text::normalize_ws( (string) $s->focus_keyword );
		if ( '' === $kw ) {
			$r->add( 'keyword', 0, 2 );
			$r->add( 'kw_position', 0, 1 );
			$r->issue(
				$this->issue(
					'FOCUS_KW_MISSING',
					'warning',
					array(
						'message' => __( 'Chưa khai báo từ khóa chính (focus keyword).', 'nguyentu-seo-qa-gate' ),
						'where'   => 'focus_keyword',
						'fix'     => __( 'Nhập 1 từ khóa chính đúng search intent của bài trong ô Focus keyphrase của plugin SEO.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		} elseif ( '' !== $title && Text::contains_phrase( $title, $kw ) ) {
			$r->add( 'keyword', 2, 2 );
			$ft  = Text::fold( $title );
			$fk  = Text::fold( $kw );
			$pos = ( '' !== $fk ) ? strpos( ' ' . $ft . ' ', ' ' . $fk . ' ' ) : false;
			$tl  = max( 1, strlen( $ft ) );
			if ( false === $pos || $pos <= 0.6 * $tl ) {
				$r->add( 'kw_position', 1, 1 );
			} else {
				$r->add( 'kw_position', 0, 1 );
				$r->issue(
					$this->issue(
						'TITLE_KW_POSITION',
						'warning',
						array(
							'message'  => __( 'Từ khóa chính nằm ở cuối tiêu đề SEO.', 'nguyentu-seo-qa-gate' ),
							'where'    => 'title',
							'current'  => $title,
							'required' => __( 'Từ khóa nằm trong 60% đầu tiêu đề', 'nguyentu-seo-qa-gate' ),
							'fix'      => sprintf( __( 'Đưa cụm "%s" lên gần đầu tiêu đề, phần thương hiệu/lợi ích để phía sau.', 'nguyentu-seo-qa-gate' ), $kw ),
						)
					)
				);
			}
			$count = Text::count_phrase( $title, $kw );
			if ( $count >= 2 ) {
				$r->penalize( 1 );
				$r->issue(
					$this->issue(
						'TITLE_STUFFING',
						'warning',
						array(
							'message'  => sprintf( __( 'Từ khóa chính lặp %d lần trong tiêu đề SEO (nhồi từ khóa).', 'nguyentu-seo-qa-gate' ), $count ),
							'where'    => 'title',
							'current'  => (string) $count,
							'required' => '1',
							'fix'      => __( 'Giữ từ khóa chính 1 lần, thay lần lặp bằng từ đồng nghĩa hoặc lợi ích cụ thể.', 'nguyentu-seo-qa-gate' ),
						)
					)
				);
			}
		} else {
			$r->add( 'keyword', 0, 2 );
			$r->add( 'kw_position', 0, 1 );
			$r->issue(
				$this->issue(
					'TITLE_KW_MISSING',
					'warning',
					array(
						'message'  => __( 'Tiêu đề SEO không chứa từ khóa chính.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'title',
						'current'  => $title,
						'required' => $kw,
						'fix'      => sprintf( __( 'Viết lại tiêu đề SEO có chứa nguyên cụm "%s", ưu tiên đặt ở đầu.', 'nguyentu-seo-qa-gate' ), $kw ),
					)
				)
			);
		}

		// Uniqueness (1).
		$dups = array();
		if ( '' !== $title ) {
			try {
				$dups = self::other_rows( Index::find_by_title_norm( Index::title_norm( $title ), $c->exclude_id ), $c->exclude_id );
			} catch ( \Throwable $e ) {
				$dups = array();
			}
		}
		if ( empty( $dups ) ) {
			$r->add( 'unique', 1, 1 );
		} else {
			$r->add( 'unique', 0, 1 );
			foreach ( $dups as $row ) {
				$r->conflict( $row['post_id'], $row['url'], 'title_duplicate' );
			}
			$urls = self::row_urls( $dups );
			$r->issue(
				$this->issue(
					'TITLE_DUPLICATE',
					'error',
					array(
						'message'  => sprintf( __( 'Tiêu đề SEO trùng hoàn toàn với %d bài đã xuất bản.', 'nguyentu-seo-qa-gate' ), count( $dups ) ),
						'where'    => 'title',
						'current'  => $title,
						'required' => __( 'Tiêu đề duy nhất trên toàn site', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Viết tiêu đề khác biệt thể hiện góc nhìn/ý định tìm kiếm riêng của bài này (địa điểm, loại xe, đối tượng...).', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'urls' => $urls ),
					)
				)
			);
		}

		// Pixel width: reference note only.
		if ( '' !== $title ) {
			$px = Text::pixel_width( $title );
			if ( $px < 580 || $px > 600 ) {
				$r->issue(
					$this->issue(
						'TITLE_PIXEL_WIDTH',
						'info',
						array(
							'message'  => sprintf( __( 'Độ rộng ước tính của tiêu đề trên Google khoảng %dpx (chỉ tham khảo).', 'nguyentu-seo-qa-gate' ), $px ),
							'where'    => 'title',
							'current'  => $px . 'px',
							'required' => '580–600px',
							'fix'      => $px > 600
								? __( 'Cân nhắc rút gọn bằng cách viết lại (không cắt cụt), ưu tiên chữ thường thay vì viết hoa.', 'nguyentu-seo-qa-gate' )
								: __( 'Có thể bổ sung lợi ích ngắn để tận dụng không gian hiển thị.', 'nguyentu-seo-qa-gate' ),
						)
					)
				);
			}
		}

		return $r;
	}
}
