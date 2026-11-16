<?php
/**
 * Company logos from the company's own website.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Companies;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own companies table; the batch reads what changed since the last run.

/**
 * When the site owner turns logos on, each company with a domain gets the icon its own
 * website publishes (the page's apple-touch-icon or icon links, else /favicon.ico). Nothing
 * goes to a third party: the request goes to the company's site, as a browser's would. Only
 * raster images up to 200 KB are kept, in a public uploads folder, under names nobody can
 * guess from the company. Each logo is checked again every 30 days, a few companies per run,
 * and soon after a company's domain changes. Turning logos off deletes them.
 */
final class Logos {

	/**
	 * Cron hook.
	 */
	public const CRON = 'stedica_crm_company_logos';

	/**
	 * One-off run soon after a domain changes.
	 */
	public const SOON = 'stedica_crm_company_logos_soon';

	/**
	 * Folder under uploads.
	 */
	public const DIR = 'stedica-crm-logos';

	/**
	 * Largest image kept, in bytes.
	 */
	public const MAX_BYTES = 204800;

	/**
	 * Largest home page read, in bytes.
	 */
	private const MAX_PAGE = 524288;

	/**
	 * Companies checked per run.
	 */
	private const BATCH = 10;

	/**
	 * Image types kept, with their extensions.
	 */
	private const TYPES = array(
		IMAGETYPE_PNG  => 'png',
		IMAGETYPE_JPEG => 'jpg',
		IMAGETYPE_GIF  => 'gif',
		IMAGETYPE_WEBP => 'webp',
		IMAGETYPE_ICO  => 'ico',
	);

	/**
	 * Hooks the run.
	 */
	public static function register(): void {
		add_action( self::CRON, array( self::class, 'cron' ), 10, 0 );
		add_action( self::SOON, array( self::class, 'cron' ), 10, 0 );
	}

