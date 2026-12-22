<?php
namespace Lumen\Cache;

use Lumen\Support\Buffer;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the finished page to the file cache (after all plugin optimizations, so the final HTML is cached).
 */
final class Writer {

	public function boot(): void {
		if ( ! Config::enabled() ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'write' ], 100 );
	}

	private function header( string $state ): void {
		if ( ! headers_sent() ) {
			header( 'X-Lumen-Cache: ' . $state );
		}
	}

	/** Reason for not caching, or '' if caching is allowed. */
	private function reason( array $rules, string $html ): string {
		if ( ! $rules['ok'] ) {
			return (string) ( $rules['reason'] ?? 'rules' );
		}
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return 'donotcachepage';
		}
		if ( (int) http_response_code() !== 200 || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview() || is_embed() ) {
			return 'not-cacheable-page';
		}
		if ( function_exists( 'post_password_required' ) && is_singular() && post_password_required() ) {
			return 'password';
		}
		$user_cache = strpos( (string) ( $rules['suffix'] ?? '' ), '-user-' ) !== false;
		if ( $user_cache ) {
			// Defence in depth: WordPress itself must have authenticated exactly the user the cache key was derived from.
			$current = wp_get_current_user();
			if ( ! $current->exists() || ! hash_equals( (string) ( $rules['user_hash'] ?? '' ), Rules::user_hash( (string) $current->user_login, Config::secret() ) ) ) {
				return 'user-mismatch';
			}
		}
		foreach ( headers_list() as $header ) {
			$h = strtolower( $header );
			if ( strpos( $h, 'set-cookie:' ) === 0 ) {
				return 'set-cookie';
			}
			// For logged-in users WordPress itself adds no-cache/private; that is expected in user cache mode.
			if ( ! $user_cache && strpos( $h, 'cache-control:' ) === 0 && ( strpos( $h, 'no-store' ) !== false || strpos( $h, 'no-cache' ) !== false || strpos( $h, 'private' ) !== false ) ) {
				return 'cache-control';
			}
			if ( strpos( $h, 'content-type:' ) === 0 && strpos( $h, 'text/html' ) === false ) {
				return 'content-type';
			}
			if ( strpos( $h, 'location:' ) === 0 ) {
				return 'redirect';
			}
		}
		if ( strlen( $html ) < 255 || stripos( $html, '</html>' ) === false ) {
			return 'incomplete';
		}
		return apply_filters( 'lumen_cache_should_write', true, $html ) ? '' : 'filter';
	}

	public function write( string $html ): string {
		$cfg   = Config::current();
		$rules = Rules::resolve( $cfg, $_SERVER, $_COOKIE );
		try {
			return $this->store( $rules, $html, $cfg );
		} finally {
			// Release the "I am regenerating this page" lock taken by Serve::run() (also when the page turned out to be uncacheable).
			if ( ! empty( $rules['file'] ) ) {
				wp_delete_file( $rules['file'] . '.lock' );
			}
		}
	}

	private function store( array $rules, string $html, array $cfg ): string {
		$reason = $this->reason( $rules, $html );
		if ( $reason !== '' ) {
			$this->header( 'bypass; ' . $reason );
			return $html;
		}

		if ( ! empty( $cfg['mobile_separate'] ) && ! headers_sent() ) {
			header( 'Vary: User-Agent', false ); // shared caches must key the page on User-Agent
		}
		$html .= "\n<!-- All-in-One Optimizer: cache created " . gmdate( 'Y-m-d H:i:s' ) . " UTC -->";
		$dir   = dirname( $rules['file'] );
		if ( ! wp_mkdir_p( $dir ) ) {
			$this->header( 'bypass; not-writable' );
			return $html;
		}
		$tmp = $rules['file'] . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( @file_put_contents( $tmp, $html ) !== false && @rename( $tmp, $rules['file'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement prevents the early cache reader from serving a partial page.
			if ( function_exists( 'gzencode' ) ) {
				$gz = gzencode( $html, 6 );
				if ( $gz !== false ) {
					$gtmp = $rules['file'] . '.gz.' . wp_generate_password( 6, false ) . '.tmp';
					if ( @file_put_contents( $gtmp, $gz ) !== false ) {
						@rename( $gtmp, $rules['file'] . '.gz' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement prevents the early cache reader from serving a partial gzip file.
					}
				}
			}
			if ( function_exists( 'brotli_compress' ) ) {
				$brotli = brotli_compress( $html, 6 );
				if ( is_string( $brotli ) && $brotli !== '' ) {
					$btmp = $rules['file'] . '.br.' . wp_generate_password( 6, false ) . '.tmp';
					if ( @file_put_contents( $btmp, $brotli ) !== false ) {
						@rename( $btmp, $rules['file'] . '.br' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement prevents the early cache reader from serving a partial Brotli file.
					}
				}
			}
			if ( ! empty( $rules['user_hash'] ) ) {
				Purge::index_user( (string) $rules['user_hash'], (string) $rules['file'] );
			}
			$this->header( 'miss' );
		} else {
			wp_delete_file( $tmp );
			$this->header( 'bypass; write-failed' );
		}
		return $html;
	}
}
