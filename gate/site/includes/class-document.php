<?php
/**
 * Parsed content document (paragraphs, headings, links, text).
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Parses raw post_content (never runs shortcodes, blocks rendering or the_content filters).
 */
final class Document {

	/**
	 * HTML5 tags libxml does not know: "Tag xxx invalid" errors for them are ignored.
	 */
	private const HTML5_TAGS = array(
		'section'    => 1,
		'article'    => 1,
		'figure'     => 1,
		'figcaption' => 1,
		'details'    => 1,
		'summary'    => 1,
		'nav'        => 1,
		'aside'      => 1,
		'header'     => 1,
		'footer'     => 1,
		'main'       => 1,
		'mark'       => 1,
		'time'       => 1,
		'picture'    => 1,
		'source'     => 1,
		'video'      => 1,
		'audio'      => 1,
		'track'      => 1,
		'template'   => 1,
		'dialog'     => 1,
		'data'       => 1,
		'wbr'        => 1,
		'bdi'        => 1,
		'svg'        => 1,
		'path'       => 1,
		'g'          => 1,
		'circle'     => 1,
		'rect'       => 1,
		'use'        => 1,
		'canvas'     => 1,
		'progress'   => 1,
		'meter'      => 1,
		'output'     => 1,
	);

	/**
	 * Block-level tags: text is separated by spaces around them.
	 */
	private const BLOCK_SET = array(
		'p'          => 1,
		'div'        => 1,
		'section'    => 1,
		'article'    => 1,
		'h1'         => 1,
		'h2'         => 1,
		'h3'         => 1,
		'h4'         => 1,
		'h5'         => 1,
		'h6'         => 1,
		'li'         => 1,
		'ul'         => 1,
		'ol'         => 1,
		'dl'         => 1,
		'dt'         => 1,
		'dd'         => 1,
		'table'      => 1,
		'thead'      => 1,
		'tbody'      => 1,
		'tfoot'      => 1,
		'tr'         => 1,
		'td'         => 1,
		'th'         => 1,
		'caption'    => 1,
		'br'         => 1,
		'hr'         => 1,
		'blockquote' => 1,
		'figure'     => 1,
		'figcaption' => 1,
		'header'     => 1,
		'footer'     => 1,
		'nav'        => 1,
		'aside'      => 1,
		'main'       => 1,
		'details'    => 1,
		'summary'    => 1,
		'pre'        => 1,
		'address'    => 1,
	);

	/**
	 * Tags that are excluded zones for links and paragraphs.
	 */
	private const ZONE_TAGS = array(
		'nav'    => 1,
		'aside'  => 1,
		'header' => 1,
		'footer' => 1,
	);

	/**
	 * Ancestors that exclude a <p> from the paragraph list.
	 */
	private const PARA_EXCLUDED_TAGS = array(
		'nav'    => 1,
		'aside'  => 1,
		'header' => 1,
		'footer' => 1,
		'figure' => 1,
		'li'     => 1,
		'td'     => 1,
		'th'     => 1,
	);

	/**
	 * Class/id pattern of excluded zones.
	 */
	private const ZONE_PATTERN = '/(toc|table-of-contents|ez-toc|breadcrumb|menu|nav)/i';

	/**
	 * Non-text elements skipped for visible text.
	 */
	private const SKIP_TEXT = array(
		'script'   => 1,
		'style'    => 1,
		'noscript' => 1,
		'template' => 1,
	);

	/** @var string */
	private string $raw = '';
	/** @var string */
	private string $home_scheme = 'https';
	/** @var string */
	private string $home_origin = '';
	/** @var string */
	private string $home_base = '/';
	/** @var string */
	private string $home_host = '';
	/** @var array */
	private array $paragraphs = array();
	/** @var array */
	private array $headings = array();
	/** @var array */
	private array $links = array();
	/** @var string */
	private string $text = '';
	/** @var array */
	private array $html_errors = array();
	/** @var int */
	private int $ld_json = 0;
	/** @var array */
	private array $shortcodes = array();
	/** @var int|null */
	private ?int $word_count = null;

