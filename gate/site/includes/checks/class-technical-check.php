<?php
/**
 * Technical SEO check (criterion technical, 5 PHP points).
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
 * Parts: canonical 2, noindex 2, slug 1.
 */
final class Technical_Check extends Check {

	/**
	 * Non-significant words of a slug (folded).
	 */
	private const STOP_WORDS = array( 'va', 'cho', 'cua', 'o', 'tai', 'la', 'cac', 'nhung', 'mot', 'voi', 'khi', 'co', 'duoc', 'trong', 'de', 'thi', 'nay', 'do', 'a', 'an', 'the', 'of', 'to', 'in', 'for', 'and', 'on', 'at' );

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'technical';
	}

	/**
	 * PHP max points.
	 *
	 * @return float
	 */
	public static function max_points(): float {
		return 5.0;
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

		$this->canonical( $r, $s, $c );
		$this->noindex( $r, $s, $c );
		$this->slug( $r, $s, $c );

		if ( $d->has_ld_json() > 0 && 'none' !== $c->seo_plugin ) {
			$r->issue(
				$this->issue(
					'SCHEMA_IN_CONTENT',
					'warning',
					array(
						'message'  => __( 'Nội dung chứa JSON-LD trong khi plugin SEO đã xuất schema; có thể trùng lặp schema.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'content',
						'current'  => sprintf(
							/* translators: %d: script count */
							__( '%d khối JSON-LD', 'nguyentu-seo-qa-gate' ),
							$d->has_ld_json()
						),
						'required' => '0',
						'fix'      => __( 'Xóa JSON-LD khỏi nội dung và để plugin SEO quản lý schema (dùng khối FAQ/HowTo của plugin nếu cần).', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'seo_plugin' => $c->seo_plugin ),
					)
				)
			);
		}

		if ( function_exists( 'get_option' ) && '0' === (string) get_option( 'blog_public' ) ) {
			$r->issue(
				$this->issue(
					'SITE_NOINDEX',
					'warning',
					array(
						'message'  => __( 'Toàn bộ website đang chặn công cụ tìm kiếm (Cài đặt → Đọc).', 'nguyentu-seo-qa-gate' ),
						'where'    => 'site',
						'current'  => 'blog_public = 0',
						'required' => 'blog_public = 1',
						'fix'      => __( 'Quản trị viên bỏ chọn "Ngăn chặn các công cụ tìm kiếm đánh chỉ mục website này" nếu đây là site chính thức.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		return $r;
	}

	/**
	 * Canonical check.
	 *
	 * @param Check_Result $r Result.
	 * @param Subject      $s Subject.
	 * @param Context      $c Context.
	 */
	private function canonical( Check_Result $r, Subject $s, Context $c ): void {
		$canonical = trim( (string) $s->canonical );
		if ( '' === $canonical ) {
			$r->add( 'canonical', 2.0, 2.0 );
			return;
		}
		$key       = self::url_key( $canonical );
		$permalink = '' !== $c->permalink ? $c->permalink : (string) $s->permalink;
		if ( '' !== $permalink && $key === self::url_key( $permalink ) ) {
			$r->add( 'canonical', 2.0, 2.0 );
			return;
		}
		foreach ( self::array_setting( $c, 'allowed_canonicals' ) as $allowed ) {
			if ( is_string( $allowed ) && '' !== $allowed && self::url_key( $allowed ) === $key ) {
				$r->add( 'canonical', 2.0, 2.0 );
				return;
			}
		}
		$confirmed = '' !== $permalink;
		$r->issue(
			$this->issue(
				'CANONICAL_WRONG',
				'critical',
				array(
					'confirmed' => $confirmed,
					'message'   => $confirmed
						? __( 'Canonical trỏ sang URL khác; Google có thể không lập chỉ mục bài này.', 'nguyentu-seo-qa-gate' )
						: __( 'Canonical tùy chỉnh khác mặc định; chưa xác định được permalink để so sánh.', 'nguyentu-seo-qa-gate' ),
					'where'     => 'canonical',
					'current'   => $canonical,
					'required'  => '' !== $permalink ? $permalink : __( 'Để trống (mặc định)', 'nguyentu-seo-qa-gate' ),
					'fix'       => __( 'Xóa canonical tùy chỉnh trong ô SEO để dùng URL của chính bài, trừ khi bài này thực sự là bản sao có chủ đích.', 'nguyentu-seo-qa-gate' ),
				)
			)
		);
		$r->add( 'canonical', 0.0, 2.0 );
	}

	/**
	 * Noindex check.
	 *
	 * @param Check_Result $r Result.
	 * @param Subject      $s Subject.
	 * @param Context      $c Context.
	 */
	private function noindex( Check_Result $r, Subject $s, Context $c ): void {
		if ( ! $s->noindex ) {
			$r->add( 'noindex', 2.0, 2.0 );
			return;
		}
		$allowed = ! empty( $c->settings['allow_noindex'] ) || $c->intentional_noindex;
		if ( $c->publishing && ! $allowed ) {
			$r->issue(
				$this->issue(
					'NOINDEX_UNINTENDED',
					'critical',
					array(
						'confirmed' => true,
						'message'   => __( 'Bài đang được xuất bản với noindex; Google sẽ không lập chỉ mục.', 'nguyentu-seo-qa-gate' ),
						'where'     => 'robots',
						'current'   => 'noindex',
						'required'  => 'index',
						'fix'       => __( 'Đặt "Cho phép công cụ tìm kiếm hiển thị bài viết" = Có trong ô SEO; nếu noindex là có chủ đích, gửi cờ intentional_noindex.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
			$r->add( 'noindex', 0.0, 2.0 );
			return;
		}
		$r->issue(
			$this->issue(
				'NOINDEX_SET',
				'info',
				array(
					'message'  => __( 'Bài đang đặt noindex.', 'nguyentu-seo-qa-gate' ),
					'where'    => 'robots',
					'current'  => 'noindex',
					'required' => 'index',
					'fix'      => __( 'Kiểm tra lại trước khi xuất bản nếu muốn bài xuất hiện trên Google.', 'nguyentu-seo-qa-gate' ),
				)
			)
		);
		$r->add( 'noindex', 2.0, 2.0 );
	}

	/**
	 * Slug checks.
	 *
	 * @param Check_Result $r Result.
	 * @param Subject      $s Subject.
	 * @param Context      $c Context.
	 */
	private function slug( Check_Result $r, Subject $s, Context $c ): void {
		$slug = trim( (string) $s->slug );
		if ( '' === $slug && '' !== (string) $s->title && function_exists( 'sanitize_title' ) ) {
			// WordPress generates the slug from the title on first publish.
			$slug = (string) sanitize_title( (string) $s->title );
		}
		if ( '' === $slug ) {
			$r->add( 'slug', 0.0, 1.0 );
			return;
		}
		$decoded  = rawurldecode( $slug );
		$warnings = 0;

		if ( preg_match( '/[^\x00-\x7F]/', $decoded ) ) {
			++$warnings;
			$r->issue(
				$this->issue(
					'SLUG_NON_ASCII',
					'warning',
					array(
						'message'  => __( 'Slug chứa ký tự có dấu/không phải ASCII.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'slug',
						'current'  => $decoded,
						'required' => __( 'Chữ thường không dấu, nối bằng gạch ngang', 'nguyentu-seo-qa-gate' ),
						'fix'      => sprintf(
							/* translators: %s: suggested slug */
							__( 'Đổi slug thành dạng không dấu, ví dụ: %s', 'nguyentu-seo-qa-gate' ),
							function_exists( 'sanitize_title' ) ? (string) sanitize_title( $decoded ) : implode( '-', Text::words( Text::fold( $decoded ) ) )
						),
					)
				)
			);
		}

		$len = mb_strlen( $decoded, 'UTF-8' );
		if ( $len > 75 ) {
			++$warnings;
			$r->issue(
				$this->issue(
					'SLUG_LONG',
					'warning',
					array(
						'message'  => __( 'Slug quá dài.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'slug',
						'current'  => sprintf(
							/* translators: %d: chars */
							__( '%d ký tự', 'nguyentu-seo-qa-gate' ),
							$len
						),
						'required' => '≤ 75',
						'fix'      => __( 'Rút gọn slug, giữ từ khóa chính và bỏ từ thừa (với bài đã xuất bản, chỉ đổi khi có chuyển hướng 301).', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		if ( preg_match( '/^(.+)-\d+$/', $decoded, $m ) && self::slug_exists( $m[1], (string) $s->post_type, $c->exclude_id ) ) {
			++$warnings;
			$r->issue(
				$this->issue(
					'SLUG_NUMBERED',
					'warning',
					array(
						'message'  => __( 'Slug có hậu tố số do trùng với bài viết đã có.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'slug',
						'current'  => $decoded,
						'required' => $m[1] . ' ' . __( '(không trùng)', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Kiểm tra bài trùng slug; nếu cùng chủ đề thì cập nhật bài cũ, nếu khác thì đặt slug mô tả riêng.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		$focus = trim( (string) $s->focus_keyword );
		if ( '' !== $focus ) {
			$fslug = function_exists( 'sanitize_title' ) ? (string) sanitize_title( $focus ) : implode( '-', Text::words( Text::fold( $focus ) ) );
			$sig   = array();
			foreach ( explode( '-', strtolower( $fslug ) ) as $w ) {
				if ( strlen( $w ) >= 2 && ! in_array( $w, self::STOP_WORDS, true ) ) {
					$sig[] = $w;
				}
			}
			if ( ! empty( $sig ) ) {
				$parts = explode( '-', strtolower( $decoded ) );
				if ( empty( array_intersect( $sig, $parts ) ) ) {
					++$warnings;
					$r->issue(
						$this->issue(
							'SLUG_NO_KEYWORD',
							'warning',
							array(
								'message'  => __( 'Slug không chứa từ nào của từ khóa chính.', 'nguyentu-seo-qa-gate' ),
								'where'    => 'slug',
								'current'  => $decoded,
								'required' => $fslug,
								'fix'      => sprintf(
									/* translators: %s: keyword slug */
									__( 'Đưa từ khóa chính vào slug, ví dụ: %s', 'nguyentu-seo-qa-gate' ),
									$fslug
								),
							)
						)
					);
				}
			}
		}

		$r->add( 'slug', 0 === $warnings ? 1.0 : 0.0, 1.0 );
	}

	/**
	 * Best effort: another published post already uses the base slug.
	 *
	 * @param string   $base      Base slug.
	 * @param string   $post_type Post type.
	 * @param int|null $exclude   Own ID.
	 * @return bool
	 */
	private static function slug_exists( string $base, string $post_type, ?int $exclude ): bool {
		if ( '' === $base || ! function_exists( 'get_page_by_path' ) ) {
			return false;
		}
		try {
			$p = get_page_by_path( $base, OBJECT, '' !== $post_type ? $post_type : 'post' );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( ! $p instanceof \WP_Post ) {
			return false;
		}
		if ( null !== $exclude && (int) $p->ID === (int) $exclude ) {
			return false;
		}
		return 'publish' === $p->post_status;
	}

	/**
	 * Comparison key: lowercase host without www + path without trailing slash + query (scheme ignored).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function url_key( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( '/' === $url[0] && function_exists( 'home_url' ) ) {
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
		$key = $host . strtolower( rtrim( rawurldecode( (string) ( $p['path'] ?? '' ) ), '/' ) );
		if ( ! empty( $p['query'] ) ) {
			$key .= '?' . $p['query'];
		}
		return $key;
	}
}
