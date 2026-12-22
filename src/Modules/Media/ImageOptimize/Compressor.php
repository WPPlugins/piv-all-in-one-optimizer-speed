<?php
namespace Lumen\Modules\Media\ImageOptimize;

defined( 'ABSPATH' ) || exit;

/**
 * Local, license-free image re-encoding using GD (preferred for speed) or Imagick.
 * No external service is contacted; every operation runs on this server.
 */
final class Compressor {

	private const SUPPORTED_MIMES = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];
	private const NEXTGEN_MIMES   = [ 'image/jpeg', 'image/png' ];

	public static function is_available(): bool {
		return extension_loaded( 'gd' ) || extension_loaded( 'imagick' );
	}

	private static ?bool $avif_cache = null;

	/**
	 * Whether this server can actually write AVIF, verified with a real trial encode rather than
	 * trusting Imagick::queryFormats(), which lists AVIF as a known format even on builds that can
	 * only read it (no encoder delegate) and silently produce a 0-byte file on write in that case.
	 */
	public static function has_avif(): bool {
		if ( self::$avif_cache !== null ) {
			return self::$avif_cache;
		}
		$cached = get_transient( 'lumen_img_avif_support' );
		if ( $cached === '1' || $cached === '0' ) {
			return self::$avif_cache = ( $cached === '1' );
		}

		$result = self::trial_encode_avif();
		set_transient( 'lumen_img_avif_support', $result ? '1' : '0', DAY_IN_SECONDS );
		return self::$avif_cache = $result;
	}

	private static function trial_encode_avif(): bool {
		$tmp = wp_tempnam( 'lumen-avif-probe' );
		if ( ! $tmp ) {
			return false;
		}
		$ok = false;
		if ( extension_loaded( 'imagick' ) ) {
			try {
				$image = new \Imagick();
				$image->newImage( 2, 2, new \ImagickPixel( 'red' ) );
				$image->setImageFormat( 'avif' );
				$image->writeImage( $tmp );
				$image->destroy();
				$ok = is_file( $tmp ) && filesize( $tmp ) > 0;
			} catch ( \Throwable $e ) {
				$ok = false;
			}
		} elseif ( extension_loaded( 'gd' ) && function_exists( 'imageavif' ) ) {
			$canvas = imagecreatetruecolor( 2, 2 );
			$ok     = (bool) imageavif( $canvas, $tmp );
			imagedestroy( $canvas );
			$ok     = $ok && is_file( $tmp ) && filesize( $tmp ) > 0;
		}
		wp_delete_file( $tmp );
		return $ok;
	}

	/** Quality used to recompress the original JPEG in place (not the WebP/AVIF siblings - see Store::quality()). */
	public static function quality_for_level( string $level ): int {
		return match ( $level ) {
			'super'  => 65,
			'medium' => 75,
			default  => 82, // basic
		};
	}

	private static ?bool $lossless_webp_cache = null;
	private static ?bool $lossless_avif_cache = null;

	/** Whether this server can write a true lossless WebP, verified with a real round-trip encode/decode. */
	public static function has_lossless_webp(): bool {
		if ( self::$lossless_webp_cache !== null ) {
			return self::$lossless_webp_cache;
		}
		$cached = get_transient( 'lumen_img_lossless_webp_support' );
		if ( $cached === '1' || $cached === '0' ) {
			return self::$lossless_webp_cache = ( $cached === '1' );
		}
		$result = self::trial_lossless( 'webp' );
		set_transient( 'lumen_img_lossless_webp_support', $result ? '1' : '0', DAY_IN_SECONDS );
		return self::$lossless_webp_cache = $result;
	}

	/** Whether this server can write a true lossless AVIF, verified with a real round-trip encode/decode. */
	public static function has_lossless_avif(): bool {
		if ( self::$lossless_avif_cache !== null ) {
			return self::$lossless_avif_cache;
		}
		$cached = get_transient( 'lumen_img_lossless_avif_support' );
		if ( $cached === '1' || $cached === '0' ) {
			return self::$lossless_avif_cache = ( $cached === '1' );
		}
		$result = self::trial_lossless( 'avif' );
		set_transient( 'lumen_img_lossless_avif_support', $result ? '1' : '0', DAY_IN_SECONDS );
		return self::$lossless_avif_cache = $result;
	}

	/**
	 * Encodes a tiny solid-color image with the format's lossless option set, decodes it back, and
	 * compares the pixel. Only Imagick exposes a true lossless flag for WebP/AVIF; GD has no equivalent
	 * (its imagewebp()/imageavif() "quality" is always a lossy encode, even at 100), so this always
	 * returns false when only GD is available rather than assume a high quality number means lossless.
	 */
	private static function trial_lossless( string $format ): bool {
		if ( ! extension_loaded( 'imagick' ) ) {
			return false;
		}
		if ( $format === 'avif' && ! self::has_avif() ) {
			return false;
		}
		$tmp = wp_tempnam( 'lumen-lossless-probe' );
		if ( ! $tmp ) {
			return false;
		}
		$ok = false;
		try {
			$src = new \Imagick();
			$src->newImage( 3, 3, new \ImagickPixel( '#3399cc' ) );
			$src->setImageFormat( $format );
			$src->setOption( $format . ':lossless', 'true' );
			$src->writeImage( $tmp );
			$src->destroy();

			if ( is_file( $tmp ) && filesize( $tmp ) > 0 ) {
				$check = new \Imagick( $tmp );
				$pixel = $check->getImagePixelColor( 0, 0 )->getColor();
				$check->destroy();
				$ok = isset( $pixel['r'], $pixel['g'], $pixel['b'] )
					&& (int) $pixel['r'] === 0x33 && (int) $pixel['g'] === 0x99 && (int) $pixel['b'] === 0xcc;
			}
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		wp_delete_file( $tmp );
		return $ok;
	}

	/**
	 * Re-encode an image file in place.
	 *
	 * @return array{before:int,after:int}|\WP_Error
	 */
	public static function compress_file( string $path, string $level, bool $strip_metadata = true ) {
		if ( ! file_exists( $path ) || ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Confirms the specific uploaded image can be replaced without prompting for filesystem credentials.
			return new \WP_Error( 'lumen_img_missing', __( 'Image file is missing or not writable.', 'piv-all-in-one-optimizer-speed' ) );
		}
		$mime = self::sniff_mime( $path );
		if ( ! in_array( $mime, self::SUPPORTED_MIMES, true ) ) {
			return new \WP_Error( 'lumen_img_unsupported', __( 'Unsupported image type.', 'piv-all-in-one-optimizer-speed' ) );
		}

		$before = (int) filesize( $path );
		// GD/Imagick would flatten an animation to a single frame: leave animated files untouched.
		if ( self::is_animated( $path, $mime ) ) {
			return [ 'before' => $before, 'after' => $before ];
		}

		$quality = self::quality_for_level( $level );

		// A file that is already compressed harder than the target would only lose quality when re-encoded.
		if ( 'image/jpeg' === $mime && extension_loaded( 'imagick' ) ) {
			$current = self::jpeg_quality( $path );
			if ( $current > 0 && $current < $quality ) {
				return [ 'before' => $before, 'after' => $before ];
			}
		}
		// GD drops colour profiles. Re-encoding a wide-gamut (Display P3, AdobeRGB...) file without one makes
		// colours look dull, so such files are left alone unless Imagick can carry the profile over.
		if ( ! extension_loaded( 'imagick' ) && self::has_wide_gamut_profile( $path, $mime ) ) {
			return [ 'before' => $before, 'after' => $before ];
		}

		$tmp     = self::temp_path( $path );
		$result  = extension_loaded( 'imagick' )
			? self::compress_with_imagick( $path, $tmp, $mime, $quality, $strip_metadata )
			: self::compress_with_gd( $path, $tmp, $mime, $quality );

		if ( is_wp_error( $result ) ) {
			wp_delete_file( $tmp );
			return $result;
		}
		clearstatcache( true, $tmp );
		$after = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;

		// The original is replaced ONLY when the re-encode is a real gain. Because the result lives in a
		// temp file, "keep the original" is literally true - nothing was overwritten (a re-encode of an
		// already well-compressed JPEG is often larger than the source).
		if ( $after <= 0 || $after >= $before ) {
			wp_delete_file( $tmp );
			return [ 'before' => $before, 'after' => $before ];
		}
		$perms = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors -- Atomic replacement of the image with its smaller re-encode.
			wp_delete_file( $tmp );
			return new \WP_Error( 'lumen_img_replace_failed', __( 'Could not replace the image with its optimized version.', 'piv-all-in-one-optimizer-speed' ) );
		}
		if ( $perms ) {
			@chmod( $path, $perms & 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restores the original file mode after an atomic replace.,WordPress.PHP.NoSilencedErrors
		}
		clearstatcache( true, $path );
		return [ 'before' => $before, 'after' => $after ];
	}

	/**
	 * Counts GIF frames by walking the block structure (stops at 2). Unlike a byte-pattern search this does not
	 * depend on optional extensions such as NETSCAPE2.0 being present.
	 */
	private static function gif_frames( string $path ): int {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( ! $fh ) {
			return 0;
		}
		$frames = 0;
		$head   = (string) fread( $fh, 13 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( strlen( $head ) === 13 && substr( $head, 0, 3 ) === 'GIF' ) {
			$packed = ord( $head[10] );
			if ( $packed & 0x80 ) {
				fseek( $fh, 3 * ( 2 << ( $packed & 7 ) ), SEEK_CUR );
			}
			while ( $frames < 2 ) {
				$b = fread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( $b === false || $b === '' ) {
					break;
				}
				if ( $b === "\x21" ) {           // extension: label + sub-blocks
					fread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					self::gif_skip_blocks( $fh );
				} elseif ( $b === "\x2C" ) {     // image descriptor = one frame
					++$frames;
					$d = (string) fread( $fh, 9 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( strlen( $d ) < 9 ) {
						break;
					}
					if ( ord( $d[8] ) & 0x80 ) {
						fseek( $fh, 3 * ( 2 << ( ord( $d[8] ) & 7 ) ), SEEK_CUR );
					}
					fread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- LZW minimum code size
					self::gif_skip_blocks( $fh );
				} else {
					break; // trailer (0x3B) or corrupt data
				}
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $frames;
	}

	/** @param resource $fh Open file positioned at the first sub-block. */
	private static function gif_skip_blocks( $fh ): void {
		while ( true ) {
			$size = fread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( $size === false || $size === '' || ord( $size ) === 0 ) {
				return;
			}
			fseek( $fh, ord( $size ), SEEK_CUR );
		}
	}

	/** Temp file next to the original (same filesystem => atomic rename) that keeps the extension Imagick relies on. */
	private static function temp_path( string $path ): string {
		$ext = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		return dirname( $path ) . '/.lumen-' . wp_generate_password( 8, false ) . ( $ext !== '' ? '.' . $ext : '' );
	}

	/**
	 * True for animated GIF, APNG and animated WebP (a re-encode by GD/Imagick would keep only the first frame).
	 */
	public static function is_animated( string $path, string $mime = '' ): bool {
		$mime = $mime !== '' ? $mime : self::sniff_mime( $path );
		if ( $mime === 'image/gif' ) {
			return self::gif_frames( $path ) > 1;
		}
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( ! $fh ) {
			return false;
		}
		$head = (string) fread( $fh, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads only the file header to detect animation.
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $mime === 'image/png' ) {
			$idat = strpos( $head, 'IDAT' );
			$actl = strpos( $head, 'acTL' );
			return false !== $actl && ( false === $idat || $actl < $idat ); // APNG: acTL chunk precedes the first IDAT
		}
		if ( $mime === 'image/webp' ) {
			return substr( $head, 0, 4 ) === 'RIFF' && substr( $head, 12, 4 ) === 'VP8X' && ( ord( $head[20] ?? "\0" ) & 0x02 ) === 0x02;
		}
		return false;
	}

	/** Resize an image file in place if it exceeds the given dimensions. Returns true if it was resized. */
	public static function resize_file( string $path, int $max_w, int $max_h ): bool {
		if ( ! file_exists( $path ) || $max_w <= 0 || $max_h <= 0 ) {
			return false;
		}
		$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $size || ( $size[0] <= $max_w && $size[1] <= $max_h ) || self::is_animated( $path, (string) ( $size['mime'] ?? '' ) ) ) {
			return false;
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) || is_wp_error( $editor->resize( $max_w, $max_h, false ) ) ) {
			return false;
		}
		return ! is_wp_error( $editor->save( $path ) );
	}

	public static function generate_webp( string $path ) {
		return self::generate_sibling( $path, 'webp' );
	}

	public static function generate_avif( string $path ) {
		return self::generate_sibling( $path, 'avif' );
	}

	public static function delete_nextgen_siblings( string $path ): void {
		foreach ( [ 'webp', 'avif' ] as $format ) {
			$sibling = $path . '.' . $format;
			if ( file_exists( $sibling ) ) {
				wp_delete_file( $sibling );
			}
		}
	}

	private static function generate_sibling( string $path, string $format ) {
		$mime = self::sniff_mime( $path );
		if ( ! file_exists( $path ) || ! in_array( $mime, self::NEXTGEN_MIMES, true ) || self::is_animated( $path, $mime ) ) {
			return false;
		}
		if ( $format === 'avif' && ! self::has_avif() ) {
			return false; // verified by a real trial encode; skip a doomed attempt on this server
		}
		$destination = $path . '.' . $format;
		$source      = $mime === 'image/png' ? 'png' : 'jpeg';
		$quality     = Store::quality( $source, $format );
		// Lossless is only ever honored for PNG sources, and only once the server has proven - not just
		// claimed - it can write one; otherwise this silently and correctly falls back to lossy instead
		// of reporting a lossy file as lossless.
		$lossless    = $source === 'png' && Store::png_lossless( $format )
			&& ( $format === 'webp' ? self::has_lossless_webp() : self::has_lossless_avif() );

		if ( extension_loaded( 'imagick' ) && self::imagick_sibling( $path, $destination, $format, $quality, $lossless ) ) {
			return $destination;
		}
		if ( extension_loaded( 'gd' ) && self::gd_sibling( $path, $destination, $format, $quality ) ) {
			return $destination;
		}
		wp_delete_file( $destination ); // remove any partial/empty file left by a failed attempt
		return false;
	}

	/** @return bool True only when a non-empty file was actually written. */
	private static function imagick_sibling( string $path, string $destination, string $format, int $quality, bool $lossless ): bool {
		try {
			$image = new \Imagick( $path );
			$image->setImageFormat( $format );
			if ( $lossless ) {
				$image->setOption( $format . ':lossless', 'true' );
			} else {
				// Without this, Imagick's WebP coder defaults to lossless for many PNG sources (especially
				// ones with an alpha channel), which ignores the quality setting below and produces a file
				// close to - or larger than - an already-optimized PNG. AVIF ignores this option; harmless.
				$image->setOption( 'webp:lossless', 'false' );
				$image->setImageCompressionQuality( $quality );
			}
			$image->writeImage( $destination );
			$image->destroy();
			return is_file( $destination ) && filesize( $destination ) > 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** @return bool True only when a non-empty file was actually written. GD has no lossless WebP/AVIF
	 *  encoder, so callers never pass a lossless request down to this path (see generate_sibling()). */
	private static function gd_sibling( string $path, string $destination, string $format, int $quality ): bool {
		$image = self::gd_load( $path, self::sniff_mime( $path ) );
		if ( ! $image ) {
			return false;
		}
		// Defensive, same as the PNG re-encode path above: a transparent PNG source must not have its
		// alpha flattened away when converted to WebP/AVIF.
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		$saved = false;
		if ( $format === 'webp' && function_exists( 'imagewebp' ) ) {
			$saved = imagewebp( $image, $destination, $quality );
		} elseif ( $format === 'avif' && function_exists( 'imageavif' ) ) {
			$saved = imageavif( $image, $destination, $quality );
		}
		imagedestroy( $image );
		return $saved && is_file( $destination ) && filesize( $destination ) > 0;
	}

	/** Existing JPEG quality estimate (0 when unknown). */
	private static function jpeg_quality( string $path ): int {
		try {
			$image = new \Imagick();
			$image->pingImage( $path );
			$q = (int) $image->getImageCompressionQuality();
			$image->destroy();
			return $q;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** True when the file embeds an ICC profile that is not sRGB. Reads only the file head. */
	private static function has_wide_gamut_profile( string $path, string $mime ): bool {
		if ( 'image/jpeg' !== $mime && 'image/png' !== $mime ) {
			return false;
		}
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors -- Reads the first bytes of a local image.
		if ( ! $fh ) {
			return false;
		}
		$head = (string) fread( $fh, 131072 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local file head.
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( 'image/jpeg' === $mime ) {
			$pos = strpos( $head, "ICC_PROFILE\0" );
			return false !== $pos && false === stripos( substr( $head, $pos, 3000 ), 'sRGB' );
		}
		$pos = strpos( $head, 'iCCP' );
		return false !== $pos && false === stripos( substr( $head, $pos + 4, 80 ), 'sRGB' );
	}

	/** @return true|\WP_Error */
	private static function compress_with_imagick( string $path, string $dest, string $mime, int $quality, bool $strip_metadata ) {
		try {
			// Keep a huge photo from exhausting memory: ImageMagick spills to disk instead of failing the request.
			\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_MEMORY, 256 * MB_IN_BYTES );
			\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_MAP, 512 * MB_IN_BYTES );
			$image = new \Imagick( $path );
			if ( $strip_metadata ) {
				// stripImage() also removes the ICC profile; keep any non-sRGB one so colours are not shifted.
				$icc      = '';
				$profiles = $image->getImageProfiles( 'icc', true );
				if ( ! empty( $profiles['icc'] ) && false === stripos( substr( (string) $profiles['icc'], 0, 3000 ), 'sRGB' ) ) {
					$icc = (string) $profiles['icc'];
				}
				$image->stripImage();
				if ( '' !== $icc ) {
					$image->profileImage( 'icc', $icc );
				}
			}
			if ( $mime === 'image/png' ) {
				$image->setOption( 'png:compression-level', '9' );
			} else {
				$image->setImageCompressionQuality( $quality );
			}
			$image->writeImage( $dest );
			$image->destroy();
			return true;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'lumen_img_imagick_failed', $e->getMessage() );
		}
	}

	/**
	 * GD always drops EXIF/IPTC metadata on re-encode, so this path inherently
	 * satisfies "remove metadata"; there is no GD API to retain it selectively.
	 *
	 * @return true|\WP_Error
	 */
	private static function compress_with_gd( string $path, string $dest, string $mime, int $quality ) {
		$image = self::gd_load( $path, $mime );
		if ( ! $image ) {
			return new \WP_Error( 'lumen_img_gd_load_failed', __( 'Could not read the image for compression.', 'piv-all-in-one-optimizer-speed' ) );
		}
		$saved = false;
		switch ( $mime ) {
			case 'image/jpeg':
				$saved = imagejpeg( $image, $dest, $quality );
				break;
			case 'image/png':
				// Only ask GD to keep an alpha channel when the source actually has one: forcing it on an
				// opaque PNG both wastes space (GD then always writes RGBA, never RGB) and, the other way
				// around, skipping it on a PNG that truly has transparency corrupts it into solid black.
				// imagealphablending(false) must be set before imagesavealpha(true): without it GD still
				// blends/flattens the alpha channel away on save, silently losing the transparency.
				if ( self::png_has_alpha( $path ) ) {
					imagealphablending( $image, false );
					imagesavealpha( $image, true );
				}
				// PNG is lossless: unlike JPEG/WebP, "quality" has no visual-tradeoff meaning here. GD's
				// own compression parameter (0 = fastest/largest, 9 = slowest/smallest) is a pure CPU-time
				// trade, so always use the maximum: it never produces a larger file than a lower level for
				// the same lossless data, only a slower encode, which is an acceptable cost in a background job.
				$saved = imagepng( $image, $dest, 9 );
				break;
			case 'image/gif':
				$saved = imagegif( $image, $dest );
				break;
			case 'image/webp':
				$saved = function_exists( 'imagewebp' ) ? imagewebp( $image, $dest, $quality ) : false;
				break;
		}
		imagedestroy( $image );
		return $saved ? true : new \WP_Error( 'lumen_img_gd_save_failed', __( 'Could not save the compressed image.', 'piv-all-in-one-optimizer-speed' ) );
	}

	/**
	 * GD decompresses an image into roughly width x height x 4 bytes (plus a working copy while encoding).
	 * Returns false when that does not fit into the memory PHP still has available, so the caller can
	 * skip the file instead of triggering a fatal "memory exhausted" error.
	 */
	private static function fits_in_memory( string $path ): bool {
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $info || empty( $info[0] ) || empty( $info[1] ) ) {
			return true; // unknown dimensions: let the decoder decide
		}
		$needed = (int) ( $info[0] * $info[1] * 4 * 2 ) + 8 * MB_IN_BYTES;
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return true; // unlimited (-1)
		}
		return $needed <= ( $limit - memory_get_usage() );
	}

	/** @return \GdImage|resource|false */
	private static function gd_load( string $path, string $mime ) {
		if ( ! self::fits_in_memory( $path ) ) {
			return false; // would exhaust PHP memory (fatal); skip this file instead of killing the whole queue
		}
		switch ( $mime ) {
			case 'image/jpeg':
				return @imagecreatefromjpeg( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			case 'image/png':
				return @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			case 'image/gif':
				return @imagecreatefromgif( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			case 'image/webp':
				return function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			default:
				return false;
		}
	}

	/**
	 * Mime type sniffed from the file's actual content first (getimagesize), falling back
	 * to the extension. Content-based detection avoids trusting a renamed/spoofed extension.
	 */
	/**
	 * True if the PNG's own IHDR color type declares an alpha channel (4: grayscale+alpha, 6: truecolor+alpha)
	 * or a palette (3, which may carry a tRNS transparency chunk). Read directly from the file's first bytes
	 * rather than via GD, which has no simple "does this image use alpha" introspection for truecolor images.
	 */
	private static function png_has_alpha( string $path ): bool {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( ! $handle ) {
			return true; // can't tell: assume it might, so we never risk corrupting real transparency
		}
		$header = fread( $handle, 26 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads the PNG signature and IHDR bytes needed to preserve alpha transparency.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( strlen( (string) $header ) < 26 || substr( $header, 0, 8 ) !== "\x89PNG\r\n\x1a\n" ) {
			return true;
		}
		return in_array( ord( $header[25] ), [ 3, 4, 6 ], true );
	}

	private static function sniff_mime( string $path ): string {
		$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_array( $size ) && ! empty( $size['mime'] ) ) {
			return (string) $size['mime'];
		}
		$type = wp_check_filetype( $path );
		if ( ! empty( $type['type'] ) ) {
			return (string) $type['type'];
		}
		return (string) @mime_content_type( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
