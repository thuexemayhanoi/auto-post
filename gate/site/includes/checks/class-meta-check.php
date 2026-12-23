<?php
/**
 * Meta description check (criterion "meta", 6 PHP points).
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
 * Length 2, keyword 2, clean 1, uniqueness 1. Never truncates.
 */
final class Meta_Check extends Check {

	const MAX = 6.0;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'meta';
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
		$raw_meta = (string) $s->meta_description;
		$meta     = Text::normalize_ws( $raw_meta );
		$min      = max( 10, self::int_setting( $c, 'meta_min', 135 ) );
		$max      = max( $min, self::int_setting( $c, 'meta_max', 160 ) );
		$range    = $min . '–' . $max . ' ' . __( 'ký tự', 'nguyentu-seo-qa-gate' );

		if ( '' === $meta ) {
			$r->add( 'length', 0, 2 );
			$r->add( 'keyword', 0, 2 );
			$r->add( 'clean', 0, 1 );
			$r->add( 'unique', 0, 1 );
			$r->issue(
				$this->issue(
					'META_EMPTY',
					'error',
					array(
						'message'  => __( 'Chưa có meta description.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'meta',
						'current'  => '0',
						'required' => $range,
						'fix'      => __( 'Viết meta description riêng: tóm tắt lợi ích chính, chứa từ khóa chính và một lời kêu gọi hành động (ví dụ: gọi/Zalo đặt xe).', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
			return $r;
		}

		// Length (2).
		$len = Text::length( $meta );
		if ( $len >= $min && $len <= $max ) {
			$r->add( 'length', 2, 2 );
		} else {
			$short = $len < $min;
			$off   = $short ? $min - $len : $len - $max;
			$r->add( 'length', $off <= 10 ? 1 : 0, 2 );
			$r->issue(
				$this->issue(
					'META_LENGTH',
					'warning',
					array(
						'message'  => $short
							? sprintf( __( 'Meta description quá ngắn (%1$d ký tự, thiếu %2$d ký tự).', 'nguyentu-seo-qa-gate' ), $len, $off )
							: sprintf( __( 'Meta description quá dài (%1$d ký tự, thừa %2$d ký tự), Google có thể cắt bớt.', 'nguyentu-seo-qa-gate' ), $len, $off ),
						'where'    => 'meta',
						'current'  => $len . ' ' . __( 'ký tự', 'nguyentu-seo-qa-gate' ),
						'required' => $range,
						'fix'      => $short
							? __( 'Bổ sung lợi ích cụ thể (giá, giao xe, thủ tục) và lời kêu gọi hành động để đạt độ dài khuyến nghị.', 'nguyentu-seo-qa-gate' )
							: __( 'Viết lại meta gọn hơn, giữ thông tin quan trọng và từ khóa ở nửa đầu; không cắt cụt câu.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		// Keyword (2).
		$kw = Text::normalize_ws( (string) $s->focus_keyword );
		if ( '' === $kw ) {
			$r->add( 'keyword', 0, 2 );
		} elseif ( Text::contains_phrase( $meta, $kw ) ) {
			$r->add( 'keyword', 2, 2 );
		} else {
			$r->add( 'keyword', 0, 2 );
			$r->issue(
				$this->issue(
					'META_KW_MISSING',
					'warning',
					array(
						'message'  => __( 'Meta description không chứa từ khóa chính.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'meta',
						'current'  => $meta,
						'required' => $kw,
						'fix'      => sprintf( __( 'Viết lại meta có chứa tự nhiên cụm "%s", tốt nhất trong câu đầu.', 'nguyentu-seo-qa-gate' ), $kw ),
					)
				)
			);
		}

		// Clean: no HTML tags, no %% leftovers (1).
		$has_html = 1 === preg_match( '#<\s*/?\s*[a-z!][^>]*>#i', $raw_meta ) || 1 === preg_match( '#<\s*/?\s*[a-z!][^>]*>#i', $meta );
		$has_vars = false !== strpos( $raw_meta, '%%' ) || false !== strpos( $meta, '%%' );
		if ( ! $has_html && ! $has_vars ) {
			$r->add( 'clean', 1, 1 );
		} else {
			$r->add( 'clean', 0, 1 );
			$r->issue(
				$this->issue(
					'META_HTML',
					'error',
					array(
						'message'  => $has_vars
							? __( 'Meta description còn biến mẫu %%...%% chưa được thay thế.', 'nguyentu-seo-qa-gate' )
							: __( 'Meta description chứa thẻ HTML.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'meta',
						'current'  => mb_substr( $meta, 0, 160, 'UTF-8' ),
						'required' => __( 'Văn bản thuần, không HTML, không %%biến%%', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Viết meta description bằng văn bản thuần, xóa thẻ HTML và biến mẫu, nhập trực tiếp nội dung cụ thể.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		// Uniqueness (1).
		$dups = array();
		try {
			$hash = sha1( Text::lower( Text::normalize_ws( $meta ) ) );
			$dups = self::other_rows( Index::find_by_meta_hash( $hash, $c->exclude_id ), $c->exclude_id );
		} catch ( \Throwable $e ) {
			$dups = array();
		}
		if ( empty( $dups ) ) {
			$r->add( 'unique', 1, 1 );
		} else {
			$r->add( 'unique', 0, 1 );
			foreach ( $dups as $row ) {
				$r->conflict( $row['post_id'], $row['url'], 'meta_duplicate' );
			}
			$r->issue(
				$this->issue(
					'META_DUPLICATE',
					'error',
					array(
						'message'  => sprintf( __( 'Meta description trùng hoàn toàn với %d bài đã xuất bản.', 'nguyentu-seo-qa-gate' ), count( $dups ) ),
						'where'    => 'meta',
						'current'  => mb_substr( $meta, 0, 160, 'UTF-8' ),
						'required' => __( 'Meta description duy nhất', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Viết meta riêng cho bài này, nêu điểm khác biệt cụ thể so với các bài trùng.', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'urls' => self::row_urls( $dups ) ),
					)
				)
			);
		}

		return $r;
	}
}
