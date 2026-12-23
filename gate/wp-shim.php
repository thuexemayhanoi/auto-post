<?php
/**
 * Chạy code cổng QA của site ngoài WordPress.
 * Chỉ chứa những hàm/lớp WordPress mà gate/site cần; không có luật chấm điểm nào ở đây.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {}
	class WP_Post {}

	final class QA_Env {
		public static array $config  = array();
		public static array $reviews = array();
		public static bool $offline  = false;
		/** Slug đúng như trong bài, trước khi code của site tự làm sạch. */
		public static string $slug   = '';
		public static array $errors  = array();
	}

	function get_option( $key, $default = false ) {
		return array(
			'ntqa_settings' => QA_Env::$config['settings'],
			'ntqa_business' => QA_Env::$config['business'],
			'blog_public'   => '1',
		)[ $key ] ?? $default;
	}
	function home_url( $path = '' ) {
		return rtrim( QA_Env::$config['site'], '/' ) . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
	}
	/** Link chuyên mục của bài, lấy từ `category_links` trong file bài. */
	function get_category_link( $id ) { return QA_Env::$config['category_links'][ (string) $id ] ?? ''; }
	function apply_filters( $hook, $value ) { return $value; }
	function has_filter() { return false; }
	function do_action() {}
	function did_action() { return 0; }
	function __( $text ) { return $text; }
	function absint( $v ) { return abs( (int) $v ); }
	function current_user_can() { return true; }
	function current_time() { return gmdate( 'Y-m-d H:i:s' ); }
	function get_locale() { return 'vi'; }
	function rest_sanitize_boolean( $v ) { return filter_var( $v, FILTER_VALIDATE_BOOLEAN ); }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function wp_kses_post( $v ) { return $v; }
	function esc_url_raw( $url ) { return trim( $url ); }
	function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
	function wp_strip_all_tags( $v ) {
		return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $v ) ) );
	}
	function sanitize_textarea_field( $v ) { return wp_strip_all_tags( $v ); }
	function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( $v ) ) ); }
	function sanitize_title( $v ) {
		return str_replace( ' ', '-', trim( NguyenTu\SeoQaGate\Text::fold( wp_strip_all_tags( $v ) ) ) );
	}
}

namespace NguyenTu\SeoQaGate {

	/** Bài đã đăng, đọc từ data/published.json thay cho bảng index của plugin. */
	final class Index {
		private static ?array $rows = null;

		public static function rows(): array {
			if ( null === self::$rows ) {
				$file       = \QA_Env::$config['published'];
				self::$rows = is_file( $file ) ? json_decode( file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR ) : array();
			}
			return self::$rows;
		}
		public static function title_norm( string $s ): string {
			return trim( mb_substr( trim( Text::fold( $s ) ), 0, 255 ) );
		}
		private static function where( callable $match ): array {
			return array_values( array_filter( self::rows(), $match ) );
		}
		public static function find_by_title_norm( string $norm, ?int $x ): array {
			return self::where( static fn( $r ) => self::title_norm( $r['seo_title'] ?? '' ) === $norm );
		}
		public static function find_by_meta_hash( string $hash, ?int $x ): array {
			return self::where( static fn( $r ) => ! empty( $r['meta_description'] ) && sha1( Text::lower( Text::normalize_ws( $r['meta_description'] ) ) ) === $hash );
		}
		public static function find_by_focus( string $focus, ?int $x ): array {
			return self::where( static fn( $r ) => Text::fold( $r['focus_keyword'] ?? '' ) === $focus );
		}
		public static function find_by_content_sha( string $sha, ?int $x ): array {
			return self::where( static fn( $r ) => ( $r['content_sha'] ?? '' ) === $sha );
		}
		public static function near_duplicates( string $sim, ?int $x, int $max ): array {
			$out = array();
			foreach ( self::rows() as $r ) {
				if ( ! empty( $r['simhash'] ) && Text::hamming( $sim, $r['simhash'] ) <= $max ) {
					$out[] = $r + array( 'hamming' => Text::hamming( $sim, $r['simhash'] ) );
				}
			}
			return $out;
		}
	}

