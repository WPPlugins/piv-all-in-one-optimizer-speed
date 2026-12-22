<?php
namespace Lumen\Modules\Files\Rucss;

defined( 'ABSPATH' ) || exit;

/**
 * Page vocabulary: classes, ids, tags from the HTML, data-* attributes, and string literals from scripts
 * that may add classes later (for example, addClass('is-open')).
 */
final class Vocabulary {

	/** Tags that are always considered available. */
	private const ALWAYS_TAGS = [
		'html', 'body', 'head', 'div', 'span', 'a', 'p', 'ul', 'ol', 'li', 'img', 'button', 'input', 'select', 'option',
		'textarea', 'form', 'label', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'tr', 'td', 'th', 'thead', 'tbody',
		'section', 'article', 'header', 'footer', 'nav', 'main', 'aside', 'strong', 'em', 'b', 'i', 'br', 'hr',
	];

	/** Exact "dynamic" classes added by scripts (component states). */
	private const STATE_CLASSES = [
		'active', 'open', 'opened', 'show', 'shown', 'visible', 'hidden', 'hide', 'fade', 'in', 'collapse', 'collapsing',
		'collapsed', 'expanded', 'current', 'selected', 'disabled', 'loading', 'loaded', 'lazyload', 'lazyloaded',
		'lazyloading', 'error', 'success', 'sticky', 'fixed', 'scrolled', 'animated', 'no-js', 'js', 'admin-bar',
		'logged-in', 'focus', 'focused', 'checked', 'invalid', 'valid',
	];

	private const STATE_PREFIXES = [ 'is-', 'js-', 'has-js', 'no-js' ];

	public array $classes  = [];
	public array $ids      = [];
	public array $tags     = [];
	public array $words    = [];
	public array $prefixes = [];

	/** Strict mode (critical CSS): only classes, ids and tags that were really seen are available - no state-class or script-literal guesses. */
	public bool $strict = false;

	private array $safe_classes = [];
	private array $safe_ids     = [];
	private array $safe_tags    = [];

	public function __construct() {
		$this->tags = array_fill_keys( self::ALWAYS_TAGS, true );
	}

	/* ---------- Population ---------- */

