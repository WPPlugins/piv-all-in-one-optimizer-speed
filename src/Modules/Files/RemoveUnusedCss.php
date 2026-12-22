<?php
namespace Lumen\Modules\Files;

use Lumen\Modules\Files\Rucss\Dynamic;
use Lumen\Modules\Files\Rucss\Engine;
use Lumen\Modules\Files\Rucss\Vocabulary;
use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Matcher;
use Lumen\Support\Options;
use Lumen\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Removing unused CSS. For each page a vocabulary is analyzed (classes, ids, tags from the HTML +
 * string literals of local scripts), and stylesheets are replaced with versions containing only the needed rules.
 * The result is cached by the page fingerprint, so changed content produces a new cache.
 */
final class RemoveUnusedCss {

	private const MAX_INPUT = 3145728; // 3 MB in total

	public static function dir(): string {
		return \Lumen\Support\Paths::dir( 'rucss' );
	}

	public static function clear(): int {
		return Files::clear_dir( self::dir() );
	}

	/** Removes the cache that has not been accessed for 14 days (JS vocabularies: 60 days). */
	public static function cleanup(): void {
		Dynamic::cleanup();
		foreach ( glob( self::dir() . '*.json' ) ?: [] as $file ) {
			$limit = strpos( basename( $file ), 'js-' ) === 0 ? 60 : 14;
			if ( filemtime( $file ) < time() - $limit * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	public function boot(): void {
		if ( ! Options::is_on( 'files', 'remove_unused_css' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 25 );
		add_action( 'lumen_rucss_cleanup', [ self::class, 'cleanup' ] );
		Dynamic::boot_frontend();
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( 'lumen_rucss_cleanup' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'lumen_rucss_cleanup' );
			}
		} );
	}

	public function process( string $html ): string {
		if ( ( defined( 'DONOTRUCSS' ) && DONOTRUCSS ) || ( is_user_logged_in() && ! apply_filters( 'lumen_rucss_logged_in', false ) ) ) {
			return $html;
		}
		$safelist = array_values( array_filter( (array) Options::get( 'files', 'remove_unused_css_safelist', [] ), 'strlen' ) );
		$files    = array_values( array_filter( $safelist, static fn( $e ) => strpos( $e, '/' ) !== false || stripos( $e, '.css' ) !== false ) );

		$this->nonce = Html::nonce( $html );
		$store       = [];
		$masked      = Html::mask( $html, $store, 'script' );
		$items       = $this->collect( $masked, $files );
		if ( ! $items ) {
			return $html;
		}

		$vocab = Vocabulary::from_html( $html );
		$vocab->set_safelist( $safelist );
		// Class names that scripts were seen adding after load (learned from visitors) count as present.
		if ( Dynamic::enabled() ) {
			foreach ( Dynamic::tokens() as $name ) {
				$vocab->classes[ $name ] = true;
			}
		}
		$scripts = $this->scripts( $html );

		$sig = [ LUMEN_VERSION, $vocab->hash(), implode( "\n", $safelist ) ];
		foreach ( $items as $item ) {
			$sig[] = $item['key'];
		}
		foreach ( $scripts as $script ) {
			$sig[] = $script['key'];
		}
		$fp    = md5( implode( '|', $sig ) );
		$cache = self::dir() . $fp . '.json';

		$data = null;
		if ( is_file( $cache ) ) {
			$data = json_decode( (string) file_get_contents( $cache ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( is_array( $data ) && ( filemtime( $cache ) < time() - DAY_IN_SECONDS ) ) {
				@touch( $cache ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Updates the age of a plugin-owned local cache file without initializing filesystem credentials.
			}
		}
		if ( ! is_array( $data ) || count( $data['items'] ?? [] ) !== count( $items ) ) {
			$data = $this->generate( $items, $vocab, $scripts, $fp, $cache );
			if ( $data === null ) {
				return $html;
			}
		}

		// Replace from the end so offsets do not shift.
		for ( $i = count( $items ) - 1; $i >= 0; $i-- ) {
			$item = $items[ $i ];
			$css  = str_ireplace( '</style', '<\/style', (string) $data['items'][ $i ] );
			$new  = $this->render( $item, $css );
			$masked = substr_replace( $masked, $new, $item['pos'], strlen( $item['tag'] ) );
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && isset( $data['before'], $data['after'] ) ) {
			$masked = \Lumen\Support\Rx::replace( '#</head>#i', sprintf( "<!-- All-in-One Optimizer: CSS %s → %s -->\n</head>", size_format( $data['before'] ), size_format( $data['after'] ) ), $masked, 1 );
		}
		return Html::unmask( $masked, $store );
	}

	/** @return array<int,array<string,mixed>> */
	private function collect( string $masked, array $file_patterns ): array {
		if ( ! preg_match_all( '#<link\b[^>]*>|<style\b[^>]*>.*?</style>#is', $masked, $m, PREG_OFFSET_CAPTURE ) ) {
			return [];
		}
		$lists = $this->exclusion_lists();
		$items = [];

		foreach ( $m[0] as [ $tag, $pos ] ) {
			if ( stripos( $tag, '<link' ) === 0 ) {
				$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $tag, '>' ) ) );
				$rel  = array_filter( preg_split( '#\s+#', strtolower( (string) ( $atts['rel'] ?? '' ) ) ) );
				$href = html_entity_decode( (string) ( $atts['href'] ?? '' ), ENT_QUOTES );
				$media = strtolower( trim( (string) ( $atts['media'] ?? '' ) ) );
				if ( $href === '' || ! in_array( 'stylesheet', $rel, true ) || in_array( 'alternate', $rel, true ) || array_key_exists( 'disabled', $atts )
					|| array_key_exists( 'data-no-rucss', $atts ) || ! in_array( $media, [ '', 'all' ], true ) || ! preg_match( '#\.css$#i', (string) wp_parse_url( $href, PHP_URL_PATH ) ) ) {
					continue;
				}
				if ( $file_patterns && Matcher::any( $href, $file_patterns ) ) {
					continue;
				}
				$file = Files::from_url( $href );
				if ( ! $file ) {
					continue;
				}
				$abs = strtok( Url::resolve( $href, home_url( '/' ) ), '?' );
				$items[] = [
					'kind' => 'link', 'tag' => $tag, 'pos' => $pos, 'file' => $file, 'base' => (string) $abs, 'href' => $href,
					'id'   => (string) ( $atts['id'] ?? '' ), 'key' => 'f:' . md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) ),
				];
				continue;
			}

			if ( ! preg_match( '#^<style\b([^>]*)>(.*)</style>$#is', $tag, $sm ) ) {
				continue;
			}
			$atts    = Html::atts( $sm[1] );
			$content = $sm[2];
			$type    = strtolower( (string) ( $atts['type'] ?? '' ) );
			$media   = strtolower( trim( (string) ( $atts['media'] ?? '' ) ) );
			if ( trim( $content ) === '' || ( $type !== '' && $type !== 'text/css' ) || ! in_array( $media, [ '', 'all' ], true ) || array_key_exists( 'data-no-rucss', $atts ) ) {
				continue;
			}
			if ( $this->contains_any( $sm[1], $lists['attributes'] ) || $this->contains_any( $content, $lists['content'] ) || strpos( $content, 'lmn-bg-' ) !== false ) {
				continue;
			}
			$items[] = [ 'kind' => 'style', 'tag' => $tag, 'pos' => $pos, 'attrs' => $sm[1], 'content' => $content, 'key' => 's:' . md5( $content ) ];
		}
		return $items;
	}

	private function contains_any( string $haystack, array $needles ): bool {
		foreach ( $needles as $needle ) {
			if ( $needle !== '' && strpos( $haystack, $needle ) !== false ) {
				return true;
			}
		}
		return false;
	}

	private function exclusion_lists(): array {
		$file = LUMEN_DIR . 'data/rucss-exclusions.json';
		$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : []; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$data = is_array( $data ) ? $data : [];
		return [
			'attributes' => (array) apply_filters( 'lumen_rucss_inline_atts_exclusions', $data['attributes'] ?? [] ),
			'content'    => (array) apply_filters( 'lumen_rucss_inline_content_exclusions', $data['content'] ?? [] ),
		];
	}

	/** Local scripts of the page (their string literals add possible dynamic classes). */
	private function scripts( string $html ): array {
		$out = [];
		if ( preg_match_all( '#<script\b[^>]*\s(?:data-lumen-src|src)\s*=\s*(?:"([^"]+)"|\'([^\']+)\')#i', $html, $m ) ) {
			foreach ( array_unique( array_merge( array_filter( $m[1] ), array_filter( $m[2] ) ) ) as $src ) {
				$src  = html_entity_decode( $src, ENT_QUOTES );
				$file = Files::from_url( $src );
				if ( $file && preg_match( '#\.js$#i', $file ) ) {
					$out[] = [ 'file' => $file, 'key' => 'j:' . md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) ) ];
				}
			}
		}
		return $out;
	}

	private function js_tokens( array $script ): array {
		$cache = self::dir() . 'js-' . substr( $script['key'], 2 ) . '.json';
		if ( is_file( $cache ) ) {
			$tokens = json_decode( (string) file_get_contents( $cache ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( is_array( $tokens ) ) {
				return $tokens;
			}
		}
		// A very large bundle cannot be scanned safely; giving up here leaves the page's CSS untouched.
		if ( (int) @filesize( $script['file'] ) > 2 * MB_IN_BYTES ) {
			throw new \RuntimeException( 'budget' );
		}
		$tokens = Vocabulary::js_tokens( (string) file_get_contents( $script['file'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		@file_put_contents( $cache, wp_json_encode( $tokens ) );
		return $tokens;
	}

	private function generate( array $items, Vocabulary $vocab, array $scripts, string $fp, string $cache ): ?array {
		if ( get_transient( 'lumen_rucss_fail_' . $fp ) || ! wp_mkdir_p( self::dir() ) ) {
			return null;
		}
		if ( ! is_file( self::dir() . 'index.php' ) ) {
			@file_put_contents( self::dir() . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		$deadline = microtime( true ) + 6;
		$total    = 0;
		$out      = [];
		$before   = 0;
		$after    = 0;

		try {
			foreach ( $scripts as $script ) {
				if ( microtime( true ) > $deadline ) {
					throw new \RuntimeException( 'budget' );
				}
				$vocab->add_js_tokens( $this->js_tokens( $script ) );
			}
			foreach ( $items as $item ) {
				$css    = $item['kind'] === 'link' ? (string) file_get_contents( $item['file'] ) : $item['content']; // phpcs:ignore WordPress.WP.AlternativeFunctions
				$total += strlen( $css );
				if ( $total > self::MAX_INPUT || microtime( true ) > $deadline ) {
					throw new \RuntimeException( 'budget' );
				}
				$used     = Engine::run( $css, $vocab, $item['kind'] === 'link' ? $item['base'] : home_url( '/' ) );
				$before  += strlen( $css );
				$after   += strlen( $used );
				$out[]    = $used;
			}
		} catch ( \Throwable $e ) {
			set_transient( 'lumen_rucss_fail_' . $fp, 1, 5 * MINUTE_IN_SECONDS );
			return null;
		}

		$data = [ 'items' => $out, 'before' => $before, 'after' => $after ];
		$tmp  = $cache . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( @file_put_contents( $tmp, wp_json_encode( $data ) ) === false || ! @rename( $tmp, $cache ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement keeps readers from seeing a partial cache file.
			wp_delete_file( $tmp );
		}
		return $data;
	}

	/** @var string CSP nonce of the page being processed. */
	private string $nonce = '';

	private function render( array $item, string $css ): string {
		if ( trim( $css ) === '' ) {
			return '';
		}
		if ( $item['kind'] === 'link' ) {
			$attrs = ( $item['id'] !== '' ? ' id="' . esc_attr( $item['id'] ) . '"' : '' ) . ' data-lumen-usedcss="' . esc_attr( $item['href'] ) . '"'
				. ( '' !== $this->nonce ? ' nonce="' . esc_attr( $this->nonce ) . '"' : '' ); // strict style-src policies need the page's nonce on the inlined copy
			return '<style' . $attrs . '>' . $css . '</style>';
		}
		return '<style' . $item['attrs'] . '>' . $css . '</style>';
	}
}
