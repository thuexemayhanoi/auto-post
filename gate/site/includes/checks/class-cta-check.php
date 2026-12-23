<?php
/**
 * CTA check (criterion "cta", 2 PHP points).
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
 * Clickable CTA (tel:, Zalo, WhatsApp, Google Maps, configured CTA URLs) 2; plain phone text only 1; none 0.
 */
final class Cta_Check extends Check {

	const MAX = 2.0;

	/**
	 * Criterion key.
	 *
	 * @return string
	 */
	public static function criterion(): string {
		return 'cta';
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
		$r    = $this->result();
		$ctas = array();
		foreach ( self::array_setting( $c, 'cta_urls' ) as $u ) {
			$n = self::norm( (string) $u );
			if ( '' !== $n ) {
				$ctas[] = $n;
			}
		}

		$found = array();
		foreach ( $d->links() as $link ) {
			$href = trim( (string) $link['href'] );
			$abs  = '' !== (string) $link['abs'] ? (string) $link['abs'] : $href;
			if ( '' === $href ) {
				continue;
			}
			$type = self::cta_type( $href, $abs, $ctas );
			if ( '' !== $type ) {
				$found[ $type ] = true;
			}
		}

		if ( ! empty( $found ) ) {
			$r->add( 'cta', 2, 2 );
			return $r;
		}

		$phones = Text::phones( $d->text() );
		if ( ! empty( $phones ) ) {
			$r->add( 'cta', 1, 2 );
			$r->issue(
				$this->issue(
					'CTA_PLAIN_PHONE',
					'info',
					array(
						'message'  => __( 'Chỉ có số điện thoại dạng chữ, chưa có nút/liên kết bấm để gọi hoặc nhắn Zalo.', 'nguyentu-seo-qa-gate' ),
						'where'    => 'content',
						'current'  => (string) $phones[0]['raw'],
						'required' => __( 'Liên kết tel:, Zalo, WhatsApp hoặc Google Maps', 'nguyentu-seo-qa-gate' ),
						'fix'      => sprintf( __( 'Gắn liên kết tel:%1$s cho số điện thoại và thêm liên kết https://zalo.me/%1$s để khách bấm liên hệ ngay.', 'nguyentu-seo-qa-gate' ), (string) $phones[0]['normalized'] ),
					)
				)
			);
			return $r;
		}

		$r->add( 'cta', 0, 2 );
		$r->issue(
			$this->issue(
				'NO_CTA',
				'warning',
				array(
					'message'  => __( 'Bài chưa có lời kêu gọi hành động (gọi điện, Zalo, chỉ đường).', 'nguyentu-seo-qa-gate' ),
					'where'    => 'content',
					'required' => __( 'Ít nhất 1 CTA bấm được', 'nguyentu-seo-qa-gate' ),
					'fix'      => __( 'Thêm đoạn kết có liên kết gọi điện (tel:), nhắn Zalo (zalo.me) hoặc chỉ đường Google Maps tới cửa hàng, dùng đúng số/địa chỉ trong dữ liệu doanh nghiệp.', 'nguyentu-seo-qa-gate' ),
				)
			)
		);

		return $r;
	}

	/**
	 * Classify a link as CTA type ('' when not a CTA).
	 *
	 * @param string   $href Raw href.
	 * @param string   $abs  Absolute URL.
	 * @param string[] $ctas Normalized configured CTA URLs.
	 * @return string
	 */
	private static function cta_type( string $href, string $abs, array $ctas ): string {
		if ( preg_match( '/^(tel|callto):/i', $href ) ) {
			return 'tel';
		}
		if ( preg_match( '/^zalo:/i', $href ) ) {
			return 'zalo';
		}
		if ( preg_match( '/^whatsapp:/i', $href ) ) {
			return 'whatsapp';
		}
		if ( ! preg_match( '/^https?:/i', $abs ) ) {
			return '';
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $abs ) : parse_url( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		$path  = is_array( $parts ) ? strtolower( (string) ( $parts['path'] ?? '' ) ) : '';
		$host  = (string) preg_replace( '/^www\./', '', $host );

		if ( 'zalo.me' === $host || 'chat.zalo.me' === $host ) {
			return 'zalo';
		}
		if ( 'wa.me' === $host || 'api.whatsapp.com' === $host ) {
			return 'whatsapp';
		}
		if ( 0 === strpos( $host, 'maps.google.' ) || 'maps.app.goo.gl' === $host
			|| ( 'goo.gl' === $host && 0 === strpos( $path, '/maps' ) )
			|| ( preg_match( '/^google\.[a-z.]+$/', $host ) && 0 === strpos( $path, '/maps' ) ) ) {
			return 'maps';
		}
		if ( ! empty( $ctas ) ) {
			$n = self::norm( $abs );
			foreach ( $ctas as $cta ) {
				if ( '' !== $n && ( $n === $cta || 0 === strpos( $n, $cta . '/' ) || 0 === strpos( $n, $cta . '?' ) ) ) {
					return 'custom';
				}
			}
		}
		return '';
	}

	/**
	 * Normalize a URL for prefix comparison: no scheme, no www, lowercase host, no fragment, no trailing slash.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function norm( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		$url   = (string) preg_replace( '/#.*$/', '', $url );
		$url   = (string) preg_replace( '#^https?://#i', '', $url );
		$url   = (string) preg_replace( '/^www\./i', '', $url );
		$slash = strpos( $url, '/' );
		if ( false === $slash ) {
			$url = strtolower( $url );
		} else {
			$url = strtolower( substr( $url, 0, $slash ) ) . substr( $url, $slash );
		}
		return rtrim( $url, '/' );
	}
}
