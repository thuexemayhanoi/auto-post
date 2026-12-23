<?php
/**
 * Plugin settings (option `ntqa_settings`, autoload no).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Settings storage, defaults and sanitization.
 */
final class Settings {

	public const OPTION = 'ntqa_settings';

	/**
	 * Per-blog cache of sanitized settings.
	 *
	 * @var array<int,array>
	 */
	private static array $cache = array();

	/**
	 * Internal post types that may never be enforced or indexed.
	 *
	 * @var string[]
	 */
	private const EXCLUDED_POST_TYPES = array(
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
	);

	/**
	 * Defaults (SPEC §19), filterable by `ntqa_settings_defaults` (values only, no new keys).
	 *
	 * @return array
	 */
	public static function defaults(): array {
		$defaults = array(
			'mode'                     => 'advisory',
			'threshold'                => 85,
			'enforced_post_types'      => array( 'post' ),
			'index_post_types'         => array( 'post', 'page' ),
			'legacy_qa_on_save'        => 'off',
			'gate_updates'             => 'critical',
			'max_rounds'               => 3,
			'title_min'                => 50,
			'title_max'                => 66,
			'meta_min'                 => 135,
			'meta_max'                 => 160,
			'content_h1_expected'      => 0,
			'expected_language'        => '',
			'near_dup_hamming'         => 3,
			'hub_urls'                 => array(),
			'cta_urls'                 => array(),
			'keyword_owners'           => array(),
			'allowed_canonicals'       => array(),
			'allow_noindex'            => false,
			'extra_hosts'              => array(),
			'http_timeout'             => 6,
			'queue_batch'              => 5,
			'queue_spacing_ms'         => 1500,
			'max_load'                 => 0,
			'link_checks'              => true,
			'post_publish_check'       => true,
			'index_batch_size'         => 100,
			'keep_reports_per_post'    => 20,
			'max_report_rows'          => 50000,
			'max_log_rows'             => 20000,
			'delete_data_on_uninstall' => false,
			'fail_mode'                => 'open',
		);

		$filtered = apply_filters( 'ntqa_settings_defaults', $defaults );
		if ( ! is_array( $filtered ) ) {
			return $defaults;
		}
		return array_merge( $defaults, array_intersect_key( $filtered, $defaults ) );
	}

	/**
	 * Returns one setting (stored value or default).
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		$defaults = self::defaults();
		return $defaults[ $key ] ?? null;
	}

	/**
	 * Returns all settings, merged with defaults (cached per request and blog).
	 *
	 * @return array
	 */
	public static function all(): array {
		$blog = self::blog_id();
		if ( isset( self::$cache[ $blog ] ) ) {
			return self::$cache[ $blog ];
		}
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		// Non-strict: do not drop post types that may be registered later in this request.
		$all                  = self::clean( $stored, false );
		self::$cache[ $blog ] = $all;
		return $all;
	}

