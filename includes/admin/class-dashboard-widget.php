<?php
/**
 * The "Stedica CRM" widget on the WordPress dashboard.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Admin;

use NumberFormatter;
use Stedica\CRM\App\App_Shell;
use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Commerce\Carts;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Deal_Insights;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Scoring\Jobs;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Tracking;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * What someone opening wp-admin wants to know: how the CRM is doing, what needs them, and
 * what came in lately. Four figures, the warnings, a few notes and the newest contacts.
 *
 * Figures come from the app's own REST routes where the app shows them, so the widget never
 * disagrees with the CRM and respects "own records only". They are cached per user for five
 * minutes: the dashboard loads on almost every visit to wp-admin. Only users with CRM access
 * see the widget, and it never mentions paid features.
 */
final class Dashboard_Widget {

	public const ID = 'stedica_crm_overview';

	private const CACHE_PREFIX = 'stedica_crm_dashboard_';

	private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Daily jobs: late by more than this, WP-Cron is not running them.
	 */
	private const LATE = 2 * HOUR_IN_SECONDS;

	/**
	 * Hooks the widget and its styles.
	 */
	public static function register(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the widget for users who work in the CRM.
	 */
	public static function add(): void {
		if ( ! current_user_can( Capabilities::ACCESS ) ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, esc_html__( 'Stedica CRM', 'stedica-crm' ), array( self::class, 'render' ) );
	}

	/**
	 * Styles for the widget, on the dashboard only. The icon goes before the widget's own
	 * heading through CSS, not as markup in the title, which core may escape.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( 'index.php' !== $hook_suffix || ! current_user_can( Capabilities::ACCESS ) ) {
			return;
		}
		$id = '#' . self::ID;
		wp_register_style( 'stedica-crm-dashboard', false, array(), STEDICA_CRM_VERSION );
		wp_enqueue_style( 'stedica-crm-dashboard' );
		wp_add_inline_style(
			'stedica-crm-dashboard',
			"{$id} .hndle{display:flex;align-items:center;justify-content:flex-start;gap:8px}"
			. "{$id} .hndle::before{content:\"\";flex:none;width:20px;height:20px;background:url(" . esc_url( Admin_Menu::icon_url() ) . ') no-repeat center/contain}'
			. "{$id} .scrm-dash__stats{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0 0 14px}"
			. "{$id} .scrm-dash__stat{display:block;padding:8px 10px;border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7;color:#1d2327;text-decoration:none}"
			. "{$id} .scrm-dash__stat:hover,{$id} .scrm-dash__stat:focus{border-color:#2271b1}"
			. "{$id} .scrm-dash__value{display:block;font-size:20px;font-weight:600;line-height:1.2;overflow-wrap:anywhere}"
			. "{$id} .scrm-dash__label{display:block;font-size:12px;color:#646970}"
			. "{$id} .scrm-dash__heading{margin:0 0 6px;font-size:13px}"
			. "{$id} .scrm-dash__list{margin:0 0 14px}"
			. "{$id} .scrm-dash__list li{display:flex;align-items:flex-start;gap:6px;margin:0 0 6px}"
			. "{$id} .scrm-dash__list .dashicons{flex:none;width:18px;height:18px;font-size:18px}"
			. "{$id} .scrm-dash__alert .dashicons{color:#d63638}"
			. "{$id} .scrm-dash__ok .dashicons{color:#00a32a}"
			. "{$id} .scrm-dash__note .dashicons{color:#646970}"
			. "{$id} .scrm-dash__recent li{justify-content:space-between;gap:12px}"
			. "{$id} .scrm-dash__when{color:#646970;white-space:nowrap}"
			. "{$id} .scrm-dash__links{margin:0;padding-top:10px;border-top:1px solid #f0f0f1}"
		);
	}

	/**
	 * Prints the widget.
	 */
	public static function render(): void {
		$snap = self::snapshot();
		$app  = static fn( string $route ): string => admin_url( 'admin.php?page=' . Admin_Menu::SLUG ) . '#/' . $route;

		if ( 0 === $snap['contacts'] ) {
			printf( '<p>%s</p><p>', esc_html__( 'No contacts yet. Add your first contact or import a list, and this panel will show what needs you.', 'stedica-crm' ) );
			printf( '<a class="button button-primary" href="%1$s">%2$s</a> ', esc_url( $app( 'contacts' ) ), esc_html__( 'Open Stedica CRM', 'stedica-crm' ) );
			if ( current_user_can( Capabilities::IMPORT ) ) {
				printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $app( 'import' ) ), esc_html__( 'Import contacts', 'stedica-crm' ) );
			}
			echo '</p>';
			return;
		}

