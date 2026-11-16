<?php
/**
 * The setup checklist: what to do after installing, worked out from the site itself.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Setup;

use Stedica\CRM\Admin\Admin_Menu;
use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Documents\Document_Settings;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Groups of steps, each ticked by what the site already has, or by hand where the site cannot
 * tell. Nothing here limits anything: a step skipped, or a list hidden, changes no feature.
 * An extension adds its own group through `stedica_crm_setup_groups`.
 */
final class Setup {

	public const OPTION = 'stedica_crm_setup';

	/**
	 * This plugin's group.
	 */
	public const CRM = 'crm';

	public const DONE    = 'done';
	public const SKIPPED = 'skipped';

	/**
	 * Registers the notice on the Plugins page.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_stedica_crm_setup_seen', array( self::class, 'dismiss_notice' ) );
	}

	/**
	 * What people have said so far.
	 *
	 * @return array{marks: array<string, string>, hidden: list<string>, seen: list<string>}
	 */
	public static function state(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'marks'  => is_array( $saved['marks'] ?? null ) ? $saved['marks'] : array(),
			'hidden' => is_array( $saved['hidden'] ?? null ) ? array_values( $saved['hidden'] ) : array(),
			'seen'   => is_array( $saved['seen'] ?? null ) ? array_values( $saved['seen'] ) : array(),
		);
	}

	/**
	 * Saves the state. It is read only on the checklist and on Today, so it never autoloads.
	 *
	 * @param array{marks: array<string, string>, hidden: list<string>, seen: list<string>} $state State.
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * A site that already holds contacts when this arrives did its setup long ago, so the list
	 * stays out of its way. It can still be opened from Settings.
	 */
	public static function hide_for_existing_sites(): void {
		if ( ! self::has_rows( 'contacts' ) ) {
			return;
		}
		$state             = self::state();
		$state['hidden'][] = self::CRM;
		$state['seen'][]   = self::CRM;
		$state['hidden']   = array_values( array_unique( $state['hidden'] ) );
		$state['seen']     = array_values( array_unique( $state['seen'] ) );
		self::save( $state );
	}

	/**
	 * Every group with its steps and where each stands.
	 *
	 * @return list<array{id: string, title: string, intro: string, notice: string, hidden: bool, seen: bool, total: int, finished: int, pending: int, steps: list<array<string, mixed>>}>
	 */
	public static function groups(): array {
		/**
		 * The groups on the setup checklist. A group is
		 * { id, title, intro, notice?, steps: [ step ] }, and a step is { id, title, text, done,
		 * optional?, route?, url?, action?, form? }. `done` is whether the site already shows the
		 * step is finished: pass false when only a person can tell, and they tick it themselves.
		 * `route` opens an app page, `url` any other page in this site's admin. Bad entries are
		 * dropped, so an extension's mistake never breaks the list.
		 *
		 * @param array<int, array<string, mixed>> $groups Groups.
		 */
		$groups = apply_filters( 'stedica_crm_setup_groups', array( self::crm_group() ) );
		$state  = self::state();
		$out    = array();
		$ids    = array();
		foreach ( (array) $groups as $group ) {
			$clean = self::clean_group( $group, $state );
			if ( null !== $clean && ! in_array( $clean['id'], $ids, true ) ) {
				$ids[] = $clean['id'];
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Marks a step done or skipped, or clears the mark.
	 *
	 * @param string $step Step id, which must be on the list.
	 * @param string $mark DONE, SKIPPED or '' to clear it.
	 * @return bool False when no step has that id.
	 */
	public static function mark( string $step, string $mark ): bool {
		foreach ( self::groups() as $group ) {
			foreach ( $group['steps'] as $known ) {
				if ( $known['id'] === $step ) {
					$state = self::state();
					unset( $state['marks'][ $step ] );
					if ( '' !== $mark ) {
						$state['marks'][ $step ] = $mark;
					}
					self::save( $state );
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Hides or shows a group's list on Today.
	 *
	 * @param string $group  Group id, which must be on the list.
	 * @param bool   $hidden Whether to hide it.
	 * @return bool False when no group has that id.
	 */
	public static function hide( string $group, bool $hidden ): bool {
		if ( ! in_array( $group, array_column( self::groups(), 'id' ), true ) ) {
			return false;
		}
		$state           = self::state();
		$state['hidden'] = array_values( array_diff( $state['hidden'], array( $group ) ) );
		if ( $hidden ) {
			$state['hidden'][] = $group;
		}
		self::save( $state );
		return true;
	}

	/**
	 * Notes that someone has seen these groups, which ends their notice on the Plugins page.
	 *
	 * @param list<string> $groups Group ids.
	 */
	public static function see( array $groups ): void {
		$state = self::state();
		$seen  = array_values( array_unique( array_merge( $state['seen'], $groups ) ) );
		if ( $seen !== $state['seen'] ) {
			$state['seen'] = $seen;
			self::save( $state );
		}
	}

	/**
	 * After installing, one line on the Plugins page says where to start. Only there, and never
	 * a redirect: the rest of wp-admin stays as it was.
	 */
	public static function notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'plugins' !== $screen->id ) {
			return;
		}
		foreach ( self::groups() as $group ) {
			if ( $group['seen'] || $group['hidden'] || 0 === $group['pending'] || '' === $group['notice'] ) {
				continue;
			}
			$start   = admin_url( 'admin.php?page=' . Admin_Menu::SLUG ) . '#/setup';
			$dismiss = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'stedica_crm_setup_seen',
						'group'  => $group['id'],
					),
					admin_url( 'admin-post.php' )
				),
				'stedica_crm_setup_seen'
			);
			printf(
				'<div class="notice notice-info"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a class="button-link" href="%4$s">%5$s</a></p></div>',
				esc_html( $group['notice'] ),
				esc_url( $start ),
				esc_html__( 'Start setup', 'stedica-crm' ),
				esc_url( $dismiss ),
				esc_html__( 'Not now', 'stedica-crm' )
			);
		}
	}

	/**
	 * "Not now" on the notice.
	 */
	public static function dismiss_notice(): void {
		check_admin_referer( 'stedica_crm_setup_seen' );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'stedica-crm' ), '', array( 'response' => 403 ) );
		}
		self::see( array( sanitize_key( wp_unslash( $_GET['group'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'plugins.php' ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- As WordPress's own handlers do.
		exit;
	}

	/**
	 * The free plugin's own steps, in the order that gets someone working soonest.
	 *
	 * @return array<string, mixed> Group.
	 */
	private static function crm_group(): array {
		$settings = Settings::all();
		$business = Document_Settings::all();
		$steps    = array(
			array(
				'id'    => 'business',
				'title' => __( 'Add your business details', 'stedica-crm' ),
				'text'  => __( 'Your name, address and currency appear on emails, quotes and invoices. Marketing email cannot go out without a postal address.', 'stedica-crm' ),
				'done'  => '' !== trim( (string) $business['business_address'] ),
				'form'  => 'business',
			),
			array(
				'id'     => 'email',
				'title'  => __( 'Choose who your email comes from', 'stedica-crm' ),
				'text'   => __( 'Set the sender name and address people will see. Your site’s own mail works to begin with; connect an email service when you send to many people.', 'stedica-crm' ),
				'done'   => '' !== trim( (string) $settings['email_from_email'] ),
				'route'  => '/settings/email',
				'action' => __( 'Open email settings', 'stedica-crm' ),
			),
			array(
				'id'     => 'contacts',
				'title'  => __( 'Bring in your contacts', 'stedica-crm' ),
				'text'   => __( 'Import a CSV file or move from another CRM. You can also add people one at a time from the Contacts page.', 'stedica-crm' ),
				'done'   => self::has_rows( 'contacts' ),
				'route'  => '/import',
				'action' => __( 'Import contacts', 'stedica-crm' ),
			),
			array(
				'id'     => 'pipeline',
				'title'  => __( 'Check your sales stages', 'stedica-crm' ),
				'text'   => __( 'You start with one sales pipeline. Rename its stages to match how you sell, or add another pipeline.', 'stedica-crm' ),
				'done'   => false,
				'route'  => '/settings/pipelines',
				'action' => __( 'Open pipelines', 'stedica-crm' ),
			),
			array(
				'id'     => 'privacy',
				'title'  => __( 'Decide on website tracking', 'stedica-crm' ),
				'text'   => __( 'Tracking shows which pages your contacts visit, and it is off until you turn it on. Choose what suits the rules where your visitors live.', 'stedica-crm' ),
				'done'   => (bool) $settings['tracking_enabled'],
				'route'  => '/settings/tracking',
				'action' => __( 'Open tracking and privacy', 'stedica-crm' ),
			),
			array(
				'id'       => 'form',
				'optional' => true,
				'title'    => __( 'Add a form to your website', 'stedica-crm' ),
				'text'     => __( 'New people land in the CRM by themselves, with their consent on record.', 'stedica-crm' ),
				'done'     => self::has_rows( 'forms' ),
				'route'    => '/forms',
				'action'   => __( 'Open forms', 'stedica-crm' ),
			),
		);
		if ( Woo::active() ) {
			$steps[] = array(
				'id'       => 'store',
				'optional' => true,
				'title'    => __( 'Connect your WooCommerce store', 'stedica-crm' ),
				'text'     => __( 'See each customer’s orders on their contact, and bring in the customers you already have.', 'stedica-crm' ),
				'done'     => (bool) $settings['woo_sync'],
				'route'    => '/store',
				'action'   => __( 'Open store', 'stedica-crm' ),
			);
		}
		return array(
			'id'     => self::CRM,
			'title'  => __( 'Set up Stedica CRM', 'stedica-crm' ),
			'intro'  => __( 'A few steps get you working. Steps tick themselves as you finish them, you can do them in any order, and you can skip whatever you do not need.', 'stedica-crm' ),
			'notice' => __( 'Stedica CRM is active. A short checklist helps you set it up.', 'stedica-crm' ),
			'steps'  => array_merge(
				$steps,
				array(
					array(
						'id'       => 'scoring',
						'optional' => true,
						'title'    => __( 'Review lead scoring', 'stedica-crm' ),
						'text'     => __( 'Two starter models are already scoring your contacts. Adjust what counts so the best leads rise to the top.', 'stedica-crm' ),
						'done'     => false,
						'route'    => '/scoring',
						'action'   => __( 'Open scoring', 'stedica-crm' ),
					),
					array(
						'id'       => 'automation',
						'optional' => true,
						'title'    => __( 'Turn on your first automation', 'stedica-crm' ),
						'text'     => __( 'Start from a ready-made recipe, such as a welcome email for new contacts.', 'stedica-crm' ),
						'done'     => self::has_rows( 'automations', 'active' ),
						'route'    => '/automations',
						'action'   => __( 'Open automations', 'stedica-crm' ),
					),
					array(
						'id'       => 'documents',
						'optional' => true,
						'title'    => __( 'Prepare quotes and invoices', 'stedica-crm' ),
						'text'     => __( 'Add your logo, tax rates and payment instructions before you send your first one.', 'stedica-crm' ),
						'done'     => false,
						'route'    => '/settings/documents',
						'action'   => __( 'Open quotes and invoices settings', 'stedica-crm' ),
					),
					array(
						'id'       => 'team',
						'optional' => true,
						'title'    => __( 'Invite your team', 'stedica-crm' ),
						'text'     => __( 'Add each person as a WordPress user with a CRM role: CRM Admin, CRM Manager, CRM Sales or CRM Viewer.', 'stedica-crm' ),
						'done'     => self::has_team(),
						'url'      => admin_url( 'user-new.php' ),
						'action'   => __( 'Add a user', 'stedica-crm' ),
					),
					array(
						'id'       => 'app',
						'optional' => true,
						'title'    => __( 'Install the app on your phone', 'stedica-crm' ),
						'text'     => __( 'Open the app’s address on your phone and add it to your home screen. It keeps working when you lose your connection.', 'stedica-crm' ),
						'done'     => false,
						'url'      => \Stedica\CRM\App\App_Shell::url(),
						'action'   => __( 'Open the app', 'stedica-crm' ),
					),
				)
			),
		);
	}

	/**
	 * Checks a group from the filter and adds where it stands.
	 *
	 * @param mixed                                                                         $group Group.
	 * @param array{marks: array<string, string>, hidden: list<string>, seen: list<string>} $state State.
	 * @return array{id: string, title: string, intro: string, notice: string, hidden: bool, seen: bool, total: int, finished: int, pending: int, steps: list<array<string, mixed>>}|null
	 */
	private static function clean_group( $group, array $state ): ?array {
		if ( ! is_array( $group ) || ! is_string( $group['id'] ?? null ) || '' === $group['id'] || ! is_array( $group['steps'] ?? null ) ) {
			return null;
		}
		$steps = array();
		foreach ( $group['steps'] as $step ) {
			$clean = self::clean_step( $step, $state['marks'] );
			if ( null !== $clean ) {
				$steps[] = $clean;
			}
		}
		if ( ! $steps ) {
			return null;
		}
		$required = array_filter( $steps, static fn( array $step ): bool => ! $step['optional'] );
		$open     = array_filter( $required, static fn( array $step ): bool => ! $step['done'] && ! $step['skipped'] );
		$finished = array_filter( $steps, static fn( array $step ): bool => $step['done'] );
		return array(
			'id'       => $group['id'],
			'title'    => (string) ( $group['title'] ?? '' ),
			'intro'    => (string) ( $group['intro'] ?? '' ),
			'notice'   => (string) ( $group['notice'] ?? '' ),
			'hidden'   => in_array( $group['id'], $state['hidden'], true ),
			'seen'     => in_array( $group['id'], $state['seen'], true ),
			'total'    => count( $steps ),
			'finished' => count( $finished ),
			'pending'  => count( $open ),
			'steps'    => $steps,
		);
	}

	/**
	 * Checks a step from the filter and applies what someone marked. A step the site knows is
	 * finished stays ticked, whatever was marked on it earlier.
	 *
	 * @param mixed                 $step  Step.
	 * @param array<string, string> $marks Marks.
	 * @return array<string, mixed>|null
	 */
	private static function clean_step( $step, array $marks ): ?array {
		if ( ! is_array( $step ) || ! is_string( $step['id'] ?? null ) || '' === $step['id'] || '' === (string) ( $step['title'] ?? '' ) ) {
			return null;
		}
		$route = (string) ( $step['route'] ?? '' );
		if ( '' !== $route && '/' !== $route[0] ) {
			return null;
		}
		$found = ! empty( $step['done'] );
		$mark  = $marks[ $step['id'] ] ?? '';
		return array(
			'id'       => $step['id'],
			'title'    => (string) $step['title'],
			'text'     => (string) ( $step['text'] ?? '' ),
			'optional' => ! empty( $step['optional'] ),
			'route'    => $route,
			'url'      => esc_url_raw( (string) ( $step['url'] ?? '' ), array( 'http', 'https' ) ),
			'action'   => (string) ( $step['action'] ?? '' ),
			'form'     => (string) ( $step['form'] ?? '' ),
			'found'    => $found,
			'done'     => $found || self::DONE === $mark,
			'skipped'  => ! $found && self::SKIPPED === $mark,
		);
	}

	/**
	 * Whether a CRM table has a row, without counting them.
	 *
	 * @param string $table  Schema key.
	 * @param string $status Only rows with this status, or '' for any.
	 */
	private static function has_rows( string $table, string $status = '' ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A one-row check of the plugin's own table.
		if ( '' === $status ) {
			return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Schema::table( $table ) ) );
		}
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE status = %s LIMIT 1', Schema::table( $table ), $status ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether anyone holds a CRM role.
	 */
	private static function has_team(): bool {
		return array() !== get_users(
			array(
				'role__in' => array_keys( Roles::ROLES ),
				'number'   => 1,
				'fields'   => 'ID',
			)
		);
	}
}