	/** Kiểm tra link nội bộ bằng HTTP. Chỉ 404/410 là hỏng; timeout, 403, 429, 5xx không chặn. */
	final class Link_Status {
		public static function normalize( string $url ): string {
			return (string) preg_replace( '/#.*$/', '', trim( $url ) );
		}
		public static function verdict( string $url, Context $c ): ?array {
			if ( \QA_Env::$offline ) {
				return null;
			}
			$ch = curl_init( $url );
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_FOLLOWLOCATION => true,
					CURLOPT_MAXREDIRS      => 5,
					CURLOPT_TIMEOUT        => 15,
					CURLOPT_USERAGENT      => 'SEO-QA-Gate/1.0',
					CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
				)
			);
			curl_exec( $ch );
			$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			$hops = (int) curl_getinfo( $ch, CURLINFO_REDIRECT_COUNT );
			$verdict = 'unverified';
			if ( 404 === $code || 410 === $code ) {
				$verdict = 'broken';
			} elseif ( $code >= 200 && $code < 300 ) {
				$verdict = $hops > 0 ? 'redirect' : 'ok';
			}
			return array(
				'verdict'     => $verdict,
				'status_code' => $code,
				'final_url'   => (string) curl_getinfo( $ch, CURLINFO_EFFECTIVE_URL ),
				'hops'        => $hops,
			);
		}
	}

	final class Seo_Adapter {
		public static function detect(): string { return 'yoast'; }
	}
	final class Legacy {
		public static function is_legacy(): bool { return false; }
	}
	final class Queue {
		public static function enqueue(): void {}
	}
	final class Log {
		public static function add( string $code, string $message = '' ): void { \QA_Env::$errors[] = $message; }
	}
	final class Store {
		public static function reviews_for_hash( string $hash ): array {
			return array_values( array_filter( \QA_Env::$reviews, static fn( $r ) => ( $r['hash'] ?? '' ) === $hash ) );
		}
	}

	/** Đạt = đủ điểm chấm, điểm >= ngưỡng, không có lỗi critical, không có lỗi nội bộ. */
	final class Gate {
		/** Luật riêng của repo: slug chỉ gồm a-z, 0-9 và gạch ngang đơn, có ít nhất một chữ cái. */
		private static function slug_issue( Report $r ): void {
			$slug = \QA_Env::$slug;
			if ( preg_match( '/^(?=.*[a-z])[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug ) ) {
				return;
			}
			$r->issues[] = new Issue(
				'SLUG_INVALID',
				'critical',
				array(
					'confirmed' => true,
					'criterion' => 'technical',
					'message'   => 'Slug sai chuẩn: có dấu tiếng Việt, chữ đ, chữ không phải Latinh, chữ hoa, khoảng trắng hoặc ký hiệu.',
					'where'     => 'slug',
					'current'   => '' === $slug ? '(trống)' : $slug,
					'required'  => 'Chữ Latinh thường không dấu, số, nối bằng một gạch ngang',
					'fix'       => 'Viết lại slug không dấu, ví dụ: thue-xe-may-ha-noi',
				)
			);
		}
		public static function decide( Report $r ): array {
			self::slug_issue( $r );
			$reasons = array_map( static fn( $i ) => 'critical:' . $i->code, $r->critical() );
			if ( null === $r->score ) {
				$reasons[] = 'chua_cham_du_phan_ai';
			} elseif ( $r->score < (float) Settings::get( 'threshold' ) ) {
				$reasons[] = 'diem_duoi_nguong';
			}
			foreach ( \QA_Env::$errors as $e ) {
				$reasons[] = 'loi_noi_bo:' . $e;
			}
			return array(
				'allowed' => array() === $reasons,
				'reasons' => $reasons,
			);
		}
	}
}