		echo '<div class="scrm-dash"><div class="scrm-dash__stats">';
		self::stat( $app( 'contacts' ), number_format_i18n( $snap['contacts'] ), __( 'Contacts', 'stedica-crm' ) );
		self::stat( $app( 'contacts' ), number_format_i18n( $snap['new_contacts'] ), __( 'New contacts, 7 days', 'stedica-crm' ) );
		self::stat( $app( 'deals' ), number_format_i18n( $snap['open_deals'] ), __( 'Open deals', 'stedica-crm' ) );
		self::stat( $app( 'deals' ), self::money( $snap['open_value'] ), __( 'Open pipeline', 'stedica-crm' ) );
		echo '</div>';

		printf( '<h3 class="scrm-dash__heading">%s</h3><ul class="scrm-dash__list">', esc_html__( 'Needs attention', 'stedica-crm' ) );
		$warnings = self::warnings( $snap, $app );
		foreach ( $warnings as $warning ) {
			self::line( 'alert', 'warning', $warning[0], $warning[1] );
		}
		if ( ! $warnings ) {
			self::line( 'ok', 'yes-alt', __( 'Nothing needs your attention.', 'stedica-crm' ) );
		}
		echo '</ul>';

		$notes = self::notes( $snap, $app );
		if ( $notes ) {
			echo '<ul class="scrm-dash__list">';
			foreach ( $notes as $note ) {
				self::line( 'note', 'info-outline', $note[0], $note[1] );
			}
			echo '</ul>';
		}

		if ( $snap['recent'] ) {
			printf( '<h3 class="scrm-dash__heading">%s</h3><ul class="scrm-dash__list scrm-dash__recent">', esc_html__( 'Newest contacts', 'stedica-crm' ) );
			foreach ( $snap['recent'] as $contact ) {
				printf(
					'<li><a href="%1$s">%2$s</a><span class="scrm-dash__when">%3$s</span></li>',
					esc_url( $app( 'contacts/' . $contact['id'] ) ),
					esc_html( '' !== $contact['name'] ? $contact['name'] : __( '(no name)', 'stedica-crm' ) ),
					/* translators: %s: how long ago, such as "2 hours". */
					esc_html( $contact['created'] > 0 ? sprintf( __( '%s ago', 'stedica-crm' ), human_time_diff( $contact['created'] ) ) : '' )
				);
			}
			echo '</ul>';
		}

