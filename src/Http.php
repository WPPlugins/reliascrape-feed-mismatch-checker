<?php
/**
 * Outbound requests: downloading the feed and reading the store's own product pages.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams a local gzip file; WP_Filesystem has no streaming API.

/**
 * All requests go through wp_safe_remote_get (no private-network targets except the site itself),
 * with timeouts and size limits. Product pages are only fetched on the store's own host.
 */
final class Http {

	const FEED_MAX_BYTES = 209715200; // 200 MB.
	const PAGE_MAX_BYTES = 3145728;   // 3 MB.

	/**
	 * @return string
	 */
	public static function userAgent() {
		return 'FeedMismatchChecker/' . RSFMC_VERSION;
	}

	/**
	 * Download a feed into a private temporary file.
	 *
	 * @param string $url  Feed URL.
	 * @param string $dest Destination path.
	 * @throws \RuntimeException On failure.
	 */
	public static function downloadFeed( $url, $dest ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			throw new \RuntimeException( esc_html__( 'Enter a valid http(s) feed URL.', 'reliascrape-feed-mismatch-checker' ) );
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 60,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $dest,
				'limit_response_size' => self::FEED_MAX_BYTES,
				'user-agent'          => self::userAgent(),
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new \RuntimeException( esc_html( sprintf( /* translators: %s: error */ __( 'The feed could not be downloaded: %s', 'reliascrape-feed-mismatch-checker' ), $res->get_error_message() ) ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code < 200 || $code >= 300 ) {
			throw new \RuntimeException( esc_html( sprintf( /* translators: %d: HTTP status */ __( 'The feed URL returned HTTP %d.', 'reliascrape-feed-mismatch-checker' ), $code ) ) );
		}
		if ( @filesize( $dest ) >= self::FEED_MAX_BYTES ) {
			throw new \RuntimeException( esc_html__( 'The feed is larger than 200 MB.', 'reliascrape-feed-mismatch-checker' ) );
		}
		self::maybeGunzip( $dest );
	}

	/**
	 * Replace a gzip feed only after every member and its checksum have been read.
	 *
	 * @param string $path File.
	 * @throws \RuntimeException On an invalid, incomplete or oversized feed or an I/O error.
	 */
	public static function maybeGunzip( $path ) {
		$in = @fopen( $path, 'rb' );
		if ( ! $in ) {
			throw new \RuntimeException( esc_html__( 'The feed file could not be opened.', 'reliascrape-feed-mismatch-checker' ) );
		}
		$tmp = null;
		$out = null;
		try {
			$magic = fread( $in, 2 );
			if ( false === $magic ) {
				throw new \RuntimeException( esc_html__( 'The feed file could not be read.', 'reliascrape-feed-mismatch-checker' ) );
			}
			if ( "\x1f\x8b" !== $magic ) {
				return;
			}
			if ( ! function_exists( 'inflate_init' ) ) {
				throw new \RuntimeException( esc_html__( 'Gzip support is unavailable. Upload the uncompressed feed instead.', 'reliascrape-feed-mismatch-checker' ) );
			}
			$error = __( 'Could not save the uncompressed feed. Check temporary storage and try again.', 'reliascrape-feed-mismatch-checker' );
			$tmp   = @tempnam( dirname( $path ), 'rsfmc-' );
			$out   = $tmp ? @fopen( $tmp, 'wb' ) : false;
			if ( ! $out ) {
				throw new \RuntimeException( esc_html( $error ) );
			}
			self::inflateFeed( $in, $out, $magic );
			fclose( $in );
			if ( ! fflush( $out ) || ! fclose( $out ) || ! @rename( $tmp, $path ) ) {
				throw new \RuntimeException( esc_html( $error ) );
			}
			$tmp = null;
		} finally {
			if ( is_resource( $in ) ) {
				fclose( $in );
			}
			if ( is_resource( $out ) ) {
				fclose( $out );
			}
			if ( $tmp ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * Validate the gzip trailer too. gzread() alone can return EOF for a truncated file.
	 *
	 * @param resource $in    Compressed input.
	 * @param resource $out   Private temporary output.
	 * @param string   $bytes First two bytes already read by the format check.
	 */
	private static function inflateFeed( $in, $out, $bytes ) {
		$invalid = __( 'The gzip feed is incomplete or damaged. Download it again or upload the uncompressed file.', 'reliascrape-feed-mismatch-checker' );
		$stream  = null;
		$total   = 0;
		while ( '' !== $bytes ) {
			if ( null === $stream ) {
				$stream = inflate_init( ZLIB_ENCODING_GZIP );
				if ( ! $stream ) {
					throw new \RuntimeException( esc_html( $invalid ) );
				}
			}
			$before = inflate_get_read_len( $stream );
			$chunk  = @inflate_add( $stream, $bytes, ZLIB_NO_FLUSH );
			if ( false === $chunk || inflate_get_read_len( $stream ) <= $before ) {
				throw new \RuntimeException( esc_html( $invalid ) );
			}
			$total += strlen( $chunk );
			if ( $total > self::FEED_MAX_BYTES ) {
				throw new \RuntimeException( esc_html__( 'The uncompressed feed is larger than 200 MB.', 'reliascrape-feed-mismatch-checker' ) );
			}
			if ( '' !== $chunk && @fwrite( $out, $chunk ) !== strlen( $chunk ) ) {
				throw new \RuntimeException( esc_html__( 'Could not write the uncompressed feed. Check available disk space.', 'reliascrape-feed-mismatch-checker' ) );
			}
			// A concatenated gzip may start another member within this same buffer.
			$bytes = (string) substr( $bytes, inflate_get_read_len( $stream ) - $before );
			if ( ZLIB_STREAM_END === inflate_get_status( $stream ) ) {
				$stream = null;
			}
			if ( '' === $bytes ) {
				// Small input chunks keep peak memory bounded even for highly compressible feeds.
				$bytes = fread( $in, 4096 );
				if ( false === $bytes || ( '' === $bytes && ! feof( $in ) ) ) {
					throw new \RuntimeException( esc_html( $invalid ) );
				}
			}
		}
		if ( null !== $stream ) {
			throw new \RuntimeException( esc_html( $invalid ) );
		}
	}

	/**
	 * Fetch a product page from this store and read its structured data.
	 *
	 * @param string $url Product URL.
	 * @return PageResult
	 */
	public static function page( $url ) {
		$r    = new PageResult();
		$home = Reconciler::host( home_url( '/' ) );
		$host = Reconciler::host( $url );
		$same = '' !== $host && ( $host === $home || 'www.' . $host === $home || 'www.' . $home === $host );
		if ( ! $same ) {
			$r->status = 'unreachable';
			$r->detail = __( 'the link is not on this store\'s domain, so it was not fetched', 'reliascrape-feed-mismatch-checker' );
			return $r;
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 2,
				'limit_response_size' => self::PAGE_MAX_BYTES,
				'user-agent'          => self::userAgent(),
				'headers'             => array( 'Accept' => 'text/html' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			$r->status = 'unreachable';
			$r->detail = $res->get_error_message();
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$r->status = 'unreachable';
			$r->detail = 'HTTP ' . $code;
			return $r;
		}
		$jl        = new JsonLd();
		$r->offers = $jl->offers( (string) wp_remote_retrieve_body( $res ) );
		$r->status = $r->offers ? 'ok' : 'no_schema';
		$r->detail = $r->offers ? '' : ( $jl->invalidBlocks ? __( 'structured data present but invalid JSON', 'reliascrape-feed-mismatch-checker' ) : __( 'no Product structured data', 'reliascrape-feed-mismatch-checker' ) );
		return $r;
	}

	/**
	 * Measure an image: read the first 256 KB (Range request), then up to 5 MB if the header was
	 * not in the first part.
	 *
	 * @param string $url Image URL.
	 * @return ImageInfo
	 */
	public static function imageSize( $url ) {
		$url = (string) $url;
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return ImageInfo::fail( __( 'not an http(s) link', 'reliascrape-feed-mismatch-checker' ) );
		}
		foreach ( array( 262144, 5242880 ) as $limit ) {
			$res = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 10,
					'redirection'         => 3,
					'limit_response_size' => $limit,
					'user-agent'          => self::userAgent(),
					'headers'             => array( 'Range' => 'bytes=0-' . ( $limit - 1 ) ),
				)
			);
			if ( is_wp_error( $res ) ) {
				return ImageInfo::fail( $res->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( 200 !== $code && 206 !== $code ) {
				return ImageInfo::fail( 'HTTP ' . $code );
			}
			$body = (string) wp_remote_retrieve_body( $res );
			$size = '' === $body ? false : @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- partial bodies are expected to fail sometimes.
			if ( is_array( $size ) && $size[0] > 0 && $size[1] > 0 ) {
				return ImageInfo::ok( $size[0], $size[1] );
			}
			if ( strlen( $body ) < $limit ) {
				break; // Whole file read and still not an image.
			}
		}
		return ImageInfo::fail( __( 'the link does not return a readable image', 'reliascrape-feed-mismatch-checker' ) );
	}
}