	/**
	 * The scheduled run: cron passes no arguments and wants nothing back.
	 */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Whether logos are on.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'company_logos' );
	}

	/**
	 * Schedules the hourly run while logos are on, and stops it otherwise.
	 */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::CRON );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::CRON );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Called when the setting changes: on, the run starts; off, every logo is deleted.
	 */
	public static function changed(): void {
		self::schedule();
		if ( ! self::enabled() ) {
			self::delete_all();
		}
	}

	/**
	 * A company's domain changed: its logo is looked for again soon.
	 */
	public static function domain_changed(): void {
		if ( self::enabled() && ! wp_next_scheduled( self::SOON ) ) {
			wp_schedule_single_event( time() + 10, self::SOON );
		}
	}

	/**
	 * Checks the companies whose logo is missing or older than 30 days.
	 *
	 * @param int|null $now Unix time, for tests.
	 * @return int Companies checked.
	 */
	public static function run( ?int $now = null ): int {
		global $wpdb;
		if ( ! self::enabled() ) {
			return 0;
		}
		$now       = $now ?? time();
		$started   = microtime( true );
		$companies = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, domain, logo FROM %i WHERE domain IS NOT NULL AND domain <> '' AND (logo_checked_at IS NULL OR logo_checked_at < %s) ORDER BY logo_checked_at IS NULL DESC, logo_checked_at ASC, id ASC LIMIT %d",
				Schema::table( 'companies' ),
				gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ),
				self::BATCH
			),
			ARRAY_A
		);
		$checked   = 0;
		foreach ( $companies as $company ) {
			if ( microtime( true ) - $started > 40 ) {
				break;
			}
			self::refresh( (int) $company['id'], (string) $company['domain'], $now );
			++$checked;
		}
		return $checked;
	}

	/**
	 * Looks for one company's logo and stores what is found (or that nothing was).
	 *
	 * @param int      $id     Company.
	 * @param string   $domain Its domain.
	 * @param int|null $now    Unix time, for tests.
	 * @return bool Whether a logo was found.
	 */
	public static function refresh( int $id, string $domain, ?int $now = null ): bool {
		global $wpdb;
		$image = self::find( $domain );
		$file  = null === $image ? '' : self::store( $id, $image['bytes'], $image['ext'] );
		if ( '' === $file ) {
			self::forget( $id );
		}
		$wpdb->update(
			Schema::table( 'companies' ),
			array(
				'logo'            => $file,
				'logo_checked_at' => gmdate( 'Y-m-d H:i:s', $now ?? time() ),
			),
			array( 'id' => $id )
		);
		wp_cache_set_last_changed( 'stedica_crm_companies' );
		return '' !== $file;
	}

	/**
	 * The best icon a domain publishes.
	 *
	 * @param string $domain Bare domain.
	 * @return array{bytes: string, ext: string}|null
	 */
	public static function find( string $domain ): ?array {
		$base     = 'https://' . $domain . '/';
		$page     = self::get( $base, self::MAX_PAGE );
		$tried    = array();
		$links    = null === $page ? array() : self::icon_links( $page, $base );
		$fallback = array( $base . 'favicon.ico' );
		foreach ( array_merge( array_slice( $links, 0, 4 ), $fallback ) as $url ) {
			if ( isset( $tried[ $url ] ) ) {
				continue;
			}
			$tried[ $url ] = true;
			$image         = self::image( (string) self::get( $url, self::MAX_BYTES + 1 ) );
			if ( null !== $image ) {
				return $image;
			}
		}
		return null;
	}

	/**
	 * Icon addresses from a page's <link> tags, best first: apple-touch-icon, then icons by
	 * declared size. SVG and data: addresses are left out.
	 *
	 * @param string $html Page.
	 * @param string $base The page's address.
	 * @return list<string> Absolute http(s) addresses.
	 */
	public static function icon_links( string $html, string $base ): array {
		$head = substr( $html, 0, self::MAX_PAGE );
		if ( ! preg_match_all( '/<link\b[^>]*>/i', $head, $tags ) ) {
			return array();
		}
		$found = array();
		foreach ( $tags[0] as $tag ) {
			$attrs = array();
			if ( preg_match_all( '/([a-zA-Z:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $pairs, PREG_SET_ORDER ) ) {
				foreach ( $pairs as $pair ) {
					$attrs[ strtolower( $pair[1] ) ] = html_entity_decode( $pair[2] . ( $pair[3] ?? '' ) . ( $pair[4] ?? '' ), ENT_QUOTES | ENT_HTML5 );
				}
			}
			$rel  = ' ' . strtolower( preg_replace( '/\s+/', ' ', $attrs['rel'] ?? '' ) ) . ' ';
			$href = trim( $attrs['href'] ?? '' );
			$type = strtolower( $attrs['type'] ?? '' );
			if ( '' === $href || str_starts_with( strtolower( $href ), 'data:' ) || str_contains( $type, 'svg' ) || 1 === preg_match( '/\.svgz?(?:[?#]|$)/i', $href ) ) {
				continue;
			}
			$apple = str_contains( $rel, ' apple-touch-icon ' ) || str_contains( $rel, ' apple-touch-icon-precomposed ' );
			if ( ! $apple && ! str_contains( $rel, ' icon ' ) ) {
				continue;
			}
			$size = 0;
			if ( preg_match( '/(\d+)x\d+/i', $attrs['sizes'] ?? '', $match ) ) {
				$size = (int) $match[1];
			}
			$url = \WP_Http::make_absolute_url( $href, $base );
			if ( ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
				continue;
			}
			// Apple's icons are 180 px, square and opaque, the best fit; then the larger icon,
			// up to 256 px (larger files rarely fit in 200 KB).
			$score = ( $apple ? 1000 : 0 ) + ( $size > 256 ? 256 - ( $size - 256 ) / 10 : ( $size ? $size : ( $apple ? 180 : 16 ) ) );
			if ( ! isset( $found[ $url ] ) || $found[ $url ] < $score ) {
				$found[ $url ] = $score;
			}
		}
		arsort( $found );
		return array_map( 'strval', array_keys( $found ) );
	}

	/**
	 * The image, when the bytes are a raster image of a kept type and size.
	 *
	 * @param string $bytes Downloaded bytes.
	 * @return array{bytes: string, ext: string}|null
	 */
	public static function image( string $bytes ): ?array {
		if ( '' === $bytes || strlen( $bytes ) > self::MAX_BYTES ) {
			return null;
		}
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Bytes from another site: anything not an image is simply refused.
		$info = @getimagesizefromstring( $bytes );
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $info ) || ! isset( self::TYPES[ $info[2] ] ) || $info[0] < 16 || $info[1] < 16 ) {
			return null;
		}
		return array(
			'bytes' => $bytes,
			'ext'   => self::TYPES[ $info[2] ],
		);
	}

	/**
	 * A GET from the company's site, refusing private addresses, at most a size.
	 *
	 * @param string $url   Address.
	 * @param int    $limit Bytes.
	 * @return string|null Body of a 200 answer.
	 */
	private static function get( string $url, int $limit ): ?string {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 3,
				'limit_response_size' => $limit,
				'headers'             => array( 'Accept' => 'text/html,image/*;q=0.9,*/*;q=0.5' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		return substr( (string) wp_remote_retrieve_body( $response ), 0, $limit );
	}

	/**
	 * The logos folder, created with an index file so it cannot be listed.
	 */
	private static function dir(): ?string {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return null;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . self::DIR;
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			self::filesystem()->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}

	/**
	 * A company's file name, without the extension: the same for the company always, and
	 * impossible to guess without the site's salt.
	 *
	 * @param int $id Company.
	 */
	public static function name( int $id ): string {
		return substr( hash_hmac( 'sha256', 'logo|' . $id, wp_salt( 'auth' ) ), 0, 24 );
	}

	/**
	 * Saves a company's logo.
	 *
	 * @param int    $id    Company.
	 * @param string $bytes Image.
	 * @param string $ext   Extension.
	 * @return string File name, or an empty string.
	 */
	private static function store( int $id, string $bytes, string $ext ): string {
		$dir = self::dir();
		if ( null === $dir ) {
			return '';
		}
		self::forget( $id );
		$file = self::name( $id ) . '.' . $ext;
		return self::filesystem()->put_contents( $dir . '/' . $file, $bytes ) ? $file : '';
	}

	/**
	 * Deletes a company's logo file, whatever its type.
	 *
	 * @param int $id Company.
	 */
	public static function forget( int $id ): void {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) ) {
			return;
		}
		$base = trailingslashit( $uploads['basedir'] ) . self::DIR . '/' . self::name( $id );
		foreach ( self::TYPES as $ext ) {
			if ( file_exists( $base . '.' . $ext ) ) {
				wp_delete_file( $base . '.' . $ext );
			}
		}
	}

	/**
	 * Deletes every logo and forgets that any was looked for.
	 */
	public static function delete_all(): void {
		global $wpdb;
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['basedir'] ) && is_dir( trailingslashit( $uploads['basedir'] ) . self::DIR ) ) {
			self::filesystem()->delete( trailingslashit( $uploads['basedir'] ) . self::DIR, true, 'd' );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET logo = '', logo_checked_at = NULL WHERE logo <> '' OR logo_checked_at IS NOT NULL", Schema::table( 'companies' ) ) );
		wp_cache_set_last_changed( 'stedica_crm_companies' );
	}

	/**
	 * The address of a company's logo, or null.
	 *
	 * @param string      $file       Stored file name.
	 * @param string|null $checked_at When it was fetched; none while a new domain waits.
	 */
	public static function url( string $file, ?string $checked_at ): ?string {
		if ( '' === $file || null === $checked_at || ! self::enabled() || 1 !== preg_match( '/^[a-f0-9]{24}\.(?:png|jpg|gif|webp|ico)$/', $file ) ) {
			return null;
		}
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) ) {
			return null;
		}
		return trailingslashit( $uploads['baseurl'] ) . self::DIR . '/' . $file . '?v=' . (int) strtotime( $checked_at . ' UTC' );
	}

	/**
	 * Direct file access: the plugin's own folder under uploads.
	 */
	private static function filesystem(): \WP_Filesystem_Direct {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new \WP_Filesystem_Direct( null );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
