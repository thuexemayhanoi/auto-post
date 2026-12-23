<?php
/**
 * Subject value object: exactly what is evaluated by the QA engine.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Value object describing one content version (stored post, unsaved edit or raw content).
 */
final class Subject {

	/**
	 * Post ID (null for content that is not stored yet).
	 *
	 * @var int|null
	 */
	public ?int $post_id = null;

	/**
	 * Post type.
	 *
	 * @var string
	 */
	public string $post_type = 'post';

	/**
	 * Target status.
	 *
	 * @var string
	 */
	public string $status = 'draft';

	/**
	 * Post title.
	 *
	 * @var string
	 */
	public string $title = '';

	/**
	 * Raw post content (may contain blocks).
	 *
	 * @var string
	 */
	public string $content = '';

	/**
	 * Excerpt.
	 *
	 * @var string
	 */
	public string $excerpt = '';

	/**
	 * Slug.
	 *
	 * @var string
	 */
	public string $slug = '';

	/**
	 * Raw SEO title (template or literal; '' if none).
	 *
	 * @var string
	 */
	public string $seo_title = '';

	/**
	 * Effective SEO title.
	 *
	 * @var string
	 */
	public string $seo_title_resolved = '';

	/**
	 * Resolved meta description.
	 *
	 * @var string
	 */
	public string $meta_description = '';

	/**
	 * Focus keyword.
	 *
	 * @var string
	 */
	public string $focus_keyword = '';

	/**
	 * Canonical URL ('' = default).
	 *
	 * @var string
	 */
	public string $canonical = '';

	/**
	 * Noindex flag.
	 *
	 * @var bool
	 */
	public bool $noindex = false;

	/**
	 * Category IDs.
	 *
	 * @var int[]
	 */
	public array $category_ids = array();

	/**
	 * Language code ('' = site default).
	 *
	 * @var string
	 */
	public string $language = '';

	/**
	 * Permalink.
	 *
	 * @var string
	 */
	public string $permalink = '';

	/**
	 * Search intent (optional).
	 *
	 * @var string
	 */
	public string $intent = '';

	/**
	 * Origin of each field.
	 *
	 * @var array
	 */
	public array $source = array();

	/**
	 * Known property names that may be overridden.
	 */
	private const FIELDS = array(
		'post_id',
		'post_type',
		'status',
		'title',
		'content',
		'excerpt',
		'slug',
		'seo_title',
		'seo_title_resolved',
		'meta_description',
		'focus_keyword',
		'canonical',
		'noindex',
		'category_ids',
		'language',
		'permalink',
		'intent',
		'source',
	);

