<?php
namespace Lumen\Modules\Files\Critical;

use Lumen\Modules\Files\Rucss\Vocabulary;
use Lumen\Support\Files;

defined( 'ABSPATH' ) || exit;

/**
 * File storage for critical CSS: per (template, device) the above-the-fold vocabulary reported by visitors,
 * and the CSS generated from it. Only the vocabulary (class/id/tag names) comes from visitors; the CSS itself
 * is always cut out of the site's own stylesheets on the server.
 */
final class Store {

	/** Visits whose vocabulary is merged before collection stops. */
	public const MAX_SAMPLES = 3;
	/** Visits needed before the vocabulary is trusted for generating CSS (one visit can be an odd moment: banner, half-loaded page). */
	public const MIN_SAMPLES = 2;
	private const MAX_AGE    = 14 * DAY_IN_SECONDS;
	private const LIMITS     = [ 'classes' => 3000, 'ids' => 800, 'tags' => 120 ];
	private const VARIANTS   = 3;

	public static function dir(): string {
		return \Lumen\Support\Paths::dir( 'critical' );
	}

	public static function id( string $key, string $device ): string {
		return md5( $key . '|' . $device );
	}

	public static function clear(): int {
		return Files::clear_dir( self::dir() );
	}

	/** Removes everything not touched for 30 days. */
	public static function cleanup(): void {
		foreach ( glob( self::dir() . '*' ) ?: [] as $file ) {
			if ( is_file( $file ) && 'index.php' !== basename( $file ) && filemtime( $file ) < time() - 30 * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/** Forgets everything stored for one template (both devices). */
	public static function forget( string $key ): void {
		foreach ( [ 'mobile', 'desktop' ] as $device ) {
			foreach ( glob( self::dir() . self::id( $key, $device ) . '*' ) ?: [] as $file ) {
				wp_delete_file( $file );
			}
		}
	}

	/** @return array{samples:int,rev:int,updated:int,classes:string[],ids:string[],tags:string[]}|null */
	public static function vocab( string $key, string $device ): ?array {
		$file = self::dir() . self::id( $key, $device ) . '.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) || (int) ( $data['updated'] ?? 0 ) < time() - self::MAX_AGE ) {
			return null; // stale: measure again
		}
		return [
			'samples' => (int) ( $data['samples'] ?? 0 ),
			'rev'     => (int) ( $data['rev'] ?? 0 ),
			'updated' => (int) $data['updated'],
			'classes' => array_map( 'strval', (array) ( $data['classes'] ?? [] ) ),
			'ids'     => array_map( 'strval', (array) ( $data['ids'] ?? [] ) ),
			'tags'    => array_map( 'strval', (array) ( $data['tags'] ?? [] ) ),
		];
	}

	/** Vocabulary that is complete enough to generate critical CSS from, or null. */
	public static function usable( string $key, string $device ): ?array {
		$v = self::vocab( $key, $device );
		return $v && $v['samples'] >= (int) apply_filters( 'lumen_critical_min_samples', self::MIN_SAMPLES ) ? $v : null;
	}

	/** Visits still wanted for this template. */
	public static function wants_samples( string $key, string $device ): bool {
		$v = self::vocab( $key, $device );
		return ! $v || $v['samples'] < self::MAX_SAMPLES;
	}

	/** Merges one visit's vocabulary into the stored one. */
	public static function merge( string $key, string $device, array $new, string $visitor = '' ): bool {
		if ( ! wp_mkdir_p( self::dir() ) ) {
			return false;
		}
		// Read-modify-write under an exclusive lock, so parallel reports cannot overwrite each other.
		$lock = @fopen( self::dir() . self::id( $key, $device ) . '.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Plugin cache directory.
		if ( $lock && flock( $lock, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			try {
				return self::merge_locked( $key, $device, $new, $visitor );
			} finally {
				flock( $lock, LOCK_UN ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		if ( $lock ) {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return self::merge_locked( $key, $device, $new, $visitor );
	}

	private static function merge_locked( string $key, string $device, array $new, string $visitor ): bool {
		if ( ! is_file( self::dir() . 'index.php' ) ) {
			@file_put_contents( self::dir() . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Directory index inside the plugin cache.
		}
		$old    = self::vocab( $key, $device ) ?? [ 'samples' => 0, 'rev' => 0, 'classes' => [], 'ids' => [], 'tags' => [] ];
		// The same visitor must not be able to supply every "separate visit" that makes the vocabulary trusted.
		$seen = [];
		$raw  = self::dir() . self::id( $key, $device ) . '.json';
		if ( '' !== $visitor && is_file( $raw ) ) {
			$prev = json_decode( (string) file_get_contents( $raw ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$seen = is_array( $prev ) && is_array( $prev['visitors'] ?? null ) ? array_map( 'strval', $prev['visitors'] ) : [];
			if ( in_array( $visitor, $seen, true ) ) {
				return true;
			}
		}
		$data   = [ 'samples' => $old['samples'] + 1, 'rev' => $old['rev'], 'updated' => time() ];
		if ( '' !== $visitor ) {
			$data['visitors'] = array_slice( array_merge( $seen, [ $visitor ] ), -5 );
		}
		$change = false;
		foreach ( self::LIMITS as $field => $limit ) {
			$set = array_fill_keys( $old[ $field ], true );
			foreach ( (array) ( $new[ $field ] ?? [] ) as $token ) {
				if ( count( $set ) >= $limit ) {
					break;
				}
				if ( is_string( $token ) && '' !== $token && strlen( $token ) <= 120 && ! preg_match( '#[\s\x00-\x1f]#', $token ) && ! isset( $set[ $token ] ) ) {
					$set[ $token ] = true;
					$change        = true;
				}
			}
			$data[ $field ] = array_map( 'strval', array_keys( $set ) );
		}
		if ( $change ) {
			++$data['rev'];
		}
		return self::write( self::dir() . self::id( $key, $device ) . '.json', (string) wp_json_encode( $data ) );
	}

	public static function to_vocabulary( array $stored ): Vocabulary {
		$v         = new Vocabulary();
		$v->strict = true;
		$v->tags   = [ 'html' => true, 'body' => true ];
		foreach ( [ 'classes', 'ids', 'tags' ] as $field ) {
			foreach ( $stored[ $field ] as $token ) {
				$list = &$v->$field;
				$list[ $token ] = true;
				unset( $list );
			}
		}
		return $v;
	}

	public static function css_get( string $key, string $device, string $hash ): ?string {
		$file = self::dir() . self::id( $key, $device ) . '-' . $hash . '.css';
		if ( ! is_file( $file ) ) {
			return null;
		}
		if ( filemtime( $file ) < time() - DAY_IN_SECONDS ) {
			@touch( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors -- Keeps a used cache file from being cleaned up.
		}
		return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public static function css_put( string $key, string $device, string $hash, string $css ): void {
		$id = self::id( $key, $device );
		self::write( self::dir() . $id . '-' . $hash . '.css', $css );
		// A few variants per template (different stylesheet sets); drop the oldest beyond that.
		$files = glob( self::dir() . $id . '-*.css' ) ?: [];
		if ( count( $files ) > self::VARIANTS ) {
			usort( $files, static fn( $a, $b ) => filemtime( $a ) <=> filemtime( $b ) );
			foreach ( array_slice( $files, 0, count( $files ) - self::VARIANTS ) as $old ) {
				wp_delete_file( $old );
			}
		}
	}

	private static function write( string $file, string $content ): bool {
		$tmp = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Plugin-owned cache file.
			return false;
		}
		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors -- Atomic replacement.
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}
}
