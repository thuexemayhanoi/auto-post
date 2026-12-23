<?php
/**
 * Internal link check (criterion internal_links, 7 PHP points).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate\Checks;

use NguyenTu\SeoQaGate\Subject;
use NguyenTu\SeoQaGate\Document;
use NguyenTu\SeoQaGate\Context;
use NguyenTu\SeoQaGate\Check_Result;
use NguyenTu\SeoQaGate\Text;
use NguyenTu\SeoQaGate\Link_Status;
use NguyenTu\SeoQaGate\Queue;
use NguyenTu\SeoQaGate\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Parts: paragraph_rule 3, anchors 2, broken 1, hub 1.
 * The paragraph rule (max 1 counted internal link per paragraph) is the most important rule of the plugin.
 * Never performs HTTP requests: unknown URLs are queued for background checks.
 */
final class Link_Check extends Check {

	/**
	 * Generic anchors (folded form).
	 */
	private const GENERIC_ANCHORS = array( 'tai day', 'xem them', 'click here', 'bam vao day', 'link', 'here' );

	/**
	 * Max distinct URLs looked up per evaluation.
	 */
	private const MAX_URLS = 100;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'internal_links';
	}

	/**
	 * PHP max points.
	 *
	 * @return float
	 */
	public static function max_points(): float {
		return 7.0;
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

		$counted = array();
		foreach ( $d->links() as $l ) {
			if ( self::is_counted( $l ) ) {
				$counted[] = $l;
			}
		}

		$this->paragraph_rule( $r, $d );
		$this->anchor_quality( $r, $s, $c, $counted );
		$this->broken_links( $r, $c, $counted );
		$this->hub_links( $r, $s, $c, $counted );

		if ( empty( $counted ) ) {
			$r->issue(
				$this->issue(
					'NO_INTERNAL_LINKS',
					'warning',
					array(
						'message'  => __( 'Bài viết chưa có liên kết nội bộ nào trong nội dung.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'content',
						'current'  => '0',
						'required' => __( 'Nên có liên kết nội bộ phù hợp ngữ cảnh', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Thêm liên kết tới bài viết hub/chuyên mục liên quan, mỗi đoạn văn tối đa 1 liên kết nội bộ.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}

		return $r;
	}

	/**
	 * Counted internal link: internal, not media, not image-only, not in an excluded zone.
	 *
	 * @param mixed $l Link array.
	 * @return bool
	 */
	public static function is_counted( $l ): bool {
		return is_array( $l )
			&& ! empty( $l['is_internal'] )
			&& empty( $l['is_media'] )
			&& empty( $l['image_only'] )
			&& empty( $l['in_excluded_zone'] )
			&& '' !== (string) ( $l['abs'] ?? '' );
	}

	/**
	 * PARA_MULTI_LINK: one confirmed critical per paragraph with more than one counted internal link.
	 *
	 * @param Check_Result $r Result.
	 * @param Document     $d Document.
	 */
	private function paragraph_rule( Check_Result $r, Document $d ): void {
		$violations = 0;
		foreach ( $d->paragraphs() as $p ) {
			$plinks = array();
			foreach ( (array) ( $p['links'] ?? array() ) as $l ) {
				if ( self::is_counted( $l ) ) {
					$plinks[] = $l;
				}
			}
			$n = count( $plinks );
			if ( $n <= 1 ) {
				continue;
			}
			++$violations;
			$idx   = (int) $p['index'];
			$hrefs = array();
			foreach ( $plinks as $l ) {
				$hrefs[] = (string) $l['href'];
			}
			$r->issue(
				$this->issue(
					'PARA_MULTI_LINK',
					'critical',
					array(
						'confirmed' => true,
						'message'   => sprintf(
							/* translators: 1: paragraph number, 2: link count */
							__( 'Đoạn văn #%1$d có %2$d liên kết nội bộ; mỗi đoạn văn chỉ được tối đa 1 liên kết nội bộ.', 'nguyentu-seo-qa-gate' ),
							$idx,
							$n
						),
						'where'     => 'p#' . $idx,
						'current'   => sprintf(
							/* translators: %d: link count */
							__( '%d liên kết nội bộ', 'nguyentu-seo-qa-gate' ),
							$n
						),
						'required'  => '≤ 1',
						'fix'       => __( 'Giữ 1 liên kết phù hợp nhất trong đoạn, chuyển liên kết còn lại sang đoạn liên quan khác', 'nguyentu-seo-qa-gate' ),
						'data'      => array(
							'links'   => $hrefs,
							'excerpt' => (string) ( $p['html_excerpt'] ?? '' ),
						),
					)
				)
			);
		}
		$r->add( 'paragraph_rule', 0 === $violations ? 3.0 : 0.0, 3.0 );
	}

	/**
	 * Anchor quality: SELF_LINK, ANCHOR_GENERIC, ANCHOR_EXACT_OVERUSE (-1 per issue type).
	 *
	 * @param Check_Result $r       Result.
	 * @param Subject      $s       Subject.
	 * @param Context      $c       Context.
	 * @param array        $counted Counted links.
	 */
	private function anchor_quality( Check_Result $r, Subject $s, Context $c, array $counted ): void {
		$permalink  = '' !== $c->permalink ? $c->permalink : $s->permalink;
		$perma_key  = '' !== $permalink ? self::url_key( $permalink ) : '';
		$focus_fold = Text::fold( (string) $s->focus_keyword );

		$self    = array();
		$generic = array();
		$exact   = 0;

		foreach ( $counted as $l ) {
			if ( '' !== $perma_key && self::url_key( (string) $l['abs'] ) === $perma_key ) {
				$self[] = (string) $l['href'];
			}
			$af = Text::fold( (string) $l['anchor'] );
			if ( '' === $af || in_array( $af, self::GENERIC_ANCHORS, true ) ) {
				$generic[] = '' === (string) $l['anchor'] ? (string) $l['href'] : (string) $l['anchor'];
			}
			if ( '' !== $focus_fold && $af === $focus_fold ) {
				++$exact;
			}
		}

		$types = 0;
		if ( ! empty( $self ) ) {
			++$types;
			$r->issue(
				$this->issue(
					'SELF_LINK',
					'warning',
					array(
						'message'  => __( 'Bài viết đang tự liên kết tới chính nó.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'link:' . self::path_of( $self[0] ),
						'current'  => sprintf(
							/* translators: %d: count */
							__( '%d liên kết tới chính bài', 'nguyentu-seo-qa-gate' ),
							count( $self )
						),
						'required' => '0',
						'fix'      => __( 'Xóa liên kết tự trỏ hoặc thay bằng liên kết tới bài viết liên quan khác.', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'links' => array_slice( array_values( array_unique( $self ) ), 0, 10 ) ),
					)
				)
			);
		}
		if ( ! empty( $generic ) ) {
			++$types;
			$r->issue(
				$this->issue(
					'ANCHOR_GENERIC',
					'warning',
					array(
						'message'  => __( 'Có anchor text chung chung hoặc rỗng (ví dụ "tại đây", "xem thêm").', 'nguyentu-seo-qa-gate' ),
						'where'    => 'links',
						'current'  => implode( ' | ', array_slice( array_values( array_unique( $generic ) ), 0, 5 ) ),
						'required' => __( 'Anchor mô tả rõ nội dung trang đích', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Viết lại anchor bằng cụm từ mô tả chủ đề trang đích, ví dụ "bảng giá thuê xe máy theo tháng".', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'anchors' => array_slice( array_values( array_unique( $generic ) ), 0, 10 ) ),
					)
				)
			);
		}
		if ( $exact > 2 ) {
			++$types;
			$r->issue(
				$this->issue(
					'ANCHOR_EXACT_OVERUSE',
					'warning',
					array(
						'message'  => __( 'Quá nhiều anchor trùng khớp chính xác với từ khóa chính.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'links',
						'current'  => (string) $exact,
						'required' => '≤ 2',
						'fix'      => __( 'Đa dạng hóa anchor: dùng biến thể, từ đồng nghĩa hoặc cụm từ mô tả thay vì lặp lại nguyên từ khóa.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}
		$r->add( 'anchors', max( 0.0, 2.0 - $types ), 2.0 );
	}

	/**
	 * Broken / redirect / unverified link verdicts (no HTTP here).
	 *
	 * @param Check_Result $r       Result.
	 * @param Context      $c       Context.
	 * @param array        $counted Counted links.
	 */
	private function broken_links( Check_Result $r, Context $c, array $counted ): void {
		$urls = array();
		foreach ( $counted as $l ) {
			$abs = (string) $l['abs'];
			$key = self::norm( $abs );
			if ( '' === $key || isset( $urls[ $key ] ) ) {
				continue;
			}
			$urls[ $key ] = $abs;
			if ( count( $urls ) >= self::MAX_URLS ) {
				break;
			}
		}

		$can_queue  = ! empty( $c->settings['link_checks'] );
		$broken     = 0;
		$unverified = array();

		foreach ( $urls as $key => $abs ) {
			if ( array_key_exists( $key, $c->link_verdicts ) ) {
				$v = $c->link_verdicts[ $key ];
			} else {
				try {
					$v = Link_Status::verdict( $abs, $c );
				} catch ( \Throwable $e ) {
					$v = null;
				}
				$c->link_verdicts[ $key ] = $v;
			}

			$verdict = (string) self::field( $v, 'verdict', 0 );
			$code    = (int) self::field( $v, 'status_code', 1 );
			$final   = (string) self::field( $v, 'final_url', 2 );
			$hops    = (int) self::field( $v, 'hops', 3 );

			if ( 'broken' === $verdict ) {
				++$broken;
				$r->issue(
					$this->issue(
						'LINK_404',
						'critical',
						array(
							'confirmed' => true,
							'message'   => __( 'Liên kết nội bộ trỏ tới trang không tồn tại (404/410).', 'nguyentu-seo-qa-gate' ),
							'where'     => 'link:' . self::path_of( $abs ),
							'current'   => 'HTTP ' . ( $code > 0 ? $code : 404 ),
							'required'  => 'HTTP 200',
							'fix'       => __( 'Sửa URL cho đúng hoặc thay bằng liên kết tới bài viết đang hoạt động cùng chủ đề.', 'nguyentu-seo-qa-gate' ),
							'data'      => array( 'url' => $abs ),
						)
					)
				);
				continue;
			}
			if ( 'redirect' === $verdict ) {
				if ( $hops >= 2 ) {
					$r->issue(
						$this->issue(
							'REDIRECT_CHAIN',
							'warning',
							array(
								'message'  => __( 'Liên kết nội bộ đi qua chuỗi chuyển hướng.', 'nguyentu-seo-qa-gate' ),
								'where'    => 'link:' . self::path_of( $abs ),
								'current'  => sprintf(
									/* translators: %d: hops */
									__( '%d lần chuyển hướng', 'nguyentu-seo-qa-gate' ),
									$hops
								),
								'required' => __( 'Liên kết trực tiếp tới URL cuối', 'nguyentu-seo-qa-gate' ),
								'fix'      => '' !== $final
									? sprintf(
										/* translators: %s: final URL */
										__( 'Thay liên kết bằng URL đích cuối cùng: %s', 'nguyentu-seo-qa-gate' ),
										$final
									)
									: __( 'Thay liên kết bằng URL đích cuối cùng.', 'nguyentu-seo-qa-gate' ),
								'data'     => array(
									'url'       => $abs,
									'final_url' => $final,
								),
							)
						)
					);
				}
				continue;
			}
			if ( 'ok' === $verdict ) {
				continue;
			}

			// Unknown or unverified: never block, queue a background check.
			$unverified[] = $abs;
			if ( $can_queue ) {
				try {
					Queue::enqueue( 'link_check', $c->exclude_id, $abs );
				} catch ( \Throwable $e ) {
					try {
						Log::add( 'internal_error', 'link_check enqueue failed', array( 'error' => $e->getMessage() ), $c->exclude_id );
					} catch ( \Throwable $e2 ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
						// Ignore.
					}
				}
			}
		}

		if ( ! empty( $unverified ) ) {
			$r->issue(
				$this->issue(
					'LINK_UNVERIFIED',
					'info',
					array(
						'message'  => __( 'Một số liên kết nội bộ chưa được xác minh; hệ thống sẽ kiểm tra nền (không chặn đăng bài).', 'nguyentu-seo-qa-gate' ),
						'where'    => 'links',
						'current'  => (string) count( $unverified ),
						'required' => __( 'Đã xác minh', 'nguyentu-seo-qa-gate' ),
						'fix'      => __( 'Không cần thao tác; bấm "Kiểm định lại" sau vài phút để cập nhật kết quả.', 'nguyentu-seo-qa-gate' ),
						'data'     => array( 'urls' => array_slice( $unverified, 0, 20 ) ),
					)
				)
			);
		}

		$r->add( 'broken', 0 === $broken ? 1.0 : 0.0, 1.0 );
	}

	/**
	 * Hub / silo link: link to a hub URL or a category archive of the post.
	 *
	 * @param Check_Result $r       Result.
	 * @param Subject      $s       Subject.
	 * @param Context      $c       Context.
	 * @param array        $counted Counted links.
	 */
	private function hub_links( Check_Result $r, Subject $s, Context $c, array $counted ): void {
		$targets = array();
		foreach ( self::array_setting( $c, 'hub_urls' ) as $u ) {
			if ( is_string( $u ) && '' !== trim( $u ) ) {
				$k = self::norm( trim( $u ) );
				if ( '' !== $k ) {
					$targets[ $k ] = true;
				}
			}
		}
		if ( function_exists( 'get_category_link' ) ) {
			foreach ( (array) $s->category_ids as $cid ) {
				$cid = (int) $cid;
				if ( $cid <= 0 ) {
					continue;
				}
				$link = get_category_link( $cid );
				if ( is_string( $link ) && '' !== $link ) {
					$k = self::norm( $link );
					if ( '' !== $k ) {
						$targets[ $k ] = true;
					}
				}
			}
		}

		$hit = false;
		if ( ! empty( $targets ) ) {
			foreach ( $counted as $l ) {
				if ( isset( $targets[ self::norm( (string) $l['abs'] ) ] ) ) {
					$hit = true;
					break;
				}
			}
		}

		if ( ! $hit ) {
			$r->issue(
				$this->issue(
					'NO_HUB_LINK',
					'warning',
					array(
						'message'  => __( 'Nội dung chưa liên kết tới trang hub hoặc chuyên mục của bài (silo).', 'nguyentu-seo-qa-gate' ),
						'where'    => 'links',
						'current'  => '0',
						'required' => '≥ 1',
						'fix'      => __( 'Thêm 1 liên kết ngữ cảnh tới trang hub (cấu hình trong Cài đặt) hoặc trang chuyên mục chính của bài.', 'nguyentu-seo-qa-gate' ),
					)
				)
			);
		}
		$r->add( 'hub', $hit ? 1.0 : 0.0, 1.0 );
	}

	/**
	 * Comparison key: Link_Status::normalize() then host without www + path without trailing slash (query ignored).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function norm( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		try {
			$url = Link_Status::normalize( $url );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Keep raw URL.
		}
		return self::url_key( $url );
	}

	/**
	 * Host (no www, lowercase) + lowercase path without trailing slash; query and fragment ignored.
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
		$path = strtolower( rtrim( rawurldecode( (string) ( $p['path'] ?? '' ) ), '/' ) );
		return $host . $path;
	}

	/**
	 * Path of a URL for "where".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function path_of( string $url ): string {
		$p    = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$path = is_array( $p ) ? (string) ( $p['path'] ?? '' ) : '';
		if ( '' === $path ) {
			$path = '/';
		}
		if ( is_array( $p ) && ! empty( $p['query'] ) ) {
			$path .= '?' . $p['query'];
		}
		return $path;
	}

	/**
	 * Read a verdict field by key or index.
	 *
	 * @param mixed  $v   Verdict.
	 * @param string $key Key.
	 * @param int    $idx Index.
	 * @return mixed
	 */
	private static function field( $v, string $key, int $idx ) {
		if ( ! is_array( $v ) ) {
			return null;
		}
		if ( array_key_exists( $key, $v ) ) {
			return $v[ $key ];
		}
		return array_key_exists( $idx, $v ) ? $v[ $idx ] : null;
	}
}