		printf(
			'<p class="scrm-dash__links"><a href="%1$s">%2$s</a> &middot; <a href="%3$s">%4$s</a></p></div>',
			esc_url( $app( 'today' ) ),
			esc_html__( 'Open Stedica CRM', 'stedica-crm' ),
			esc_url( App_Shell::url() ),
			esc_html__( 'Mobile app', 'stedica-crm' )
		);
	}

	/**
	 * The figures for the current user, cached for five minutes.
	 *
	 * @return array{contacts: int, new_contacts: int, open_deals: int, open_value: float, overdue: int, due_today: int, attention: int, qualified: int, carts: int, failed_forms: int, failed_imports: int, jobs_late: bool, email: array{warnings: list<array{code: string, message: string}>, latest: array<string, mixed>|null}|null, recent: list<array{id: int, name: string, created: int}>}
	 */
	public static function snapshot(): array {
		$key    = self::CACHE_PREFIX . get_current_user_id();
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['contacts'] ) ) {
			return $cached;
		}

		$scope  = Scope::current();
		$recent = self::get(
			'/contacts',
			array(
				'per_page' => 5,
				'orderby'  => 'created_at',
				'order'    => 'desc',
			)
		);
		$totals = Deal_Insights::open_totals( $scope );
		$snap   = array(
			'contacts'       => self::total( $recent ),
			'new_contacts'   => self::total(
				self::get(
					'/contacts',
					array(
						'per_page' => 1,
						'filter'   => (string) wp_json_encode(
							array(
								'match'      => 'all',
								'conditions' => array(
									array(
										'field' => 'created_at',
										'op'    => 'in_last_days',
										'value' => 7,
									),
								),
							)
						),
					)
				)
			),
			'open_deals'     => $totals['count'],
			'open_value'     => $totals['value'],
			'overdue'        => self::total(
				self::get(
					'/tasks',
					array(
						'owner'    => 'me',
						'status'   => 'open',
						'due'      => 'overdue',
						'per_page' => 1,
					)
				)
			),
			'due_today'      => self::total(
				self::get(
					'/tasks',
					array(
						'owner'    => 'me',
						'status'   => 'open',
						'due'      => 'today',
						'per_page' => 1,
					)
				)
			),
			'attention'      => (int) ( self::get( '/deals/attention', array( 'limit' => 1 ) )?->get_data()['total'] ?? 0 ),
			'qualified'      => current_user_can( Capabilities::VIEW_REPORTS ) ? count( (array) ( self::get( '/scoring/qualified', array( 'days' => 14 ) )?->get_data() ?? array() ) ) : 0,
			'carts'          => Woo::active() && Settings::get( 'carts_enabled' ) && current_user_can( Capabilities::VIEW_ALL ) ? Carts::stats( 7 )['abandoned']['count'] : 0,
			'failed_forms'   => current_user_can( Capabilities::IMPORT ) && current_user_can( Capabilities::VIEW_ALL ) ? self::failures( 'form_entries', 'outcome', 'error', 'created_at' ) : 0,
			'failed_imports' => current_user_can( Capabilities::IMPORT ) ? self::failures( 'imports', 'status', 'failed', 'updated_at' ) : 0,
			'jobs_late'      => current_user_can( Capabilities::MANAGE_SETTINGS ) && self::jobs_late(),
			'email'          => self::email(),
			'recent'         => array(),
		);
		foreach ( (array) ( $recent?->get_data() ?? array() ) as $contact ) {
			$created          = (string) ( $contact['created_at'] ?? '' );
			$snap['recent'][] = array(
				'id'      => (int) ( $contact['id'] ?? 0 ),
				'name'    => (string) ( $contact['name'] ?? '' ),
				'created' => '' === $created ? 0 : (int) strtotime( str_ends_with( $created, 'Z' ) ? $created : $created . ' UTC' ),
			);
		}
		set_transient( $key, $snap, self::CACHE_TTL );
		return $snap;
	}

	/**
	 * Problems someone should act on, each with where to fix it.
	 *
	 * @param array<string, mixed>     $snap Figures.
	 * @param callable(string): string $app  App address for a route.
	 * @return list<array{0: string, 1: string}> Text and link.
	 */
	private static function warnings( array $snap, callable $app ): array {
		$warnings = array();
		if ( $snap['overdue'] > 0 ) {
			/* translators: %s: number of tasks. */
			$warnings[] = array( sprintf( _n( '%s overdue task assigned to you', '%s overdue tasks assigned to you', $snap['overdue'], 'stedica-crm' ), number_format_i18n( $snap['overdue'] ) ), $app( 'tasks' ) );
		}
		if ( $snap['attention'] > 0 ) {
			/* translators: %s: number of deals. */
			$warnings[] = array( sprintf( _n( '%s deal needs attention: stalled, past its close date or with an overdue task', '%s deals need attention: stalled, past their close date or with an overdue task', $snap['attention'], 'stedica-crm' ), number_format_i18n( $snap['attention'] ) ), $app( 'deals' ) );
		}
		if ( $snap['failed_forms'] > 0 ) {
			/* translators: %s: number of form submissions. */
			$warnings[] = array( sprintf( _n( '%s form submission could not be saved in the last 7 days', '%s form submissions could not be saved in the last 7 days', $snap['failed_forms'], 'stedica-crm' ), number_format_i18n( $snap['failed_forms'] ) ), $app( 'forms' ) );
		}
		if ( $snap['failed_imports'] > 0 ) {
			/* translators: %s: number of imports. */
			$warnings[] = array( sprintf( _n( '%s import failed in the last 7 days', '%s imports failed in the last 7 days', $snap['failed_imports'], 'stedica-crm' ), number_format_i18n( $snap['failed_imports'] ) ), $app( 'import' ) );
		}
		foreach ( $snap['email']['warnings'] ?? array() as $warning ) {
			$latest     = $snap['email']['latest'] ?? null;
			$where      = 'bounce_rate' === $warning['code'] && is_array( $latest ) ? 'email/campaigns/' . (int) $latest['id'] : 'settings/email';
			$warnings[] = array( $warning['message'], current_user_can( Capabilities::MANAGE_SETTINGS ) || 'settings/email' !== $where ? $app( $where ) : '' );
		}
		if ( $snap['jobs_late'] ) {
			$warnings[] = array(
				__( 'Scheduled jobs are behind, so scores, store figures and clean-ups are out of date. Check that WP-Cron runs on this site.', 'stedica-crm' ),
				current_user_can( 'view_site_health_checks' ) ? admin_url( 'site-health.php' ) : '',
			);
		}
		return $warnings;
	}

	/**
	 * Things worth knowing that are not problems.
	 *
	 * @param array<string, mixed>     $snap Figures.
	 * @param callable(string): string $app  App address for a route.
	 * @return list<array{0: string, 1: string}> Text and link.
	 */
	private static function notes( array $snap, callable $app ): array {
		$notes = array();
		if ( $snap['due_today'] > 0 ) {
			/* translators: %s: number of tasks. */
			$notes[] = array( sprintf( _n( '%s task due today', '%s tasks due today', $snap['due_today'], 'stedica-crm' ), number_format_i18n( $snap['due_today'] ) ), $app( 'today' ) );
		}
		if ( $snap['qualified'] > 0 ) {
			/* translators: %s: number of leads. */
			$notes[] = array( sprintf( _n( '%s lead qualified in the last 14 days', '%s leads qualified in the last 14 days', $snap['qualified'], 'stedica-crm' ), number_format_i18n( $snap['qualified'] ) ), $app( 'scoring' ) );
		}
		$latest = $snap['email']['latest'] ?? null;
		if ( is_array( $latest ) ) {
			$name = (string) $latest['name'];
			$link = $app( 'email/campaigns/' . (int) $latest['id'] );
			if ( in_array( $latest['status'], array( 'preparing', 'sending' ), true ) ) {
				/* translators: %s: campaign name. */
				$notes[] = array( sprintf( __( '“%s” is sending now', 'stedica-crm' ), $name ), $link );
			} elseif ( 'paused' === $latest['status'] ) {
				/* translators: %s: campaign name. */
				$notes[] = array( sprintf( __( '“%s” is paused', 'stedica-crm' ), $name ), $link );
			} elseif ( 'sent' === $latest['status'] && (int) $latest['sent'] > 0 ) {
				/* translators: 1: campaign name, 2: share of recipients who clicked, such as "12%". */
				$notes[] = array( sprintf( __( 'Last campaign, “%1$s”: %2$s clicked a link', 'stedica-crm' ), $name, self::percent( (int) $latest['clicks'] / (int) $latest['sent'] ) ), $link );
			}
		}
		if ( $snap['carts'] > 0 ) {
			/* translators: %s: number of carts. */
			$notes[] = array( sprintf( _n( '%s cart abandoned in the last 7 days', '%s carts abandoned in the last 7 days', $snap['carts'], 'stedica-crm' ), number_format_i18n( $snap['carts'] ) ), $app( 'store' ) );
		}
		return $notes;
	}

	/**
	 * Email warnings and the latest campaign, from the app's own overview, for users who
	 * send email.
	 *
	 * @return array{warnings: list<array{code: string, message: string}>, latest: array<string, mixed>|null}|null
	 */
	private static function email(): ?array {
		if ( ! current_user_can( Capabilities::SEND_EMAIL ) ) {
			return null;
		}
		$data = (array) ( self::get( '/email/overview', array() )?->get_data() ?? array() );
		$list = array();
		foreach ( (array) ( $data['warnings'] ?? array() ) as $warning ) {
			$list[] = array(
				'code'    => (string) ( $warning['code'] ?? '' ),
				'message' => (string) ( $warning['message'] ?? '' ),
			);
		}
		return array(
			'warnings' => $list,
			'latest'   => is_array( $data['latest'] ?? null ) ? $data['latest'] : null,
		);
	}

	/**
	 * A share as a percentage in the user's language.
	 *
	 * @param float $ratio Share, 0 to 1.
	 */
	private static function percent( float $ratio ): string {
		if ( class_exists( NumberFormatter::class ) ) {
			$formatted = ( new NumberFormatter( get_user_locale(), NumberFormatter::PERCENT ) )->format( $ratio );
			if ( false !== $formatted ) {
				return $formatted;
			}
		}
		/* translators: %s: a number; the result is a percentage, such as "12%". */
		return sprintf( __( '%s%%', 'stedica-crm' ), number_format_i18n( $ratio * 100 ) );
	}

	/**
	 * Whether any of the CRM's daily jobs is overdue by hours: WP-Cron is not running.
	 */
	private static function jobs_late(): bool {
		foreach ( array( Jobs::NIGHTLY, Rfm::DAILY, Tracking::CRON, Audit::PURGE_HOOK ) as $hook ) {
			$next = wp_next_scheduled( $hook );
			if ( false !== $next && $next < time() - self::LATE ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Failed rows in one of the plugin's tables over the last 7 days.
	 *
	 * @param string $table  Table key.
	 * @param string $column Status column.
	 * @param string $value  Failed value.
	 * @param string $since  Date column.
	 */
	private static function failures( string $table, string $column, string $value, string $since ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count over the plugin's own table; the widget caches it.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %s AND %i >= %s', Schema::table( $table ), $column, $value, $since, gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $count;
	}

	/**
	 * A GET request to the CRM's REST API as the current user.
	 *
	 * @param string               $route  Route below the namespace.
	 * @param array<string, mixed> $params Query.
	 */
	private static function get( string $route, array $params ): ?WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/stedica-crm/v1' . $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		return $response->is_error() ? null : $response;
	}

	/**
	 * The total a collection response reports.
	 *
	 * @param WP_REST_Response|null $response Response.
	 */
	private static function total( ?WP_REST_Response $response ): int {
		return null === $response ? 0 : (int) ( $response->get_headers()['X-WP-Total'] ?? 0 );
	}

	/**
	 * An amount in the CRM's currency, in the user's language.
	 *
	 * @param float $value Amount.
	 */
	private static function money( float $value ): string {
		$currency = (string) Settings::get( 'currency' );
		if ( class_exists( NumberFormatter::class ) ) {
			$formatted = ( new NumberFormatter( get_user_locale(), NumberFormatter::CURRENCY ) )->formatCurrency( $value, $currency );
			if ( false !== $formatted ) {
				return $formatted;
			}
		}
		return number_format_i18n( $value, 2 ) . ' ' . $currency;
	}

	/**
	 * One figure, linking to where it comes from.
	 *
	 * @param string $url   Link.
	 * @param string $value Formatted value.
	 * @param string $label Label.
	 */
	private static function stat( string $url, string $value, string $label ): void {
		printf(
			'<a class="scrm-dash__stat" href="%1$s"><span class="scrm-dash__value">%2$s</span><span class="scrm-dash__label">%3$s</span></a>',
			esc_url( $url ),
			esc_html( $value ),
			esc_html( $label )
		);
	}

	/**
	 * One list line with an icon, linked when there is somewhere to go.
	 *
	 * @param string $kind alert, ok or note.
	 * @param string $icon Dashicon name.
	 * @param string $text Text.
	 * @param string $url  Link, or empty.
	 */
	private static function line( string $kind, string $icon, string $text, string $url = '' ): void {
		printf( '<li class="scrm-dash__%1$s"><span class="dashicons dashicons-%2$s" aria-hidden="true"></span>', esc_attr( $kind ), esc_attr( $icon ) );
		if ( '' !== $url ) {
			printf( '<a href="%1$s">%2$s</a></li>', esc_url( $url ), esc_html( $text ) );
		} else {
			printf( '<span>%s</span></li>', esc_html( $text ) );
		}
	}
}
