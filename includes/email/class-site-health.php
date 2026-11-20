<?php
/**
 * Email checks in Site Health.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Automation\Runner;
use Stedica\CRM\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds two tests to Tools > Site Health:
 *
 * - the sender: a postal address for the footer, and the DNS records Dns_Check looks at,
 *   which inbox providers require of bulk senders;
 * - the queue: a real cron while emails wait, because WP-Cron only runs when someone visits;
 * - since 1.18.0, automations: runs or the runner's tick more than 15 minutes late mean the
 *   background tasks depend on page views (a full-page cache makes those rare).
 */
final class Site_Health {

	/**
	 * Hooks the tests.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'tests' ) );
	}

	/**
	 * Adds the tests.
	 *
	 * @param array<string, array<string, mixed>> $tests Tests.
	 * @return array<string, array<string, mixed>>
	 */
	public static function tests( $tests ): array {
		$tests                                       = (array) $tests;
		$tests['direct']['stedica_crm_email_sender'] = array(
			'label' => __( 'Stedica CRM email sender', 'stedica-crm' ),
			'test'  => array( self::class, 'sender' ),
		);
		$tests['direct']['stedica_crm_email_queue']  = array(
			'label' => __( 'Stedica CRM email queue', 'stedica-crm' ),
			'test'  => array( self::class, 'queue' ),
		);
		$tests['direct']['stedica_crm_background']   = array(
			'label' => __( 'Stedica CRM background tasks', 'stedica-crm' ),
			'test'  => array( self::class, 'background' ),
		);
		return $tests;
	}

	/**
	 * The sender's address, footer and DNS records.
	 *
	 * @return array<string, mixed>
	 */
	public static function sender(): array {
		$sender   = Mailer::sender();
		$problems = array();
		if ( '' === trim( (string) Settings::get( 'email_postal_address' ) ) ) {
			$problems[] = __( 'Campaigns need a postal address in the footer. Add it in the CRM under Settings, Email.', 'stedica-crm' );
		}
		$check = Dns_Check::check( $sender['email'], Connections::provider_for( 'marketing' ) );
		if ( $check['shared'] ) {
			$problems[] = $check['note'];
		}
		foreach ( $check['records'] as $record ) {
			if ( 'ok' !== $record['status'] ) {
				$problems[] = $record['message'];
			}
		}
		$result = array(
			'label'       => __( 'The CRM’s email sender is set up', 'stedica-crm' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Stedica CRM', 'stedica-crm' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html(
				/* translators: %s: email address. */
				sprintf( __( 'Campaigns are sent from %s.', 'stedica-crm' ), $sender['email'] )
			) . '</p>',
			'actions'     => '',
			'test'        => 'stedica_crm_email_sender',
		);
		if ( $problems ) {
			$result['label']        = __( 'The CRM’s email sender needs attention', 'stedica-crm' );
			$result['status']       = 'recommended';
			$result['description'] .= '<ul>' . implode( '', array_map( static fn( $problem ) => '<li>' . esc_html( $problem ) . '</li>', $problems ) ) . '</ul>';
		}
		return $result;
	}

	/**
	 * Whether the queue can rely on WP-Cron.
	 *
	 * @return array<string, mixed>
	 */
	public static function queue(): array {
		$waiting = Queue::has_work();
		$next    = wp_next_scheduled( Queue::TICK );
		$late    = false !== $next && $next < time() - 30 * MINUTE_IN_SECONDS;
		$result  = array(
			'label'       => __( 'The CRM’s email queue is running', 'stedica-crm' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Stedica CRM', 'stedica-crm' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Campaigns and cart reminders are sent in the background every five minutes.', 'stedica-crm' ) . '</p>',
			'actions'     => '',
			'test'        => 'stedica_crm_email_queue',
		);
		if ( $late || ( $waiting && ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) ) ) {
			$result['label']        = __( 'Emails wait for visitors to the site', 'stedica-crm' );
			$result['status']       = $late ? 'critical' : 'recommended';
			$result['description'] .= '<p>' . esc_html__( 'WordPress runs scheduled tasks only when someone visits the site, so emails can wait on quiet sites. Ask your host to call wp-cron.php every five minutes from a real cron job.', 'stedica-crm' ) . '</p>';
		}
		return $result;
	}

	/**
	 * Whether automations move on time.
	 *
	 * @return array<string, mixed>
	 */
	public static function background(): array {
		$late_by = 15 * MINUTE_IN_SECONDS;
		$next    = wp_next_scheduled( Runner::TICK );
		$late    = ( false !== $next && $next < time() - $late_by ) || Runner::overdue( $late_by );
		$result  = array(
			'label'       => __( 'The CRM’s automations run on time', 'stedica-crm' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Stedica CRM', 'stedica-crm' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Automations move on in the background every five minutes, and right after a form submission.', 'stedica-crm' ) . '</p>',
			'actions'     => '',
			'test'        => 'stedica_crm_background',
		);
		if ( ! $late ) {
			return $result;
		}
		$line                   = '*/5 * * * * curl -s ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' > /dev/null';
		$real_cron              = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$result['label']        = $real_cron ? __( 'The server’s cron job is not running the CRM’s background tasks', 'stedica-crm' ) : __( 'Background tasks depend on page views', 'stedica-crm' );
		$result['status']       = $real_cron ? 'critical' : 'recommended';
		$result['description'] .= '<p>' . esc_html(
			$real_cron
				? __( 'WP-Cron is turned off on this site, but automations are more than 15 minutes late, so the cron job that replaces it is not calling wp-cron.php. Check it with your host.', 'stedica-crm' )
				: __( 'Automations are more than 15 minutes late. WordPress runs scheduled tasks only when someone visits the site, and a page cache makes those visits rare. Ask your host to call wp-cron.php every five minutes from a real cron job:', 'stedica-crm' )
		) . '</p><p><code>' . esc_html( $line ) . '</code></p>';
		return $result;
	}
}