	/**
	 * Merges a partial update, sanitizes, saves and returns all settings.
	 *
	 * @param array $partial Partial settings.
	 * @return array
	 */
	public static function update( array $partial ): array {
		$defaults = self::defaults();
		$partial  = array_intersect_key( $partial, $defaults );
		$merged   = array_merge( self::all(), $partial );
		$clean    = self::sanitize( $merged );

		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $clean, '', 'no' );
		} else {
			update_option( self::OPTION, $clean, false );
		}
		self::flush();

		Log::add( 'settings_updated', 'Cập nhật cài đặt', array( 'fields' => array_keys( $partial ) ) );

		return self::all();
	}

	/**
	 * Full sanitization: known keys only, typed, clamped, enums validated, arrays deduped.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function sanitize( array $in ): array {
		return self::clean( $in, true );
	}

	/**
	 * Settings safe to expose to editors/agents (internal caps omitted).
	 *
	 * @return array
	 */
	public static function public_subset(): array {
		$all = self::all();
		foreach ( array( 'keep_reports_per_post', 'max_report_rows', 'max_log_rows', 'index_batch_size', 'delete_data_on_uninstall', 'fail_mode', 'queue_spacing_ms', 'max_load' ) as $internal ) {
			unset( $all[ $internal ] );
		}
		return $all;
	}

	/**
	 * Clears the request cache.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$cache = array();
	}

	/**
	 * Whether the emergency option is on (constant not included).
	 *
	 * @return bool
	 */
	public static function emergency_enabled(): bool {
		return self::to_bool( get_option( 'ntqa_emergency_disable', false ) );
	}

	/**
	 * Sets the emergency option (autoload no).
	 *
	 * @param bool $on Enabled.
	 * @return void
	 */
	public static function set_emergency( bool $on ): void {
		$value = $on ? 1 : 0;
		if ( false === get_option( 'ntqa_emergency_disable', false ) ) {
			add_option( 'ntqa_emergency_disable', $value, '', 'no' );
		} else {
			update_option( 'ntqa_emergency_disable', $value, false );
		}
		Log::add( 'emergency_toggle', $on ? 'Bật tắt khẩn cấp' : 'Tắt chế độ khẩn cấp', array( 'on' => $on ) );
	}

	/**
	 * Core sanitizer.
	 *
	 * @param array $in     Input.
	 * @param bool  $strict Validate post types against registered types.
	 * @return array
	 */
	private static function clean( array $in, bool $strict ): array {
		$d  = self::defaults();
		$in = array_merge( $d, array_intersect_key( $in, $d ) );
		$o  = array();

		$o['mode']                = self::enum( $in['mode'], array( 'off', 'advisory', 'critical_only', 'strict' ), (string) $d['mode'] );
		$o['threshold']           = self::int_range( $in['threshold'], 0, 100, (int) $d['threshold'] );
		$o['enforced_post_types'] = self::post_types( $in['enforced_post_types'], $strict );
		$o['index_post_types']    = self::post_types( $in['index_post_types'], $strict );
		$o['legacy_qa_on_save']   = self::enum( $in['legacy_qa_on_save'], array( 'off', 'advisory' ), (string) $d['legacy_qa_on_save'] );
		$o['gate_updates']        = self::enum( $in['gate_updates'], array( 'critical', 'full', 'never' ), (string) $d['gate_updates'] );
		$o['max_rounds']          = self::int_range( $in['max_rounds'], 1, 10, (int) $d['max_rounds'] );

		$title_min = self::int_range( $in['title_min'], 10, 300, (int) $d['title_min'] );
		$title_max = self::int_range( $in['title_max'], 10, 300, (int) $d['title_max'] );
		if ( $title_min > $title_max ) {
			list( $title_min, $title_max ) = array( $title_max, $title_min );
		}
		$o['title_min'] = $title_min;
		$o['title_max'] = $title_max;

		$meta_min = self::int_range( $in['meta_min'], 10, 300, (int) $d['meta_min'] );
		$meta_max = self::int_range( $in['meta_max'], 10, 300, (int) $d['meta_max'] );
		if ( $meta_min > $meta_max ) {
			list( $meta_min, $meta_max ) = array( $meta_max, $meta_min );
		}
		$o['meta_min'] = $meta_min;
		$o['meta_max'] = $meta_max;

		$o['content_h1_expected']      = self::int_range( $in['content_h1_expected'], 0, 10, (int) $d['content_h1_expected'] );
		$o['expected_language']        = self::language( $in['expected_language'] );
		$o['near_dup_hamming']         = self::int_range( $in['near_dup_hamming'], 0, 10, (int) $d['near_dup_hamming'] );
		$o['hub_urls']                 = self::url_list( $in['hub_urls'], 200, array( 'http', 'https' ) );
		$o['cta_urls']                 = self::url_list( $in['cta_urls'], 200, array( 'http', 'https', 'tel', 'sms' ) );
		$o['keyword_owners']           = self::keyword_owners( $in['keyword_owners'] );
		$o['allowed_canonicals']       = self::url_list( $in['allowed_canonicals'], 200, array( 'http', 'https' ) );
		$o['allow_noindex']            = self::to_bool( $in['allow_noindex'] );
		$o['extra_hosts']              = self::hosts( $in['extra_hosts'] );
		$o['http_timeout']             = self::int_range( $in['http_timeout'], 2, 20, (int) $d['http_timeout'] );
		$o['queue_batch']              = self::int_range( $in['queue_batch'], 1, 20, (int) $d['queue_batch'] );
		$o['queue_spacing_ms']         = self::int_range( $in['queue_spacing_ms'], 200, 10000, (int) $d['queue_spacing_ms'] );
		$o['max_load']                 = self::float_range( $in['max_load'], 0.0, 100.0, (float) $d['max_load'] );
		$o['link_checks']              = self::to_bool( $in['link_checks'] );
		$o['post_publish_check']       = self::to_bool( $in['post_publish_check'] );
		$o['index_batch_size']         = self::int_range( $in['index_batch_size'], 10, 1000, (int) $d['index_batch_size'] );
		$o['keep_reports_per_post']    = self::int_range( $in['keep_reports_per_post'], 1, 500, (int) $d['keep_reports_per_post'] );
		$o['max_report_rows']          = self::int_range( $in['max_report_rows'], 1000, 5000000, (int) $d['max_report_rows'] );
		$o['max_log_rows']             = self::int_range( $in['max_log_rows'], 1000, 5000000, (int) $d['max_log_rows'] );
		$o['delete_data_on_uninstall'] = self::to_bool( $in['delete_data_on_uninstall'] );
		$o['fail_mode']                = 'open';

		return $o;
	}

	/**
	 * Current blog id (0 when unknown).
	 *
	 * @return int
	 */
	private static function blog_id(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/**
	 * Enum validation.
	 *
	 * @param mixed    $value   Value.
	 * @param string[] $allowed Allowed values.
	 * @param string   $default Default.
	 * @return string
	 */
	private static function enum( $value, array $allowed, string $default ): string {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Integer clamp.
	 *
	 * @param mixed $value   Value.
	 * @param int   $min     Min.
	 * @param int   $max     Max.
	 * @param int   $default Default when not numeric.
	 * @return int
	 */
	private static function int_range( $value, int $min, int $max, int $default ): int {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( ! is_numeric( $value ) ) {
			$value = $default;
		}
		$int = (int) round( (float) $value );
		return max( $min, min( $max, $int ) );
	}

	/**
	 * Float clamp.
	 *
	 * @param mixed $value   Value.
	 * @param float $min     Min.
	 * @param float $max     Max.
	 * @param float $default Default.
	 * @return float|int
	 */
	private static function float_range( $value, float $min, float $max, float $default ) {
		if ( is_string( $value ) ) {
			$value = str_replace( ',', '.', trim( $value ) );
		}
		if ( ! is_numeric( $value ) ) {
			$value = $default;
		}
		$f = round( max( $min, min( $max, (float) $value ) ), 2 );
		return ( floor( $f ) === $f ) ? (int) $f : $f;
	}

	/**
	 * Boolean coercion.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return (bool) filter_var( trim( $value ), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}
		if ( is_numeric( $value ) ) {
			return 0 !== (int) $value;
		}
		return ! empty( $value );
	}

	/**
	 * Converts input to a flat list (accepts arrays, JSON arrays, newline/comma separated strings).
	 *
	 * @param mixed  $value Value.
	 * @param string $split Split regex for plain strings.
	 * @return array
	 */
	private static function to_list( $value, string $split = '/[\r\n,]+/' ): array {
		if ( is_string( $value ) ) {
			$t = trim( $value );
			if ( '' === $t ) {
				return array();
			}
			if ( '[' === $t[0] || '{' === $t[0] ) {
				$decoded = json_decode( $t, true );
				if ( is_array( $decoded ) ) {
					return array_values( $decoded );
				}
			}
			$parts = preg_split( $split, $t );
			return is_array( $parts ) ? $parts : array();
		}
		if ( is_array( $value ) ) {
			return array_values( $value );
		}
		return array();
	}

	/**
	 * Post type list.
	 *
	 * @param mixed $value  Value.
	 * @param bool  $strict Check post_type_exists after init.
	 * @return string[]
	 */
	private static function post_types( $value, bool $strict ): array {
		$out = array();
		foreach ( self::to_list( $value ) as $pt ) {
			if ( ! is_scalar( $pt ) ) {
				continue;
			}
			$pt = sanitize_key( (string) $pt );
			if ( '' === $pt || strlen( $pt ) > 20 || in_array( $pt, self::EXCLUDED_POST_TYPES, true ) ) {
				continue;
			}
			if ( $strict && did_action( 'init' ) && ! post_type_exists( $pt ) ) {
				continue;
			}
			$out[ $pt ] = $pt;
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * Language primary subtag ('' = auto).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function language( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$v = strtolower( trim( (string) $value ) );
		if ( preg_match( '/^([a-z]{2,3})(?:[_-][a-z0-9]{2,8})?$/', $v, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Cleans one URL (relative paths become absolute on the home URL).
	 *
	 * @param string   $url       URL.
	 * @param string[] $protocols Allowed protocols.
	 * @return string
	 */
	private static function clean_url( string $url, array $protocols = array( 'http', 'https' ) ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
			$url = home_url( $url );
		}
		$clean = esc_url_raw( $url, $protocols );
		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * URL list.
	 *
	 * @param mixed    $value     Value.
	 * @param int      $max       Max items.
	 * @param string[] $protocols Allowed protocols.
	 * @return string[]
	 */
	private static function url_list( $value, int $max, array $protocols ): array {
		$out = array();
		foreach ( self::to_list( $value, '/[\r\n]+/' ) as $url ) {
			if ( ! is_scalar( $url ) ) {
				continue;
			}
			$clean = self::clean_url( (string) $url, $protocols );
			if ( '' === $clean ) {
				continue;
			}
			$out[ $clean ] = $clean;
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * Hostname list (lowercase, no scheme/path/port), max 50.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	private static function hosts( $value ): array {
		$out = array();
		foreach ( self::to_list( $value ) as $host ) {
			if ( ! is_scalar( $host ) ) {
				continue;
			}
			$host = strtolower( trim( (string) $host ) );
			if ( '' === $host ) {
				continue;
			}
			if ( false !== strpos( $host, '://' ) ) {
				$parsed = wp_parse_url( $host, PHP_URL_HOST );
				$host   = is_string( $parsed ) ? $parsed : '';
			}
			$host = preg_replace( '#[/?\#].*$#', '', $host );
			$host = preg_replace( '/:\d+$/', '', (string) $host );
			$host = trim( (string) $host, '.' );
			if ( ! preg_match( '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host ) ) {
				continue;
			}
			if ( preg_match( '/^\d+(\.\d+){3}$/', $host ) ) {
				continue; // Bare IPs are never allowed (SSRF guard).
			}
			$out[ $host ] = $host;
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * Keyword owner map: list of {keyword, url}, max 500, deduped by keyword.
	 *
	 * @param mixed $value Value.
	 * @return array
	 */
	private static function keyword_owners( $value ): array {
		if ( is_string( $value ) ) {
			$t = trim( $value );
			if ( '' === $t ) {
				return array();
			}
			$decoded = json_decode( $t, true );
			if ( is_array( $decoded ) ) {
				$value = $decoded;
			} else {
				$value = array();
				$lines = preg_split( '/\r\n|\r|\n/', $t );
				foreach ( (array) $lines as $line ) {
					$parts = preg_split( '/\s*(?:\||\t|=>)\s*/', trim( (string) $line ), 2 );
					if ( is_array( $parts ) && 2 === count( $parts ) ) {
						$value[] = array(
							'keyword' => $parts[0],
							'url'     => $parts[1],
						);
					}
				}
			}
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		if ( ! array_is_list( $value ) ) {
			$list = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && is_scalar( $v ) ) {
					$list[] = array(
						'keyword' => $k,
						'url'     => (string) $v,
					);
				} elseif ( is_array( $v ) ) {
					$list[] = $v;
				}
			}
			$value = $list;
		}

		$out  = array();
		$seen = array();
		foreach ( $value as $item ) {
			if ( is_object( $item ) ) {
				$item = get_object_vars( $item );
			}
			if ( ! is_array( $item ) ) {
				continue;
			}
			$kw  = $item['keyword'] ?? ( $item[0] ?? '' );
			$url = $item['url'] ?? ( $item[1] ?? '' );
			$kw  = is_scalar( $kw ) ? sanitize_text_field( (string) $kw ) : '';
			$url = is_scalar( $url ) ? self::clean_url( (string) $url ) : '';
			if ( '' === $kw || '' === $url ) {
				continue;
			}
			$kw  = mb_substr( $kw, 0, 191 );
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $kw, 'UTF-8' ) : strtolower( $kw );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'keyword' => $kw,
				'url'     => $url,
			);
			if ( count( $out ) >= 500 ) {
				break;
			}
		}
		return $out;
	}
}