	/**
	 * Build a subject from a stored post, then apply overrides.
	 *
	 * @param \WP_Post $post      Post.
	 * @param array    $overrides Property name => value.
	 * @return Subject
	 */
	public static function from_post( \WP_Post $post, array $overrides = array() ): Subject {
		$s            = new self();
		$s->post_id   = (int) $post->ID > 0 ? (int) $post->ID : null;
		$s->post_type = '' !== (string) $post->post_type ? (string) $post->post_type : 'post';
		$s->status    = '' !== (string) $post->post_status ? (string) $post->post_status : 'draft';
		$s->title     = (string) $post->post_title;
		$s->content   = (string) $post->post_content;
		$s->excerpt   = (string) $post->post_excerpt;
		$s->slug      = '' !== (string) $post->post_name ? (string) $post->post_name : sanitize_title( (string) $post->post_title );

		$seo                   = Seo_Adapter::read( $post );
		$s->seo_title          = (string) ( $seo['seo_title'] ?? '' );
		$s->seo_title_resolved = (string) ( $seo['seo_title_resolved'] ?? '' );
		$s->meta_description   = (string) ( $seo['meta_description'] ?? '' );
		$s->focus_keyword      = (string) ( $seo['focus_keyword'] ?? '' );
		$s->canonical          = (string) ( $seo['canonical'] ?? '' );
		$s->noindex            = ! empty( $seo['noindex'] );
		$s->source             = is_array( $seo['source'] ?? null ) ? $seo['source'] : array();

		if ( 'post' === $s->post_type && $s->post_id && function_exists( 'wp_get_post_categories' ) ) {
			$cats            = wp_get_post_categories( $s->post_id );
			$s->category_ids = is_array( $cats ) ? array_values( array_filter( array_map( 'absint', $cats ) ) ) : array();
		}

		$stored_slug = $s->slug;

		// Apply known overrides only.
		foreach ( $overrides as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::FIELDS, true ) ) {
				continue;
			}
			if ( 'source' === $key ) {
				if ( is_array( $value ) ) {
					$s->source = array_merge( $s->source, $value );
				}
				continue;
			}
			$s->assign( $key, $value );
		}

		// Re-resolve SEO title / meta when inputs changed and no explicit resolved value was given.
		$changed_title_input = array_key_exists( 'seo_title', $overrides ) || array_key_exists( 'title', $overrides )
			|| array_key_exists( 'content', $overrides ) || array_key_exists( 'excerpt', $overrides );
		if ( $changed_title_input || array_key_exists( 'meta_description', $overrides ) ) {
			$clone               = clone $post;
			$clone->post_title   = $s->title;
			$clone->post_content = $s->content;
			$clone->post_excerpt = $s->excerpt;
			$clone->post_name    = $s->slug;
			if ( $changed_title_input && ! array_key_exists( 'seo_title_resolved', $overrides ) ) {
				$s->seo_title_resolved = Seo_Adapter::resolve_title( $s->seo_title, $clone );
			}
			if ( array_key_exists( 'meta_description', $overrides ) ) {
				$s->meta_description = Seo_Adapter::resolve_meta( $s->meta_description, $clone );
			}
		}
		if ( '' === $s->seo_title_resolved ) {
			$s->seo_title_resolved = Text::normalize_ws( wp_strip_all_tags( $s->title ) );
		}
		if ( '' === $s->slug ) {
			$s->slug = sanitize_title( $s->title );
		}

		// Permalink.
		if ( ! array_key_exists( 'permalink', $overrides ) || '' === $s->permalink ) {
			if ( 'publish' === (string) $post->post_status && $s->post_id && $stored_slug === $s->slug ) {
				$link         = get_permalink( $post );
				$s->permalink = is_string( $link ) ? $link : '';
			}
			if ( '' === $s->permalink ) {
				$s->permalink = '' !== $s->slug ? home_url( '/' . $s->slug . '/' ) : home_url( '/' );
			}
		}

		return $s;
	}

	/**
	 * Build a subject from request data (validate-content). Unknown keys are ignored.
	 *
	 * @param array $data Raw data.
	 * @return Subject
	 */
	public static function from_array( array $data ): Subject {
		$clean   = array();
		$post_id = isset( $data['post_id'] ) && is_scalar( $data['post_id'] ) ? absint( $data['post_id'] ) : 0;

		if ( array_key_exists( 'title', $data ) && is_scalar( $data['title'] ) ) {
			$clean['title'] = sanitize_text_field( (string) $data['title'] );
		}
		if ( array_key_exists( 'content', $data ) && is_scalar( $data['content'] ) ) {
			$raw              = (string) $data['content'];
			$clean['content'] = current_user_can( 'unfiltered_html' ) ? $raw : wp_kses_post( $raw );
		}
		if ( array_key_exists( 'excerpt', $data ) && is_scalar( $data['excerpt'] ) ) {
			$clean['excerpt'] = sanitize_textarea_field( (string) $data['excerpt'] );
		}
		if ( array_key_exists( 'slug', $data ) && is_scalar( $data['slug'] ) ) {
			$clean['slug'] = sanitize_title( (string) $data['slug'] );
		}
		// SEO title / meta keep their raw markup so META_HTML and %%var%% leftovers can be detected (never output unescaped).
		foreach ( array( 'seo_title', 'meta_description' ) as $k ) {
			if ( array_key_exists( $k, $data ) && is_scalar( $data[ $k ] ) ) {
				$clean[ $k ] = Text::clean_raw( (string) $data[ $k ] );
			}
		}
		foreach ( array( 'focus_keyword', 'intent' ) as $k ) {
			if ( array_key_exists( $k, $data ) && is_scalar( $data[ $k ] ) ) {
				$clean[ $k ] = sanitize_text_field( (string) $data[ $k ] );
			}
		}
		if ( array_key_exists( 'canonical', $data ) && is_scalar( $data['canonical'] ) ) {
			$v                  = trim( (string) $data['canonical'] );
			$clean['canonical'] = '' === $v ? '' : (string) esc_url_raw( $v );
		}
		if ( array_key_exists( 'noindex', $data ) ) {
			$clean['noindex'] = (bool) rest_sanitize_boolean( is_scalar( $data['noindex'] ) ? $data['noindex'] : false );
		}
		if ( array_key_exists( 'post_type', $data ) && is_scalar( $data['post_type'] ) ) {
			$pt                 = sanitize_key( (string) $data['post_type'] );
			$clean['post_type'] = '' !== $pt ? $pt : 'post';
		}
		if ( array_key_exists( 'category_ids', $data ) ) {
			$ids                   = is_array( $data['category_ids'] ) ? $data['category_ids'] : explode( ',', is_scalar( $data['category_ids'] ) ? (string) $data['category_ids'] : '' );
			$ids                   = array_map(
				static function ( $v ) {
					return is_scalar( $v ) ? absint( $v ) : 0;
				},
				$ids
			);
			$clean['category_ids'] = array_values( array_unique( array_filter( $ids ) ) );
		}
		if ( array_key_exists( 'language', $data ) && is_scalar( $data['language'] ) ) {
			$lang              = strtolower( trim( (string) $data['language'] ) );
			$clean['language'] = preg_match( '/^[a-z]{2}$/', $lang ) ? $lang : '';
		}
		if ( array_key_exists( 'status', $data ) && is_scalar( $data['status'] ) ) {
			$st              = sanitize_key( (string) $data['status'] );
			$clean['status'] = '' !== $st ? $st : 'draft';
		}

		$source = array();
		foreach ( array_keys( $clean ) as $k ) {
			$source[ $k ] = 'request';
		}

		// Existing post: fill missing fields from storage / SEO plugin.
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post ) {
				$clean['source'] = $source;
				return self::from_post( $post, $clean );
			}
		}

		$s            = new self();
		$s->post_id   = null;
		$s->post_type = $clean['post_type'] ?? 'post';
		$s->status    = $clean['status'] ?? 'draft';
		$s->title     = $clean['title'] ?? '';
		$s->content   = $clean['content'] ?? '';
		$s->excerpt   = $clean['excerpt'] ?? '';
		$s->slug      = isset( $clean['slug'] ) && '' !== $clean['slug'] ? $clean['slug'] : sanitize_title( $s->title );

		$s->seo_title        = $clean['seo_title'] ?? '';
		$s->meta_description = isset( $clean['meta_description'] ) ? (string) preg_replace( '/\s+/u', ' ', trim( $clean['meta_description'] ) ) : '';
		$s->focus_keyword    = $clean['focus_keyword'] ?? '';
		$s->canonical        = $clean['canonical'] ?? '';
		$s->noindex          = $clean['noindex'] ?? false;
		$s->category_ids     = $clean['category_ids'] ?? array();
		$s->language         = $clean['language'] ?? '';
		$s->intent           = $clean['intent'] ?? '';

		if ( '' !== trim( $s->seo_title ) ) {
			$r = str_ireplace( '%%title%%', $s->title, $s->seo_title );
			$r = (string) preg_replace( '/%%[^%\s]*%%/', '', $r );
			$r = Text::normalize_ws( $r );
			// Collapse dangling separators left by removed variables.
			$r                     = Text::normalize_ws( (string) preg_replace( '/^[\s\-–—|•:·*~]+|[\s\-–—|•:·*~]+$/u', '', $r ) );
			$s->seo_title_resolved = '' !== $r ? $r : $s->title;
		} else {
			$s->seo_title_resolved = $s->title;
		}

		$s->permalink = '' !== $s->slug ? home_url( '/' . $s->slug . '/' ) : home_url( '/' );
		$s->source    = $source;

		return $s;
	}

	/**
	 * SHA-256 hash binding reports, reviews and overrides to this content version.
	 *
	 * @return string
	 */
	public function content_hash(): string {
		$fields = array(
			$this->title,
			Text::normalize_ws( $this->content ),
			$this->excerpt,
			$this->slug,
			$this->seo_title,
			$this->meta_description,
			$this->focus_keyword,
			$this->canonical,
			$this->noindex ? 1 : 0,
			$this->post_type,
		);
		$json   = wp_json_encode( $fields );
		return hash( 'sha256', is_string( $json ) ? $json : serialize( $fields ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	/**
	 * Short summary for verbose report output.
	 *
	 * @return array
	 */
	public function to_summary(): array {
		return array(
			'title'              => $this->title,
			'seo_title_resolved' => $this->seo_title_resolved,
			'meta_description'   => $this->meta_description,
			'focus_keyword'      => $this->focus_keyword,
			'slug'               => $this->slug,
			'permalink'          => $this->permalink,
		);
	}

	/**
	 * Assign a known property with type coercion.
	 *
	 * @param string $key   Property.
	 * @param mixed  $value Value.
	 * @return void
	 */
	private function assign( string $key, $value ): void {
		switch ( $key ) {
			case 'post_id':
				$id            = is_scalar( $value ) ? absint( $value ) : 0;
				$this->post_id = $id > 0 ? $id : null;
				break;
			case 'noindex':
				$this->noindex = is_bool( $value ) ? $value : (bool) rest_sanitize_boolean( is_scalar( $value ) ? $value : false );
				break;
			case 'category_ids':
				$ids                = is_array( $value ) ? $value : array();
				$ids                = array_map(
					static function ( $v ) {
						return is_scalar( $v ) ? absint( $v ) : 0;
					},
					$ids
				);
				$this->category_ids = array_values( array_unique( array_filter( $ids ) ) );
				break;
			case 'post_type':
			case 'status':
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$this->{$key} = sanitize_key( (string) $value );
				}
				break;
			case 'language':
				$lang           = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
				$this->language = preg_match( '/^[a-z]{2}$/', $lang ) ? $lang : '';
				break;
			default:
				if ( is_scalar( $value ) || null === $value ) {
					$this->{$key} = (string) $value;
				}
				break;
		}
	}
}
