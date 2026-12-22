<?php
namespace Lumen\Modules\Files;

use Lumen\Support\Buffer;
use Lumen\Support\Html;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Delayed JavaScript execution: scripts get type="text/lumenlazyloadscript",
 * and assets/delay-js.min.js runs them after the first user interaction.
 */
final class DelayJs {

	private const ALLOWED_TYPES = [
		'text/javascript', 'module', 'application/javascript', 'application/ecmascript', 'application/x-ecmascript',
		'application/x-javascript', 'text/ecmascript', 'text/javascript1.0', 'text/javascript1.1', 'text/javascript1.2',
		'text/javascript1.3', 'text/javascript1.4', 'text/javascript1.5', 'text/jscript', 'text/livescript',
		'text/x-ecmascript', 'text/x-javascript',
	];

	private const OWN = [ 'lumen-lazyload', 'LumenLazy', 'lumen-preload-links', 'LumenPreloadLinks', 'LumenDelay', 'lumen-delay', 'LumenBgPairs' ];

	private array $patterns = [];
	/** One alternation of all exclusion patterns: a single preg_match per script instead of one per pattern. '' = could not be built. */
	private ?string $combined = null;

	public function boot(): void {
		if ( ! Options::is_on( 'files', 'delay_js' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 40 );
	}

	/** Exclusion regular expressions (applied to the whole script tag, case-insensitive). */
	public function patterns(): array {
		$user = array_map( static fn( $p ) => str_replace( '+', '\+', (string) $p ), (array) Options::get( 'files', 'delay_js_exclusions', [] ) );
		$list = array_merge(
			DelayLists::defaults(),
			self::OWN,
			$user,
			(array) Options::get( 'files', 'delay_js_selected_exclusions', [] )
		);
		if ( Options::is_on( 'files', 'delay_js_execution_safe_mode' ) ) {
			$list = array_merge( $list, [
				'\/jquery(-migrate)?-?([0-9.]+)?(.min|.slim|.slim.min)?.js(\?(.*))?( |\'|"|>)',
				'js-(before|after)',
				'(?:/wp-content/|/wp-includes/)(.*)',
			] );
		}
		$list = (array) apply_filters( 'lumen_delay_js_exclusions', $list );

		$out = [];
		foreach ( $list as $pattern ) {
			$pattern = str_replace( [ '?ver', '#' ], [ '\?ver', '\#' ], (string) $pattern );
			if ( $pattern !== '' && @preg_match( '#' . $pattern . '#i', '' ) !== false ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$out[] = $pattern;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public function process( string $html ): string {
		if ( defined( 'DONOTDELAYJS' ) && DONOTDELAYJS ) {
			return $html;
		}
		$runtime = $this->runtime();
		if ( $runtime === '' || ! preg_match( '#<head\b[^>]*>#i', $html ) ) {
			return $html;
		}
		$this->patterns = $this->patterns();

		$store = [];
		$m     = Html::mask( $html, $store );
		$m     = \Lumen\Support\Rx::callback( '#<(svg|xmp)\b.*?</\1>#is', static function ( $x ) use ( &$store ) {
			if ( stripos( $x[0], '<script' ) === false ) {
				return $x[0];
			}
			$key           = "\x00LMNS" . count( $store ) . "\x00";
			$store[ $key ] = $x[0];
			return $key;
		}, $m );

		$m = \Lumen\Support\Rx::callback( '#<script\b([^>]*)>(.*?)</script>#is', [ $this, 'script' ], $m );
		$m = $this->insert_runtime( $m, $runtime );
		return Html::unmask( $m, $store );
	}

	private function excluded( string $tag ): bool {
		if ( ! $this->patterns ) {
			return false;
		}
		if ( null === $this->combined ) {
			$regex          = '#(?:' . implode( ')|(?:', $this->patterns ) . ')#i';
			$this->combined = false !== @preg_match( $regex, '' ) ? $regex : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Falls back to per-pattern matching when the combined expression does not compile.
		}
		if ( '' !== $this->combined ) {
			return (bool) preg_match( $this->combined, $tag );
		}
		foreach ( $this->patterns as $pattern ) {
			if ( preg_match( '#' . $pattern . '#i', $tag ) ) {
				return true;
			}
		}
		return false;
	}

	public function script( array $m ): string {
		$atts = Html::atts( $m[1] );
		if ( array_key_exists( 'data-no-delay', $atts ) ) {
			return $m[0];
		}
		$type = trim( (string) ( $atts['type'] ?? '' ) );
		if ( $type !== '' && ! in_array( strtolower( $type ), self::ALLOWED_TYPES, true ) ) {
			return $m[0];
		}
		// The exclusion regex is the expensive check (it scans inline bodies too), so it runs last.
		if ( $this->excluded( $m[0] ) ) {
			return $m[0];
		}

		$new = [ 'type' => 'text/lumenlazyloadscript' ];
		foreach ( $atts as $name => $value ) {
			if ( $name === 'type' ) {
				$new['data-lumen-type'] = $value;
			} elseif ( $name === 'src' ) {
				$new['data-lumen-src'] = $value;
			} else {
				$new[ $name ] = $value;
			}
		}
		return '<script ' . Html::atts_string( $new ) . '>' . $m[2] . '</script>';
	}

	private function runtime(): string {
		static $code = null;
		if ( $code === null ) {
			$file = LUMEN_DIR . 'assets/delay-js.min.js';
			$code = is_file( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $code;
	}

	private function insert_runtime( string $html, string $runtime ): string {
		$timeout = (int) apply_filters( 'lumen_delay_js_timeout', max( 0, (int) Options::get( 'files', 'delay_js_timeout', 10 ) ) );
		$nonce   = preg_match( '#<script\b[^>]*\snonce\s*=\s*["\']([^"\']+)["\']#i', $html, $nm ) ? ' nonce="' . esc_attr( $nm[1] ) . '"' : '';
		$tag     = '<script' . $nonce . '>' . ( $timeout > 0 ? 'window.LumenDelay={"timeout":' . $timeout . '};' : '' ) . $runtime . '</script>';

		// Linear scan instead of a tempered-dot regex (that exhausts the PCRE JIT stack on a large <head>).
		if ( preg_match( '#<head\b[^>]*>#i', $html, $h, PREG_OFFSET_CAPTURE ) ) {
			$start = $h[0][1] + strlen( $h[0][0] );
			$end   = stripos( $html, '</head>', $start );
			$head  = substr( $html, $start, false === $end ? null : $end - $start );
			if ( preg_match( '#<meta\b[^>]*charset[^>]*>#i', $head, $m, PREG_OFFSET_CAPTURE ) ) {
				$pos = $start + $m[0][1] + strlen( $m[0][0] );
				return substr_replace( $html, $tag, $pos, 0 );
			}
		}
		return \Lumen\Support\Rx::replace( '#<head\b[^>]*>#i', '$0' . str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $tag ), $html, 1 );
	}
}