	public static function from_html( string $html ): self {
		$v = new self();

		if ( preg_match_all( '#\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $html, $m ) ) {
			foreach ( array_merge( $m[1], $m[2] ) as $value ) {
				foreach ( preg_split( '#\s+#', trim( html_entity_decode( $value, ENT_QUOTES ) ) ) as $token ) {
					if ( $token !== '' ) {
						$v->classes[ $token ] = true;
					}
				}
			}
		}
		if ( preg_match_all( '#\sid\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $html, $m ) ) {
			foreach ( array_merge( $m[1], $m[2] ) as $value ) {
				if ( $value !== '' ) {
					$v->ids[ $value ] = true;
				}
			}
		}
		if ( preg_match_all( '#<([a-zA-Z][\w:-]*)#', $html, $m ) ) {
			foreach ( $m[1] as $tag ) {
				$v->tags[ strtolower( $tag ) ] = true;
			}
		}
		// data-* values (they often contain class names: data-settings, data-options).
		if ( preg_match_all( '#\sdata-[\w-]+\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $html, $m ) ) {
			foreach ( array_merge( $m[1], $m[2] ) as $value ) {
				foreach ( preg_split( '#[^\w-]+#', html_entity_decode( $value, ENT_QUOTES ) ) as $word ) {
					if ( $word !== '' && strlen( $word ) <= 60 ) {
						$v->words[ $word ] = true;
					}
				}
			}
		}
		// Inline scripts.
		if ( preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $script ) {
				if ( stripos( $script[1], ' src' ) !== false || stripos( $script[1], 'ld+json' ) !== false || trim( $script[2] ) === '' ) {
					continue;
				}
				$v->add_js_tokens( self::js_tokens( $script[2] ) );
			}
		}
		return $v;
	}

	public function add_js_tokens( array $tokens ): void {
		foreach ( $tokens as $token ) {
			$last = substr( $token, -1 );
			if ( ( $last === '-' || $last === '_' ) && strlen( $token ) >= 3 ) {
				$this->prefixes[ $token ] = true;
			}
			$this->words[ $token ] = true;
		}
	}

	/** User safelist: .class, #id, tag (files are handled separately). */
	public function set_safelist( array $entries ): void {
		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( $entry === '' || strpos( $entry, '/' ) !== false || stripos( $entry, '.css' ) !== false ) {
				continue;
			}
			if ( $entry[0] === '.' ) {
				$this->safe_classes[ substr( $entry, 1 ) ] = true;
			} elseif ( $entry[0] === '#' ) {
				$this->safe_ids[ substr( $entry, 1 ) ] = true;
			} else {
				$this->safe_tags[ strtolower( $entry ) ] = true;
			}
		}
	}

	/* ---------- Queries ---------- */

	public function has_class( string $c ): bool {
		if ( $this->strict ) {
			return isset( $this->classes[ $c ] ) || isset( $this->safe_classes[ $c ] );
		}
		if ( isset( $this->classes[ $c ] ) || isset( $this->words[ $c ] ) || isset( $this->safe_classes[ $c ] ) || in_array( $c, self::STATE_CLASSES, true ) ) {
			return true;
		}
		foreach ( self::STATE_PREFIXES as $p ) {
			if ( strncmp( $c, $p, strlen( $p ) ) === 0 ) {
				return true;
			}
		}
		foreach ( $this->prefixes as $p => $_ ) {
			if ( strncmp( $c, $p, strlen( $p ) ) === 0 ) {
				return true;
			}
		}
		return false;
	}

	public function has_id( string $id ): bool {
		if ( $this->strict ) {
			return isset( $this->ids[ $id ] ) || isset( $this->safe_ids[ $id ] );
		}
		return isset( $this->ids[ $id ] ) || isset( $this->words[ $id ] ) || isset( $this->safe_ids[ $id ] );
	}

	public function has_tag( string $tag ): bool {
		$tag = strtolower( $tag );
		if ( $this->strict ) {
			return isset( $this->tags[ $tag ] ) || isset( $this->safe_tags[ $tag ] );
		}
		return isset( $this->tags[ $tag ] ) || isset( $this->words[ $tag ] ) || isset( $this->safe_tags[ $tag ] );
	}

	/** Vocabulary fingerprint (for the cache key). Independent of order. */
	public function hash(): string {
		$parts = [];
		foreach ( [ 'c' => $this->classes, 'i' => $this->ids, 't' => $this->tags, 'w' => $this->words ] as $prefix => $set ) {
			$keys = array_map( 'strval', array_keys( $set ) );
			sort( $keys, SORT_STRING );
			$parts[] = $prefix . ':' . md5( implode( "\n", $keys ) );
		}
		return md5( implode( '|', $parts ) );
	}

	/* ---------- JavaScript literals ---------- */

	/** @return string[] unique tokens from all string literals */
	public static function js_tokens( string $js ): array {
		$tokens = [];
		if ( preg_match_all( '#"((?:[^"\\\\\n]++|\\\\.)*+)"|\'((?:[^\'\\\\\n]++|\\\\.)*+)\'|`((?:[^`\\\\]++|\\\\.)*+)`#s', $js, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $lit ) {
				$text = $lit[1] !== '' ? $lit[1] : ( $lit[2] ?? '' );
				$text = $text !== '' ? $text : ( $lit[3] ?? '' );
				if ( $text === '' || strlen( $text ) > 800 ) {
					continue;
				}
				foreach ( preg_split( '#[\s,>+~\[\]()=*"\']+#', $text, -1, PREG_SPLIT_NO_EMPTY ) as $piece ) {
					foreach ( explode( '.', ltrim( $piece, '.#' ) ) as $word ) {
						$word = ltrim( $word, '#' );
						if ( $word !== '' && strlen( $word ) <= 80 && preg_match( '#^[A-Za-z_-][\w:/-]*$#', $word ) ) {
							$tokens[ $word ] = true;
						}
					}
				}
			}
		}
		return array_map( 'strval', array_keys( $tokens ) );
	}
}
