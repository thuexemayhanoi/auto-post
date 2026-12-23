<?php
/**
 * Shared services/state for checks.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Context value object passed to every check.
 */
final class Context {

	/**
	 * Plugin settings.
	 *
	 * @var array
	 */
	public array $settings = array();

	/**
	 * Business profile.
	 *
	 * @var array
	 */
	public array $business = array();

	/**
	 * Active SEO plugin (yoast|rankmath|aioseo|none).
	 *
	 * @var string
	 */
	public string $seo_plugin = 'none';

	/**
	 * Legacy flag.
	 *
	 * @var bool
	 */
	public bool $legacy = false;

	/**
	 * Gate mode.
	 *
	 * @var string
	 */
	public string $mode = 'advisory';

	/**
	 * Home host without "www.".
	 *
	 * @var string
	 */
	public string $home_host = '';

	/**
	 * Subject permalink.
	 *
	 * @var string
	 */
	public string $permalink = '';

	/**
	 * Post ID to exclude from duplicate lookups.
	 *
	 * @var int|null
	 */
	public ?int $exclude_id = null;

	/**
	 * Target status is publish|future.
	 *
	 * @var bool
	 */
	public bool $publishing = false;

	/**
	 * Noindex was declared intentional by the request.
	 *
	 * @var bool
	 */
	public bool $intentional_noindex = false;

	/**
	 * Link verdict cache (filled lazily by Link_Check).
	 *
	 * @var array
	 */
	public array $link_verdicts = array();

	/**
	 * Build a context for a subject.
	 *
	 * @param Subject $s    Subject.
	 * @param array   $opts Options: legacy, mode, intentional_noindex.
	 * @return Context
	 */
	public static function build( Subject $s, array $opts = array() ): Context {
		$c = new self();

		try {
			$c->settings = Settings::all();
		} catch ( \Throwable $e ) {
			$c->settings = Settings::defaults();
		}
		try {
			$c->business = Business::get();
		} catch ( \Throwable $e ) {
			$c->business = array();
		}

		$c->seo_plugin = Seo_Adapter::detect();

		if ( array_key_exists( 'legacy', $opts ) && null !== $opts['legacy'] ) {
			$c->legacy = (bool) $opts['legacy'];
		} else {
			$c->legacy = $s->post_id ? Legacy::is_legacy( (int) $s->post_id ) : false;
		}

		$mode    = isset( $opts['mode'] ) && is_string( $opts['mode'] ) && '' !== $opts['mode'] ? $opts['mode'] : (string) Settings::get( 'mode' );
		$c->mode = sanitize_key( $mode );

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$c->home_host = $host;

		$c->permalink           = $s->permalink;
		$c->exclude_id          = $s->post_id ? (int) $s->post_id : null;
		$c->publishing          = in_array( $s->status, array( 'publish', 'future' ), true );
		$c->intentional_noindex = ! empty( $opts['intentional_noindex'] );
		$c->link_verdicts       = array();

		return $c;
	}
}
