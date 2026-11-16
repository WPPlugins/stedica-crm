<?php
/**
 * First-party website tracking.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Tracking;

use DateTimeImmutable;
use DateTimeZone;
use Stedica\CRM\Capture\Restriction;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Scoring\Engine;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tracking tables; events are written once and read live.

/**
 * The tracker is a small script served from the plugin. It does nothing until tracking is
 * allowed for the visitor:
 *
 * - Every visitor, wherever they are, must consent first. With the WP Consent API (a
 *   compliant cookie banner), its "statistics" consent decides. Another consent tool can
 *   answer through the `stedica_crm_tracking_consent` filter. Without either, nobody is
 *   tracked.
 * - The country the host already knows (CDN headers, WooCommerce's local geolocation
 *   database) is kept only as a hint on visitors outside the EU; the IP address is never sent
 *   to another service.
 * - Global Privacy Control, a do-not-track opt-out cookie, CRM staff and bots are never
 *   tracked.
 *
 * Page views carry no IP address. A visitor is a random first-party cookie, set only once
 * tracking is allowed, and becomes linked to a contact when they submit a form.
 */
final class Tracking {

	public const COOKIE = 'scrm_vid';

	public const OPT_OUT_COOKIE = 'scrm_optout';

	public const CRON = 'stedica_crm_tracking_daily';

	/**
	 * Country headers set by CDNs and hosts, read in this order.
	 */
	private const COUNTRY_HEADERS = array( 'HTTP_CF_IPCOUNTRY', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY', 'HTTP_X_COUNTRY_CODE', 'HTTP_X_GEO_COUNTRY', 'HTTP_FASTLY_GEO_COUNTRY', 'HTTP_X_APPENGINE_COUNTRY', 'GEOIP_COUNTRY_CODE' );

	private const ROLLED_OPTION = 'stedica_crm_tracking_rolled_until';

	/**
	 * EU and EEA countries, plus Switzerland: consent before anything is stored.
	 */
	private const EU = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'CH' );

	/**
	 * Click identifiers kept for attribution.
	 */
	private const CLICK_IDS = array( 'gclid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id' );

	/**
	 * UTM parameters kept for attribution.
	 */
	private const UTM = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' );

