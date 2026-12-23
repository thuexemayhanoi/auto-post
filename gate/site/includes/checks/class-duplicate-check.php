<?php
/**
 * Duplicate / cannibalization check (criterion uniqueness, 6 PHP points).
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
 * Parts: exact 3, near 2, focus 1.
 */
final class Duplicate_Check extends Check {

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'uniqueness';
	}

	/**
	 * PHP max points.
	 *
	 * @return float
	 */
	public static function max_points(): float {
		return 6.0;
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
		$r       = $this->result();
		$exclude = $c->exclude_id;
		$text    = $d->text();
		$words   = $d->word_count();

		$exact = 3.0;
		$near  = 2.0;
		$focus = 1.0;

		$copied     = false;
		$index_fail = false;

		// Exact copy.
		if ( $words >= 80 ) {
			$sha = sha1( Text::fold( $text ) );
			try {
				$rows = self::other_rows( Index::find_by_content_sha( $sha, $exclude ), $exclude );
			} catch ( \Throwable $e ) {
				$rows       = array();
				$index_fail = true;
				$exact      = 0.0;
			}
			if ( ! empty( $rows ) ) {
				$copied = true;
				foreach ( $rows as $row ) {
					$r->conflict( $row['post_id'], $row['url'], 'copied_content' );
				}
				$r->issue(
					$this->issue(
						'COPIED_CONTENT',
						'critical',
						array(
							'confirmed' => true,
							'message'   => __( 'Nội dung trùng khớp hoàn toàn với bài viết khác đã xuất bản.', 'nguyentu-seo-qa-gate' ),
							'where'     => 'content',
							'current'   => implode( ', ', array_slice( self::row_urls( $rows ), 0, 3 ) ),
							'required'  => __( 'Nội dung độc bản', 'nguyentu-seo-qa-gate' ),
							'fix'       => __( 'Viết lại nội dung với góc nhìn, dữ liệu và kinh nghiệm riêng; không sao chép bài đã có. Nếu cùng chủ đề, cập nhật bài cũ thay vì tạo bài mới.', 'nguyentu-seo-qa-gate' ),
							'data'      => array( 'urls' => self::row_urls( $rows ) ),
						)
					)
				);
			}
		}

		// Near duplicate.
		if ( ! $copied && $words >= 150 ) {
			$simhash = Text::simhash( $text );
			$max_h   = self::int_setting( $c, 'near_dup_hamming', 3 );
			try {
				$raw = Index::near_duplicates( $simhash, $exclude, $max_h );
			} catch ( \Throwable $e ) {
				$raw        = array();
				$index_fail = true;
				$near       = 0.0;
			}
			$rows = array();
			if ( is_array( $raw ) ) {
				foreach ( $raw as $row ) {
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
					$rows[] = array(
						'post_id' => $pid,
						'url'     => (string) ( $row['url'] ?? '' ),
						'hamming' => isset( $row['hamming'] ) ? (int) $row['hamming'] : null,
					);
					if ( count( $rows ) >= 10 ) {
						break;
					}
				}
			}
			if ( ! empty( $rows ) ) {
				$near  = 0.0;
				$exact = min( $exact, 1.0 );
				foreach ( $rows as $row ) {
					$r->conflict( $row['post_id'], $row['url'], 'near_duplicate' );
				}
				$r->issue(
					$this->issue(
						'NEAR_DUPLICATE',
						'error',
						array(
							'suspected' => true,
							'message'   => __( 'Nội dung rất giống với bài viết khác (nghi trùng lặp gần).', 'nguyentu-seo-qa-gate' ),
							'where'     => 'content',
							'current'   => implode( ', ', array_slice( self::row_urls( $rows ), 0, 3 ) ),
							'required'  => sprintf(
								/* translators: %d: hamming distance */
								__( 'Khoảng cách simhash > %d', 'nguyentu-seo-qa-gate' ),
								$max_h
							),
							'fix'       => __( 'So sánh với các bài liệt kê; viết lại phần trùng, bổ sung thông tin riêng hoặc gộp ý tưởng vào bài cũ.', 'nguyentu-seo-qa-gate' ),
							'data'      => array( 'matches' => $rows ),
						)
					)
				);
			}
		}

		// Same focus keyword.
		$focus_fold = Text::fold( (string) $s->focus_keyword );
		if ( '' !== $focus_fold ) {
			try {
				$rows = self::other_rows( Index::find_by_focus( $focus_fold, $exclude ), $exclude );
			} catch ( \Throwable $e ) {
				$rows       = array();
				$index_fail = true;
				$focus      = 0.0;
			}
			if ( ! empty( $rows ) ) {
				$focus = 0.0;
				foreach ( $rows as $row ) {
					$r->conflict( $row['post_id'], $row['url'], 'same_focus_kw' );
				}
				$r->issue(
					$this->issue(
						'SAME_FOCUS_KW',
						'warning',
						array(
							'message'  => __( 'Từ khóa chính đã được dùng ở bài khác: có thể cạnh tranh từ khóa; cần AI/biên tập xác nhận search intent.', 'nguyentu-seo-qa-gate' ),
							'where'    => 'focus_keyword',
							'current'  => (string) $s->focus_keyword,
							'required' => __( 'Mỗi search intent chỉ có 1 URL chính', 'nguyentu-seo-qa-gate' ),
							'fix'      => __( 'Chọn từ khóa/ý định tìm kiếm khác, hoặc liên kết về bài chính thay vì cạnh tranh với nó.', 'nguyentu-seo-qa-gate' ),
							'data'     => array( 'urls' => self::row_urls( $rows ) ),
						)
					)
				);
			}
		}

		// Owner-declared main URL for a keyword.
		$cannibal = false;
		if ( '' !== $focus_fold ) {
			$owner = self::owner_url( self::array_setting( $c, 'keyword_owners' ), $focus_fold );
			if ( '' !== $owner && ! self::is_own_url( $owner, $c, $s ) ) {
				$cannibal = true;
				$owner_id = function_exists( 'url_to_postid' ) ? (int) url_to_postid( $owner ) : 0;
				$r->conflict( $owner_id, $owner, 'keyword_owner' );
				$r->issue(
					$this->issue(
						'INTENT_CANNIBALIZATION',
						'critical',
						array(
							'confirmed' => true,
							'message'   => __( 'Từ khóa chính đã được chỉ định cho một URL chính khác (cannibalization).', 'nguyentu-seo-qa-gate' ),
							'where'     => 'focus_keyword',
							'current'   => (string) $s->focus_keyword,
							'required'  => sprintf(
								/* translators: %s: owner URL */
								__( 'URL chính của từ khóa: %s', 'nguyentu-seo-qa-gate' ),
								$owner
							),
							'fix'       => __( 'Đổi sang từ khóa/ý định tìm kiếm phụ khác và thêm 1 liên kết ngữ cảnh về URL chính; không nhắm cùng từ khóa.', 'nguyentu-seo-qa-gate' ),
							'data'      => array( 'owner_url' => $owner ),
						)
					)
				);
			}
		}

		if ( $copied || $cannibal ) {
			$exact = 0.0;
			$near  = 0.0;
			$focus = 0.0;
		}

		if ( $index_fail ) {
			$r->issue(
				$this->issue(
					'INDEX_UNAVAILABLE',
					'info',
					array(
						'message' => __( 'Không đọc được chỉ mục SEO; phần kiểm tra trùng lặp tương ứng không được cộng điểm.', 'nguyentu-seo-qa-gate' ),
						'fix'     => __( 'Kiểm tra lại sau hoặc chạy "Lập chỉ mục" trong trang Tổng quan.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		$r->add( 'exact', $exact, 3.0 );
		$r->add( 'near', $near, 2.0 );
		$r->add( 'focus', $focus, 1.0 );
		return $r;
	}

	/**
	 * Owner URL for a folded keyword (list of {keyword,url} or map keyword => url).
	 *
	 * @param array  $owners     Setting.
	 * @param string $focus_fold Folded focus keyword.
	 * @return string
	 */
	private static function owner_url( array $owners, string $focus_fold ): string {
		foreach ( $owners as $k => $v ) {
			if ( is_array( $v ) ) {
				$kw  = (string) ( $v['keyword'] ?? '' );
				$url = (string) ( $v['url'] ?? '' );
			} else {
				$kw  = is_string( $k ) ? $k : '';
				$url = is_string( $v ) ? $v : '';
			}
			if ( '' !== $kw && '' !== trim( $url ) && Text::fold( $kw ) === $focus_fold ) {
				return trim( $url );
			}
		}
		return '';
	}

	/**
	 * Whether the owner URL is this post.
	 *
	 * @param string  $owner Owner URL.
	 * @param Context $c     Context.
	 * @param Subject $s     Subject.
	 * @return bool
	 */
	private static function is_own_url( string $owner, Context $c, Subject $s ): bool {
		$perma = '' !== $c->permalink ? $c->permalink : $s->permalink;
		if ( '' !== $perma && self::url_key( $owner ) === self::url_key( $perma ) ) {
			return true;
		}
		if ( null !== $c->exclude_id && $c->exclude_id > 0 && function_exists( 'url_to_postid' ) ) {
			return (int) url_to_postid( $owner ) === (int) $c->exclude_id;
		}
		return false;
	}

	/**
	 * Host without www + lowercase path without trailing slash.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function url_key( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( '/' === $url[0] && 0 !== strpos( $url, '//' ) && function_exists( 'home_url' ) ) {
			$url = home_url( $url );
		}
		$p = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $p ) ) {
			return strtolower( rtrim( $url, '/' ) );
		}
		$host = strtolower( (string) ( $p['host'] ?? '' ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host . strtolower( rtrim( rawurldecode( (string) ( $p['path'] ?? '' ) ), '/' ) );
	}
}
