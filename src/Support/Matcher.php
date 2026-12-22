<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Exclusions: a string or a pattern with (.*) as a wildcard.
 * The domain of your own site is removed automatically. Matching is anywhere in the string, case-insensitive.
 */
final class Matcher {

	private static array $regex = [];

	public static function any( string $subject, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			$regex = self::compile( (string) $pattern );
			if ( $regex !== null && preg_match( $regex, $subject ) ) {
				return true;
			}
		}
		return false;
	}

	public static function compile( string $pattern ): ?string {
		$pattern = trim( $pattern );
		if ( $pattern === '' ) {
			return null;
		}
		if ( isset( self::$regex[ $pattern ] ) ) {
			return self::$regex[ $pattern ];
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$p    = $host ? preg_replace( '#^(?:https?:)?//' . preg_quote( $host, '#' ) . '#i', '', $pattern ) : $pattern;
		$re   = str_replace( '\(\.\*\)', '.*', preg_quote( $p, '#' ) );
		return self::$regex[ $pattern ] = '#' . $re . '#i';
	}
}