	/**
	 * Hooks the tracker, the WP Consent API registration and the daily job.
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'wp_consent_api_registered_' . plugin_basename( STEDICA_CRM_FILE ), '__return_true' );
		add_action( 'init', array( self::class, 'describe_cookies' ) );
		add_action( self::CRON, array( self::class, 'daily' ) );
		add_shortcode( 'stedica_crm_tracking_opt_out', array( self::class, 'opt_out_shortcode' ) );
		add_action( 'init', array( self::class, 'schedule' ), 20 );
	}

	/**
	 * Schedules the daily job if it is missing (deactivation clears it). On `init`, never
	 * earlier: scheduling runs every plugin's `cron_schedules` filter, and WooCommerce
	 * translates its labels there, which before `init` logs "translation loading triggered
	 * too early".
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Whether the site owner turned tracking on.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'tracking_enabled' );
	}

	/**
	 * Adds the tracker to front-end pages when tracking is on. CRM staff are not tracked.
	 */
	public static function enqueue(): void {
		if ( ! self::enabled() || current_user_can( Capabilities::ACCESS ) ) {
			return;
		}
		wp_enqueue_script(
			'stedica-crm-tracker',
			STEDICA_CRM_URL . 'assets/js/tracker.js',
			array(),
			STEDICA_CRM_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$config = array(
			'collect'    => rest_url( 'stedica-crm/v1/collect' ),
			'mode'       => rest_url( 'stedica-crm/v1/collect/mode' ),
			'consentApi' => function_exists( 'wp_has_consent' ),
			'postId'     => is_singular() ? (int) get_queried_object_id() : 0,
			'search'     => is_search() ? mb_substr( get_search_query( false ), 0, 190 ) : '',
		);
		wp_add_inline_script( 'stedica-crm-tracker', 'window.stedicaCRMTracker = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Tells the WP Consent API (and the banners that read it) about the cookies.
	 */
	public static function describe_cookies(): void {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		wp_add_cookie_info( Restriction::UNLOCK_COOKIE, 'Stedica CRM', 'functional', __( '6 months', 'stedica-crm' ), __( 'Set only when a visitor sends a form to read restricted content, so that content stays open for them.', 'stedica-crm' ) );
		if ( ! self::enabled() ) {
			return;
		}
		wp_add_cookie_info( self::COOKIE, 'Stedica CRM', 'statistics', __( '13 months', 'stedica-crm' ), __( 'Recognises a returning visitor so their page views can be counted and, after they submit a form, linked to their contact record.', 'stedica-crm' ) );
		wp_add_cookie_info( self::OPT_OUT_COOKIE, 'Stedica CRM', 'functional', __( '13 months', 'stedica-crm' ), __( 'Remembers that the visitor asked not to be tracked.', 'stedica-crm' ) );
	}

	/**
	 * A link that turns tracking off for the visitor: [stedica_crm_tracking_opt_out].
	 */
	public static function opt_out_shortcode(): string {
		wp_enqueue_script( 'stedica-crm-opt-out', STEDICA_CRM_URL . 'assets/js/opt-out.js', array(), STEDICA_CRM_VERSION, array( 'in_footer' => true ) );
		return '<button type="button" class="stedica-crm-opt-out" data-done="' . esc_attr__( 'You will not be tracked on this site.', 'stedica-crm' ) . '">' . esc_html__( 'Do not track my visits', 'stedica-crm' ) . '</button>';
	}

	/**
	 * The visitor's country, from what the host already knows, or an empty string.
	 */
	public static function country(): string {
		foreach ( self::COUNTRY_HEADERS as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$country = strtoupper( substr( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ), 0, 2 ) );
				if ( 1 === preg_match( '/^[A-Z]{2}$/', $country ) && ! in_array( $country, array( 'XX', 'T1' ), true ) ) {
					return $country;
				}
			}
		}
		$country = '';
		if ( class_exists( 'WC_Geolocation' ) && '' !== Consent::client_ip() ) {
			// Local database only: no fallback to an online lookup.
			$found   = \WC_Geolocation::geolocate_ip( Consent::client_ip(), false, false );
			$country = strtoupper( (string) ( $found['country'] ?? '' ) );
		}
		/**
		 * Filters the visitor country used to choose tracking rules. Never look it up
		 * online here: that would send the IP address to another service before consent.
		 *
		 * @param string $country Two-letter code, or empty when unknown.
		 */
		$country = strtoupper( (string) apply_filters( 'stedica_crm_visitor_country', $country ) );
		return 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
	}

	/**
	 * What the tracker can rely on on this site, for the settings screen.
	 *
	 * @return array{consent_api: bool, country_source: string, post_types: list<array{value: string, label: string}>}
	 */
	public static function status(): array {
		$source = 'none';
		foreach ( self::COUNTRY_HEADERS as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$source = 'host';
				break;
			}
		}
		if ( 'none' === $source && class_exists( 'WC_Geolocation' ) ) {
			$source = 'woocommerce';
		}
		if ( 'none' === $source && has_filter( 'stedica_crm_visitor_country' ) ) {
			$source = 'filter';
		}
		$post_types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name ) {
				$post_types[] = array(
					'value' => (string) $type->name,
					'label' => (string) $type->labels->name,
				);
			}
		}
		return array(
			'consent_api'    => function_exists( 'wp_has_consent' ),
			'country_source' => $source,
			'post_types'     => $post_types,
		);
	}

	/**
	 * The rules for a country: eu, uk, us or other. Unknown means eu.
	 *
	 * @param string $country Two-letter code.
	 */
	public static function jurisdiction( string $country ): string {
		if ( '' === $country || in_array( $country, self::EU, true ) ) {
			return 'eu';
		}
		if ( 'GB' === $country ) {
			return 'uk';
		}
		return 'US' === $country ? 'us' : 'other';
	}

	/**
	 * Whether this request may be tracked: tracking on, not staff, not a bot, no opt-out,
	 * no GPC, and the visitor's consent, for every visitor wherever they are.
	 *
	 * @param bool $gpc Whether the browser sent Global Privacy Control.
	 * @return array{allowed: bool, jurisdiction: string, reason: string}
	 */
	public static function decision( bool $gpc = false ): array {
		$jurisdiction = self::jurisdiction( self::country() );
		$deny         = static fn( string $reason ) => array(
			'allowed'      => false,
			'jurisdiction' => $jurisdiction,
			'reason'       => $reason,
		);
		if ( ! self::enabled() ) {
			return $deny( 'disabled' );
		}
		if ( $gpc || Consent::gpc_header() ) {
			return $deny( 'gpc' );
		}
		if ( isset( $_COOKIE[ self::OPT_OUT_COOKIE ] ) || self::is_bot() ) {
			return $deny( isset( $_COOKIE[ self::OPT_OUT_COOKIE ] ) ? 'opted_out' : 'bot' );
		}
		$consent = function_exists( 'wp_has_consent' ) ? (bool) wp_has_consent( 'statistics' ) : null;
		/**
		 * Filters whether this visitor consented to statistics tracking, for consent tools that
		 * do not support the WP Consent API. Return true only when the visitor said yes.
		 *
		 * @param bool|null $consent The WP Consent API's answer, or null when it is not present.
		 */
		$consent = apply_filters( 'stedica_crm_tracking_consent', $consent );
		if ( true === $consent ) {
			return array(
				'allowed'      => true,
				'jurisdiction' => $jurisdiction,
				'reason'       => 'consent',
			);
		}
		return $deny( null === $consent ? 'needs_consent' : 'no_consent' );
	}

	/**
	 * Records a page view or a site search from the tracker.
	 *
	 * @param array<string, mixed> $event type, path, post_id, query, referrer, utm.
	 * @return string What happened: recorded, or why not.
	 */
	public static function collect( array $event ): string {
		global $wpdb;
		$decision = self::decision( ! empty( $event['gpc'] ) );
		if ( ! $decision['allowed'] ) {
			return $decision['reason'];
		}
		$type = 'search' === ( $event['type'] ?? '' ) ? 'search' : 'view';
		$path = self::clean_path( is_scalar( $event['path'] ?? null ) ? (string) $event['path'] : '' );
		if ( '' === $path ) {
			return 'invalid';
		}
		// Per network as well as per visitor: one client keeping many visitor cookies still gets 120.
		if ( ! Rate_Limit::allow( 'collect', 120, MINUTE_IN_SECONDS ) ) {
			return 'limited';
		}
		$visitor = self::visitor( true, $decision['jurisdiction'] );
		if ( null === $visitor ) {
			return 'limited';
		}
		// At most 60 events a minute per visitor.
		$recent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE visitor_id = %d AND created_at > %s', Schema::table( 'page_events' ), $visitor['id'], gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ) );
		if ( $recent >= 60 ) {
			return 'limited';
		}
		$post_id = is_numeric( $event['post_id'] ?? null ) ? max( 0, (int) $event['post_id'] ) : 0;
		if ( $post_id > 0 && ! is_post_publicly_viewable( $post_id ) ) {
			// Only public posts: titles of drafts and private posts must not reach the CRM this way.
			$post_id = 0;
		}
		$now   = current_time( 'mysql', true );
		$group = Page_Groups::classify( $path, $post_id );
		$query = 'search' === $type && is_scalar( $event['query'] ?? null ) ? mb_substr( sanitize_text_field( (string) $event['query'] ), 0, 190 ) : '';
		$wpdb->insert(
			Schema::table( 'page_events' ),
			array(
				'visitor_id' => $visitor['id'],
				'contact_id' => $visitor['contact_id'],
				'type'       => $type,
				'path'       => $path,
				'post_id'    => $post_id > 0 ? $post_id : null,
				'page_group' => $group,
				'query'      => $query,
				'created_at' => $now,
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		$touch   = 'view' === $type ? self::touch( $event, $path ) : array();
		$changes = array( 'last_seen_at' => $now );
		if ( 'view' === $type ) {
			$changes['page_views'] = $visitor['page_views'] + 1;
		}
		if ( $touch ) {
			$changes['last_touch'] = (string) wp_json_encode( $touch );
			if ( null === $visitor['first_touch'] ) {
				$changes['first_touch'] = $changes['last_touch'];
			}
		} elseif ( null === $visitor['first_touch'] && 'view' === $type ) {
			$changes['first_touch'] = (string) wp_json_encode(
				array(
					'channel'      => 'direct',
					'landing_page' => $path,
					'at'           => $now,
				)
			);
		}
		$wpdb->update( Schema::table( 'visitors' ), $changes, array( 'id' => $visitor['id'] ) );
		if ( $visitor['contact_id'] ) {
			$wpdb->update( Schema::table( 'contacts' ), array( 'last_seen_at' => $now ), array( 'id' => $visitor['contact_id'] ), array( '%s' ), array( '%d' ) );
			if ( $touch ) {
				self::apply_touch( (int) $visitor['contact_id'], $touch );
			}
			Engine::queue( (int) $visitor['contact_id'] );

			/**
			 * Fires after a known visitor views a page or searches the site.
			 *
			 * @param int    $contact_id Contact.
			 * @param string $type       view or search.
			 * @param string $page_group The page's group, or "".
			 * @param string $query      Search words, for a search.
			 */
			do_action( 'stedica_crm_page_event', (int) $visitor['contact_id'], $type, (string) $group, $query );
		}
		return 'recorded';
	}

	/**
	 * Forgets the visitor in this browser and remembers not to track it again.
	 */
	public static function opt_out(): void {
		global $wpdb;
		$key = self::cookie_key();
		if ( '' !== $key ) {
			$wpdb->delete(
				Schema::table( 'visitors' ),
				array(
					'visitor_key' => $key,
					'contact_id'  => null,
				)
			);
		}
		self::set_cookie( self::COOKIE, '', time() - YEAR_IN_SECONDS, true );
		self::set_cookie( self::OPT_OUT_COOKIE, '1', time() + 395 * DAY_IN_SECONDS, false );
	}

	/**
	 * Links this browser's visitor to a contact (a form was submitted) and gives the contact
	 * the visitor's attribution and page history.
	 *
	 * @param int $contact_id Contact.
	 * @return bool Whether a visitor was linked.
	 */
	public static function link_current_visitor( int $contact_id ): bool {
		global $wpdb;
		$visitor = self::visitor( false, '' );
		if ( null === $visitor ) {
			return false;
		}
		if ( null !== $visitor['contact_id'] && (int) $visitor['contact_id'] !== $contact_id ) {
			// This browser already belongs to someone: a form sent with another person's email
			// must not hand them its history.
			return false;
		}
		$wpdb->update( Schema::table( 'visitors' ), array( 'contact_id' => $contact_id ), array( 'id' => $visitor['id'] ), array( '%d' ), array( '%d' ) );
		$wpdb->update(
			Schema::table( 'page_events' ),
			array( 'contact_id' => $contact_id ),
			array(
				'visitor_id' => $visitor['id'],
				'contact_id' => null,
			),
			array( '%d' ),
			array( '%d' )
		);
		$first = json_decode( (string) $visitor['first_touch'], true );
		$last  = json_decode( (string) $visitor['last_touch'], true );
		if ( is_array( $first ) ) {
			self::apply_touch( $contact_id, $first );
		}
		if ( is_array( $last ) ) {
			self::apply_touch( $contact_id, $last );
		}
		$wpdb->update( Schema::table( 'contacts' ), array( 'last_seen_at' => $visitor['last_seen_at'] ), array( 'id' => $contact_id ), array( '%s' ), array( '%d' ) );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		Engine::queue( $contact_id );
		return true;
	}

	/**
	 * Gives a contact a touch: it becomes the first touch if there is none yet, and always
	 * the last touch. The contact's source is named after the first touch.
	 *
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $touch      Touch from touch().
	 */
	public static function apply_touch( int $contact_id, array $touch ): void {
		global $wpdb;
		$current = $wpdb->get_row( $wpdb->prepare( 'SELECT first_touch FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ), ARRAY_A );
		if ( ! is_array( $current ) ) {
			return;
		}
		$json    = (string) wp_json_encode( $touch );
		$changes = array( 'last_touch' => $json );
		if ( null === $current['first_touch'] || '' === $current['first_touch'] ) {
			$changes['first_touch'] = $json;
			$changes['source']      = self::source_label( $touch );
		}
		$wpdb->update( Schema::table( 'contacts' ), $changes, array( 'id' => $contact_id ) );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
	}

	/**
	 * A touch from an event or a form's hidden fields: UTM parameters, click ids, an
	 * external referrer, and the landing page. Empty when the visit carries none of them.
	 *
	 * @param array<string, mixed> $event Event with utm, referrer.
	 * @param string               $path  Landing page path.
	 * @return array<string, string>
	 */
	public static function touch( array $event, string $path ): array {
		$touch = array();
		$utm   = (array) ( $event['utm'] ?? array() );
		foreach ( array_merge( self::UTM, self::CLICK_IDS ) as $key ) {
			if ( ! empty( $utm[ $key ] ) && is_scalar( $utm[ $key ] ) ) {
				$touch[ $key ] = mb_substr( sanitize_text_field( (string) $utm[ $key ] ), 0, 100 );
			}
		}
		$referrer = is_scalar( $event['referrer'] ?? null ) ? (string) $event['referrer'] : '';
		$host     = (string) wp_parse_url( $referrer, PHP_URL_HOST );
		$own      = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' !== $host && strtolower( $host ) !== strtolower( $own ) ) {
			$touch['referrer'] = mb_substr( strtolower( preg_replace( '/^www\./', '', $host ) ), 0, 100 );
		}
		if ( ! $touch ) {
			return array();
		}
		$touch['channel']      = self::channel( $touch );
		$touch['landing_page'] = $path;
		$touch['at']           = current_time( 'mysql', true );
		return $touch;
	}

	/**
	 * A readable source for a touch: "google / cpc", "newsletter", "referral: example.com".
	 *
	 * @param array<string, mixed> $touch Touch.
	 */
	public static function source_label( array $touch ): string {
		if ( ! empty( $touch['utm_source'] ) ) {
			return mb_substr( $touch['utm_source'] . ( empty( $touch['utm_medium'] ) ? '' : ' / ' . $touch['utm_medium'] ), 0, 100 );
		}
		if ( ! empty( $touch['referrer'] ) ) {
			return mb_substr( (string) $touch['referrer'], 0, 100 );
		}
		return (string) ( $touch['channel'] ?? 'direct' );
	}

	/**
	 * Website activity for a contact: attribution, totals, page groups, searches, recent
	 * pages and topics of interest.
	 *
	 * @param int $contact_id Contact.
	 * @return array<string, mixed>
	 */
	public static function activity( int $contact_id ): array {
		global $wpdb;
		$events = Schema::table( 'page_events' );
		$since  = gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
		$totals = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS views, MAX(created_at) AS last_seen FROM %i WHERE contact_id = %d AND type = 'view'", $events, $contact_id ), ARRAY_A );
		$groups = $wpdb->get_results( $wpdb->prepare( "SELECT page_group, COUNT(*) AS n FROM %i WHERE contact_id = %d AND type = 'view' AND page_group <> '' AND created_at > %s GROUP BY page_group ORDER BY n DESC", $events, $contact_id, $since ), ARRAY_A );
		$search = $wpdb->get_results( $wpdb->prepare( "SELECT query, MAX(created_at) AS at FROM %i WHERE contact_id = %d AND type = 'search' GROUP BY query ORDER BY at DESC LIMIT 10", $events, $contact_id ), ARRAY_A );
		$recent = $wpdb->get_results( $wpdb->prepare( "SELECT path, post_id, page_group, created_at FROM %i WHERE contact_id = %d AND type = 'view' ORDER BY created_at DESC, id DESC LIMIT 20", $events, $contact_id ), ARRAY_A );
		$posts  = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE contact_id = %d AND type = 'view' AND post_id IS NOT NULL ORDER BY created_at DESC LIMIT 200", $events, $contact_id ) );
		$days   = $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM %i WHERE contact_id = %d AND type = 'view' ORDER BY created_at DESC LIMIT 1000", $events, $contact_id ) );
		$person = $wpdb->get_row( $wpdb->prepare( 'SELECT source, first_touch, last_touch FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ), ARRAY_A );
		$names  = Page_Groups::names();

		$visits = count( array_unique( array_map( static fn( $at ) => substr( (string) $at, 0, 10 ), (array) $days ) ) );
		return array(
			'source'        => (string) ( $person['source'] ?? '' ),
			'first_touch'   => json_decode( (string) ( $person['first_touch'] ?? '' ), true ),
			'last_touch'    => json_decode( (string) ( $person['last_touch'] ?? '' ), true ),
			'page_views'    => (int) ( $totals['views'] ?? 0 ),
			'days_visited'  => $visits,
			'last_seen'     => $totals['last_seen'] ?? null,
			'page_groups'   => array_map(
				static fn( $row ) => array(
					'key'   => (string) $row['page_group'],
					'name'  => $names[ (string) $row['page_group'] ] ?? (string) $row['page_group'],
					'views' => (int) $row['n'],
				),
				(array) $groups
			),
			'searches'      => array_map(
				static fn( $row ) => array(
					'query' => (string) $row['query'],
					'at'    => (string) $row['at'],
				),
				(array) $search
			),
			'recent_pages'  => array_map(
				static fn( $row ) => array(
					'path'  => (string) $row['path'],
					'title' => $row['post_id'] ? get_the_title( (int) $row['post_id'] ) : '',
					'group' => $names[ (string) $row['page_group'] ] ?? '',
					'at'    => (string) $row['created_at'],
				),
				(array) $recent
			),
			'interests'     => self::interests( array_map( 'intval', (array) $posts ) ),
			'tracking_live' => self::enabled(),
		);
	}

	/**
	 * Topics from the categories, tags and Stedica SEO focus keywords of pages read, most
	 * frequent first.
	 *
	 * @param list<int> $post_ids Posts viewed, with repeats.
	 * @return list<array{name: string, count: int}>
	 */
	private static function interests( array $post_ids ): array {
		$counts = array();
		foreach ( array_count_values( array_filter( $post_ids ) ) as $post_id => $views ) {
			$terms = wp_get_post_terms( (int) $post_id, array( 'category', 'post_tag', 'product_cat', 'product_tag' ) );
			$names = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				// The default category says nothing about interests.
				if ( (int) get_option( 'default_category' ) !== (int) $term->term_id ) {
					$names[] = $term->name;
				}
			}
			$focus = (string) get_post_meta( (int) $post_id, '_stedica_focus_keyword', true );
			if ( '' !== $focus ) {
				$names[] = $focus;
			}
			foreach ( $names as $name ) {
				$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + $views;
			}
		}
		arsort( $counts );
		$top = array();
		foreach ( array_slice( $counts, 0, 8, true ) as $name => $count ) {
			$top[] = array(
				'name'  => (string) $name,
				'count' => (int) $count,
			);
		}
		return $top;
	}

	/**
	 * Daily: roll page views up by day and page group, then purge raw events past their
	 * retention (anonymous and identified separately) and visitors seen too long ago.
	 */
	public static function daily(): void {
		global $wpdb;
		$events   = Schema::table( 'page_events' );
		$utc      = new DateTimeZone( 'UTC' );
		$today    = new DateTimeImmutable( 'today', $utc );
		$rolled   = (string) get_option( self::ROLLED_OPTION, '' );
		$day      = '' === $rolled ? $today->modify( '-30 days' ) : ( new DateTimeImmutable( $rolled, $utc ) )->modify( '+1 day' );
		$earliest = $today->modify( '-30 days' );
		$day      = $day < $earliest ? $earliest : $day;
		for ( ; $day < $today; $day = $day->modify( '+1 day' ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT page_group, SUM(CASE WHEN type = 'view' THEN 1 ELSE 0 END) AS views, COUNT(DISTINCT visitor_id) AS visitors, SUM(CASE WHEN type = 'search' THEN 1 ELSE 0 END) AS searches FROM %i WHERE created_at >= %s AND created_at < %s GROUP BY page_group",
					$events,
					$day->format( 'Y-m-d H:i:s' ),
					$day->modify( '+1 day' )->format( 'Y-m-d H:i:s' )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$wpdb->replace(
					Schema::table( 'page_daily' ),
					array(
						'day'        => $day->format( 'Y-m-d' ),
						'page_group' => (string) $row['page_group'],
						'views'      => (int) $row['views'],
						'visitors'   => (int) $row['visitors'],
						'searches'   => (int) $row['searches'],
					),
					array( '%s', '%s', '%d', '%d', '%d' )
				);
			}
			update_option( self::ROLLED_OPTION, $day->format( 'Y-m-d' ), false );
		}

		$anonymous  = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'tracking_anonymous_days' ) * DAY_IN_SECONDS );
		$identified = gmdate( 'Y-m-d H:i:s', time() - (int) Settings::get( 'tracking_identified_days' ) * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id IS NULL AND created_at < %s', $events, $anonymous ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id IS NOT NULL AND created_at < %s', $events, $identified ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id IS NULL AND last_seen_at < %s', Schema::table( 'visitors' ), $anonymous ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id IS NOT NULL AND last_seen_at < %s', Schema::table( 'visitors' ), $identified ) );
	}

	/**
	 * Erases a contact's website history (the contact was deleted or erased).
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'page_events' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'visitors' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Moves a merged contact's website history to the surviving contact.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'page_events' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
		$wpdb->update( Schema::table( 'visitors' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * This browser's visitor, optionally created (and its cookie set). Creation is limited
	 * to 30 new visitors a minute per client, which stops cookie-less bots from flooding
	 * the table.
	 *
	 * @param bool   $create       Whether to create one when there is none.
	 * @param string $jurisdiction Rules the visitor came under; stored as a country hint only.
	 * @return array<string, mixed>|null
	 */
	private static function visitor( bool $create, string $jurisdiction ): ?array {
		global $wpdb;
		$table = Schema::table( 'visitors' );
		$key   = self::cookie_key();
		if ( '' !== $key ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE visitor_key = %s', $table, $key ), ARRAY_A );
			if ( is_array( $row ) ) {
				return self::visitor_row( $row );
			}
		}
		if ( ! $create || ! Rate_Limit::allow( 'new-visitor', 30, MINUTE_IN_SECONDS ) ) {
			return null;
		}
		$key = bin2hex( random_bytes( 16 ) );
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			$table,
			array(
				'visitor_key'   => $key,
				'country'       => 'eu' === $jurisdiction ? '' : self::country(),
				'first_seen_at' => $now,
				'last_seen_at'  => $now,
			),
			array( '%s', '%s', '%s', '%s' )
		);
		self::set_cookie( self::COOKIE, $key, time() + 395 * DAY_IN_SECONDS, true );
		$_COOKIE[ self::COOKIE ] = $key;
		$row                     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE visitor_key = %s', $table, $key ), ARRAY_A );
		return is_array( $row ) ? self::visitor_row( $row ) : null;
	}

	/**
	 * Casts a visitor row.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function visitor_row( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'contact_id'   => null === $row['contact_id'] ? null : (int) $row['contact_id'],
			'first_touch'  => $row['first_touch'],
			'last_touch'   => $row['last_touch'],
			'page_views'   => (int) $row['page_views'],
			'last_seen_at' => (string) $row['last_seen_at'],
		);
	}

	/**
	 * The visitor key from the cookie, if it is well formed.
	 */
	private static function cookie_key(): string {
		$key = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '';
	}

	/**
	 * Sets a first-party cookie. Restricted content's unlock cookie uses it too.
	 *
	 * @param string $name      Name.
	 * @param string $value     Value.
	 * @param int    $expires   Unix time.
	 * @param bool   $http_only Hidden from scripts.
	 */
	public static function set_cookie( string $name, string $value, int $expires, bool $http_only ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => $http_only,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * A path from the tracker, reduced to the path itself (no query string or fragment).
	 *
	 * @param string $path Submitted path.
	 */
	private static function clean_path( string $path ): string {
		$path = (string) wp_parse_url( $path, PHP_URL_PATH );
		return '' === $path || '/' !== $path[0] ? '' : mb_substr( sanitize_text_field( $path ), 0, 255 );
	}

	/**
	 * The marketing channel of a touch.
	 *
	 * @param array<string, string> $touch Touch.
	 */
	private static function channel( array $touch ): string {
		$medium = strtolower( $touch['utm_medium'] ?? '' );
		if ( isset( $touch['gclid'] ) || isset( $touch['msclkid'] ) || in_array( $medium, array( 'cpc', 'ppc', 'paid', 'paidsearch' ), true ) ) {
			return 'paid_search';
		}
		if ( isset( $touch['fbclid'] ) || isset( $touch['ttclid'] ) || isset( $touch['li_fat_id'] ) || in_array( $medium, array( 'social', 'paid_social', 'paidsocial' ), true ) ) {
			return 'social';
		}
		if ( 'email' === $medium ) {
			return 'email';
		}
		if ( '' !== $medium || isset( $touch['utm_source'] ) ) {
			return 'campaign';
		}
		// Whole domain labels only: "t.co" must not match microsoft.com, nor "x.com" netflix.com.
		$referrer = (string) ( $touch['referrer'] ?? '' );
		if ( 1 === preg_match( '/(^|\.)(google|bing|duckduckgo|yahoo|yandex|ecosia|baidu)(\.[a-z]{2,3}){1,2}$/', $referrer ) ) {
			return 'organic_search';
		}
		if ( 1 === preg_match( '/(^|\.)(facebook\.com|fb\.com|instagram\.com|linkedin\.com|lnkd\.in|t\.co|twitter\.com|x\.com|tiktok\.com|youtube\.com|youtu\.be|reddit\.com|pinterest(\.[a-z]{2,3}){1,2})$/', $referrer ) ) {
			return 'social';
		}
		return 'referral';
	}

	/**
	 * Whether the user agent looks like a crawler or headless browser.
	 */
	private static function is_bot(): bool {
		$agent = strtolower( Consent::user_agent() );
		return '' === $agent || 1 === preg_match( '/bot|crawl|spider|slurp|headless|lighthouse|pingdom|monitor|curl|wget|python|scrapy|preview/', $agent );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