	/**
	 * Private: use from_html().
	 */
	private function __construct() {
	}

	/**
	 * Parse raw post content.
	 *
	 * @param string $content  Raw post_content.
	 * @param string $home_url Home URL used to resolve links (defaults to home_url('/')).
	 * @return self
	 */
	public static function from_html( string $content, string $home_url = '' ): self {
		$doc = new self();
		if ( '' === $home_url && function_exists( 'home_url' ) ) {
			$home_url = (string) home_url( '/' );
		}
		$doc->set_home( $home_url );
		if ( '' !== $content && ! mb_check_encoding( $content, 'UTF-8' ) ) {
			$content = (string) mb_convert_encoding( $content, 'UTF-8', 'UTF-8' );
		}
		$doc->raw        = $content;
		$doc->shortcodes = self::find_shortcodes( $content );

		$html = self::prepare_html( $content );
		if ( '' === trim( $html ) ) {
			return $doc;
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			$doc->text = self::collapse( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			return $doc;
		}
		try {
			$doc->parse( $html );
		} catch ( \Throwable $e ) {
			$doc->text = self::collapse( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		return $doc;
	}

	/**
	 * Counted paragraphs.
	 *
	 * @return array
	 */
	public function paragraphs(): array {
		return $this->paragraphs;
	}

	/**
	 * Headings in document order.
	 *
	 * @return array
	 */
	public function headings(): array {
		return $this->headings;
	}

	/**
	 * All <a href> links.
	 *
	 * @return array
	 */
	public function links(): array {
		return $this->links;
	}

	/**
	 * Links of a counted paragraph (excluded-zone links removed).
	 *
	 * @param int $index 1-based paragraph index.
	 * @return array
	 */
	public function links_in_paragraph( int $index ): array {
		if ( $index < 1 || ! isset( $this->paragraphs[ $index - 1 ] ) ) {
			return array();
		}
		return $this->paragraphs[ $index - 1 ]['links'];
	}

	/**
	 * Visible text, whitespace-normalized.
	 *
	 * @return string
	 */
	public function text(): string {
		return $this->text;
	}

	/**
	 * Text of the first counted paragraph.
	 *
	 * @return string
	 */
	public function first_paragraph_text(): string {
		foreach ( $this->paragraphs as $p ) {
			if ( '' !== $p['text'] ) {
				return $p['text'];
			}
		}
		return '';
	}

	/**
	 * Word count of visible text.
	 *
	 * @return int
	 */
	public function word_count(): int {
		if ( null === $this->word_count ) {
			$this->word_count = Text::word_count( $this->text );
		}
		return $this->word_count;
	}

	/**
	 * Relevant libxml errors.
	 *
	 * @return array
	 */
	public function html_errors(): array {
		return $this->html_errors;
	}

	/**
	 * Number of JSON-LD scripts in content.
	 *
	 * @return int
	 */
	public function has_ld_json(): int {
		return $this->ld_json;
	}

	/**
	 * Shortcode-like tokens in raw content.
	 *
	 * @return array
	 */
	public function shortcode_tokens(): array {
		return $this->shortcodes;
	}

	/**
	 * Raw content.
	 *
	 * @return string
	 */
	public function raw(): string {
		return $this->raw;
	}

	/**
	 * Store home URL parts.
	 *
	 * @param string $home Home URL.
	 */
	private function set_home( string $home ): void {
		$parts  = '' !== $home ? wp_parse_url_safe( $home ) : array();
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path   = (string) ( $parts['path'] ?? '/' );
		if ( '' === $path || '/' !== substr( $path, -1 ) ) {
			$path .= '/';
		}
		$this->home_scheme = '' !== $scheme ? $scheme : 'https';
		$this->home_origin = '' !== $host ? $this->home_scheme . '://' . $host . $port : '';
		$this->home_base   = $this->home_origin . $path;
		$this->home_host   = (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Strip block delimiters, autop classic content.
	 *
	 * @param string $content Raw content.
	 * @return string
	 */
	private static function prepare_html( string $content ): string {
		if ( '' === $content ) {
			return '';
		}
		$has_blocks = function_exists( 'has_blocks' ) ? (bool) has_blocks( $content ) : ( false !== strpos( $content, '<!-- wp:' ) );
		$html       = preg_replace( '/<!--\s*\/?wp:.*?-->/s', '', $content );
		$html       = null === $html ? $content : $html;
		if ( ! $has_blocks && ! preg_match( '/<p[\s>]/i', $html ) ) {
			$html = function_exists( 'wpautop' ) ? (string) wpautop( $html ) : self::simple_autop( $html );
		}
		return $html;
	}

	/**
	 * Minimal autop when WordPress is not loaded.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function simple_autop( string $html ): string {
		$html   = str_replace( array( "\r\n", "\r" ), "\n", $html );
		$chunks = preg_split( '/\n\s*\n/', $html );
		$out    = '';
		foreach ( (array) $chunks as $chunk ) {
			$chunk = trim( (string) $chunk );
			if ( '' === $chunk ) {
				continue;
			}
			if ( preg_match( '/^<(div|h[1-6]|ul|ol|table|blockquote|section|figure|pre|p)[\s>]/i', $chunk ) ) {
				$out .= $chunk . "\n";
			} else {
				$out .= '<p>' . str_replace( "\n", "<br />\n", $chunk ) . "</p>\n";
			}
		}
		return $out;
	}

	/**
	 * Find shortcode tokens.
	 *
	 * @param string $content Raw content.
	 * @return array
	 */
	private static function find_shortcodes( string $content ): array {
		if ( '' === $content || false === strpos( $content, '[' ) ) {
			return array();
		}
		if ( ! preg_match_all( '/\[(\/?)([a-z][a-z0-9_-]*)(\s[^\]]*)?\]/', $content, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $match ) {
			$out[] = array(
				'tag'     => $match[2],
				'raw'     => $match[0],
				'closing' => '/' === $match[1],
			);
			if ( count( $out ) >= 500 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * DOM parsing.
	 *
	 * @param string $html Prepared HTML.
	 */
	private function parse( string $html ): void {
		$prev = libxml_use_internal_errors( true );
		libxml_clear_errors();
		$dom = new \DOMDocument( '1.0', 'UTF-8' );
		$dom->loadHTML(
			'<?xml encoding="utf-8"?><div id="ntqa-root">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_COMPACT
		);
		foreach ( libxml_get_errors() as $err ) {
			if ( $err->level < LIBXML_ERR_ERROR ) {
				continue;
			}
			$msg = trim( (string) $err->message );
			if ( preg_match( '/^Tag\s+([a-z0-9\-]+)\s+invalid/i', $msg, $mm ) && isset( self::HTML5_TAGS[ strtolower( $mm[1] ) ] ) ) {
				continue;
			}
			if ( count( $this->html_errors ) < 50 ) {
				$this->html_errors[] = array(
					'message' => $msg,
					'line'    => (int) $err->line,
				);
			}
		}
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$xpath = new \DOMXPath( $dom );

		// JSON-LD count, then drop non-visible nodes.
		$remove  = array();
		$scripts = $xpath->query( '//script|//style|//noscript|//template' );
		if ( $scripts ) {
			foreach ( $scripts as $node ) {
				if ( $node instanceof \DOMElement && 'script' === strtolower( $node->nodeName )
					&& 'application/ld+json' === strtolower( trim( $node->getAttribute( 'type' ) ) ) ) {
					++$this->ld_json;
				}
				$remove[] = $node;
			}
		}
		foreach ( $remove as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}

		// Headings.
		$hs = $xpath->query( '//h1|//h2|//h3|//h4|//h5|//h6' );
		if ( $hs ) {
			$i = 0;
			foreach ( $hs as $h ) {
				++$i;
				$this->headings[] = array(
					'level' => (int) substr( strtolower( $h->nodeName ), 1 ),
					'text'  => self::node_text( $h ),
					'index' => $i,
				);
			}
		}

		// Paragraphs.
		$ps = $xpath->query( '//p' );
		if ( $ps ) {
			$idx = 0;
			foreach ( $ps as $p ) {
				if ( ! $p instanceof \DOMElement || self::in_zone( $p, self::PARA_EXCLUDED_TAGS ) ) {
					continue;
				}
				++$idx;
				$p->setAttribute( 'data-ntqa-pidx', (string) $idx );
				$text               = self::node_text( $p );
				$this->paragraphs[] = array(
					'index'        => $idx,
					'text'         => $text,
					'html_excerpt' => mb_substr( $text, 0, 160, 'UTF-8' ),
					'links'        => array(),
				);
			}
		}

		// Links.
		$as = $xpath->query( '//a[@href]' );
		if ( $as ) {
			foreach ( $as as $a ) {
				if ( ! $a instanceof \DOMElement ) {
					continue;
				}
				$href     = trim( $a->getAttribute( 'href' ) );
				$anchor   = self::node_text( $a );
				$in_zone  = self::in_zone( $a, self::ZONE_TAGS );
				$resolved = $this->resolve( $href );
				$p_index  = null;
				if ( ! $in_zone ) {
					$p = $a->parentNode;
					while ( $p instanceof \DOMElement && 'p' !== strtolower( $p->nodeName ) ) {
						$p = $p->parentNode;
					}
					if ( $p instanceof \DOMElement && $p->hasAttribute( 'data-ntqa-pidx' ) ) {
						$p_index = (int) $p->getAttribute( 'data-ntqa-pidx' );
					}
				}
				$link          = array(
					'href'             => $href,
					'abs'              => $resolved['abs'],
					'anchor'           => $anchor,
					'rel'              => trim( $a->getAttribute( 'rel' ) ),
					'is_internal'      => $resolved['internal'],
					'is_media'         => self::is_media( $resolved['abs'] ),
					'image_only'       => '' === $anchor && $a->getElementsByTagName( 'img' )->length > 0,
					'paragraph_index'  => $p_index,
					'in_excluded_zone' => $in_zone,
				);
				$this->links[] = $link;
				if ( null !== $p_index && isset( $this->paragraphs[ $p_index - 1 ] ) ) {
					$this->paragraphs[ $p_index - 1 ]['links'][] = $link;
				}
			}
		}

		$this->text = self::node_text( $dom );
	}

	/**
	 * True when the node itself or an ancestor is an excluded zone.
	 *
	 * @param \DOMElement $node Node.
	 * @param array       $tags Excluded tag set.
	 * @return bool
	 */
	private static function in_zone( \DOMElement $node, array $tags ): bool {
		$cur  = $node;
		$self = true;
		while ( $cur instanceof \DOMElement ) {
			$tag = strtolower( $cur->nodeName );
			if ( ! $self && isset( $tags[ $tag ] ) ) {
				return true;
			}
			$cls = $cur->getAttribute( 'class' );
			if ( '' !== $cls && preg_match( self::ZONE_PATTERN, $cls ) ) {
				return true;
			}
			$id = $cur->getAttribute( 'id' );
			if ( '' !== $id && 'ntqa-root' !== $id && preg_match( self::ZONE_PATTERN, $id ) ) {
				return true;
			}
			$self = false;
			$cur  = $cur->parentNode;
		}
		return false;
	}

	/**
	 * Visible text of a node with spaces around block elements.
	 *
	 * @param \DOMNode $node Node.
	 * @return string
	 */
	private static function node_text( \DOMNode $node ): string {
		$buf = '';
		self::collect_text( $node, $buf );
		return self::collapse( $buf );
	}

	/**
	 * Recursive text collector.
	 *
	 * @param \DOMNode $node Node.
	 * @param string   $buf  Buffer.
	 */
	private static function collect_text( \DOMNode $node, string &$buf ): void {
		if ( ! $node->hasChildNodes() ) {
			return;
		}
		foreach ( $node->childNodes as $child ) {
			if ( $child instanceof \DOMText ) {
				$buf .= $child->nodeValue;
				continue;
			}
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}
			$tag = strtolower( $child->nodeName );
			if ( isset( self::SKIP_TEXT[ $tag ] ) ) {
				continue;
			}
			$block = isset( self::BLOCK_SET[ $tag ] );
			if ( $block ) {
				$buf .= ' ';
			}
			self::collect_text( $child, $buf );
			if ( $block ) {
				$buf .= ' ';
			}
		}
	}

	/**
	 * Collapse whitespace (no entity decoding).
	 *
	 * @param string $s Input.
	 * @return string
	 */
	private static function collapse( string $s ): string {
		$r = preg_replace( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', $s );
		return trim( null === $r ? $s : $r );
	}

	/**
	 * Resolve href to absolute URL and internal flag.
	 *
	 * @param string $href Raw href.
	 * @return array{abs:string,internal:bool}
	 */
	private function resolve( string $href ): array {
		if ( '' === $href ) {
			return array(
				'abs'      => '',
				'internal' => false,
			);
		}
		if ( '#' === $href[0] || preg_match( '/^(mailto|tel|sms|javascript|data|callto|skype|fax|geo|whatsapp|viber|zalo):/i', $href ) ) {
			return array(
				'abs'      => $href,
				'internal' => false,
			);
		}
		$relative = false;
		if ( 0 === strpos( $href, '//' ) ) {
			$abs = $this->home_scheme . ':' . $href;
		} elseif ( preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $href ) ) {
			$abs = $href;
		} elseif ( '/' === $href[0] ) {
			$abs      = $this->home_origin . $href;
			$relative = true;
		} else {
			$rel = $href;
			while ( 0 === strpos( $rel, './' ) ) {
				$rel = substr( $rel, 2 );
			}
			$abs      = $this->home_base . $rel;
			$relative = true;
		}
		if ( $relative ) {
			return array(
				'abs'      => $abs,
				'internal' => true,
			);
		}
		$parts    = wp_parse_url_safe( $abs );
		$scheme   = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host     = (string) preg_replace( '/^www\./', '', strtolower( (string) ( $parts['host'] ?? '' ) ) );
		$internal = in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $host && '' !== $this->home_host && $host === $this->home_host;
		return array(
			'abs'      => $abs,
			'internal' => $internal,
		);
	}

	/**
	 * Media link (uploads or image/pdf extension).
	 *
	 * @param string $abs Absolute URL.
	 * @return bool
	 */
	private static function is_media( string $abs ): bool {
		if ( '' === $abs || ! preg_match( '/^https?:/i', $abs ) ) {
			return false;
		}
		$parts = wp_parse_url_safe( $abs );
		$path  = strtolower( (string) ( $parts['path'] ?? '' ) );
		if ( '' === $path ) {
			return false;
		}
		if ( false !== strpos( $path, '/wp-content/uploads/' ) ) {
			return true;
		}
		return 1 === preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|tiff?|ico|heic|pdf)$/i', $path );
	}
}

/**
 * Safe parse_url wrapper (namespaced helper, never fatals).
 *
 * @param string $url URL.
 * @return array
 */
function wp_parse_url_safe( string $url ): array {
	$p = function_exists( 'wp_parse_url' ) ? \wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	return is_array( $p ) ? $p : array();
}
