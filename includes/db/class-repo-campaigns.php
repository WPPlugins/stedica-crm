<?php
/**
 * Email campaigns and the cart recovery series.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Email\Audience;
use Stedica\CRM\Email\Renderer;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A campaign is written once and sent to an audience; a recovery email (type `recovery`) is
 * one step of the abandoned-cart series and goes to each cart in turn.
 *
 * Status moves draft → scheduled → preparing → sending → sent, with paused and cancelled on
 * the side. Only `transition()` changes it, from a state it expects, so two clicks cannot
 * start a campaign twice. Content can change while a campaign is a draft, scheduled or
 * paused; the audience only before it starts.
 */
final class Repo_Campaigns extends Repository {

	public const TYPES = array( 'campaign', 'recovery', 'automation' );

	public const STATUSES = array( 'draft', 'scheduled', 'preparing', 'sending', 'paused', 'sent', 'cancelled' );

	private const COUNTERS = array( 'recipients', 'sent', 'failed', 'skipped', 'opens', 'clicks', 'unsubscribes', 'bounces', 'complaints' );

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'campaigns';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'campaign';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'         => '%s',
			'type'         => '%s',
			'status'       => '%s',
			'subject'      => '%s',
			'subject_b'    => '%s',
			'preheader'    => '%s',
			'from_name'    => '%s',
			'from_email'   => '%s',
			'reply_to'     => '%s',
			'content'      => '%s',
			'design'       => '%s',
			'audience'     => '%s',
			'settings'     => '%s',
			'scheduled_at' => '%s',
			'owner_id'     => '%d',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'status', 'scheduled_at', 'started_at', 'finished_at', 'recipients', 'sent', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'type', 'status' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name', 'subject' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'prepared_to' ), self::COUNTERS );
	}

	/**
	 * Decodes design, audience and settings.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record = parent::hydrate( $row );
		if ( array_key_exists( 'design', $record ) ) {
			$design           = json_decode( (string) $record['design'], true );
			$record['design'] = Renderer::design( is_array( $design ) ? $design : array() );
		}
		if ( array_key_exists( 'audience', $record ) ) {
			$record['audience'] = Audience::clean( json_decode( (string) $record['audience'], true ) );
		}
		if ( array_key_exists( 'settings', $record ) ) {
			$settings           = json_decode( (string) $record['settings'], true );
			$record['settings'] = self::settings( is_array( $settings ) ? $settings : array() );
		}
		$record['content'] = (string) ( $record['content'] ?? '' );
		return $record;
	}

	/**
	 * Settings with every key present: the recovery step, its delay and whether it is on, and
	 * for an automation's email, the automation it belongs to.
	 *
	 * @param array<string, mixed> $settings Saved settings.
	 * @return array{step: int, delay_hours: int, enabled: bool, automation_id: int}
	 */
	public static function settings( array $settings ): array {
		return array(
			'step'          => max( 0, min( 3, (int) ( $settings['step'] ?? 0 ) ) ),
			'delay_hours'   => max( 1, min( 336, (int) ( $settings['delay_hours'] ?? 1 ) ) ),
			'enabled'       => ! empty( $settings['enabled'] ),
			'automation_id' => max( 0, (int) ( $settings['automation_id'] ?? 0 ) ),
		);
	}

	/**
	 * Validates and normalises a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current campaign, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		unset( $scope );
		$out    = array();
		$status = (string) ( $existing['status'] ?? 'draft' );
		$type   = (string) ( $existing['type'] ?? ( $data['type'] ?? 'campaign' ) );
		if ( null === $existing ) {
			if ( ! in_array( $type, self::TYPES, true ) ) {
				return self::invalid( 'stedica_crm_campaign_type', __( 'Choose a campaign type from the list.', 'stedica-crm' ) );
			}
			$out['type']   = $type;
			$out['status'] = 'draft';
		}
		$locked = ! in_array( $status, array( 'draft', 'scheduled', 'paused' ), true );
		foreach ( array_keys( $data ) as $key ) {
			if ( $locked && 'name' !== $key && 'owner_id' !== $key && array_key_exists( $key, self::columns() ) ) {
				return new WP_Error( 'stedica_crm_campaign_locked', __( 'A campaign that is sending or has been sent cannot be changed. Duplicate it to send a new version.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
		}
		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return self::invalid( 'stedica_crm_campaign_name', __( 'A campaign needs a name.', 'stedica-crm' ) );
			}
			$out['name'] = $name;
		}
		foreach ( array( 'subject', 'subject_b', 'preheader', 'from_name' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$out[ $key ] = mb_substr( sanitize_text_field( (string) $data[ $key ] ), 0, 'from_name' === $key ? 190 : 255 );
			}
		}
		foreach ( array( 'from_email', 'reply_to' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$email = strtolower( trim( (string) $data[ $key ] ) );
				if ( '' !== $email && ! is_email( $email ) ) {
					return self::invalid( 'stedica_crm_invalid_email', __( 'Enter a valid email address.', 'stedica-crm' ) );
				}
				$out[ $key ] = $email;
			}
		}
		if ( array_key_exists( 'content', $data ) ) {
			$content = (string) $data['content'];
			if ( strlen( $content ) > 500000 ) {
				return self::invalid( 'stedica_crm_campaign_content', __( 'The email is too long.', 'stedica-crm' ) );
			}
			$out['content'] = wp_kses_post( $content );
		}
		if ( array_key_exists( 'design', $data ) ) {
			$out['design'] = (string) wp_json_encode( Renderer::design( (array) $data['design'] ) );
		}
		if ( array_key_exists( 'audience', $data ) ) {
			if ( ! in_array( $status, array( 'draft', 'scheduled' ), true ) ) {
				return new WP_Error( 'stedica_crm_campaign_locked', __( 'The audience cannot change once sending has started.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			$audience = Audience::clean( $data['audience'] );
			$valid    = Audience::validate( $audience );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$out['audience'] = (string) wp_json_encode( $audience );
		}
		if ( array_key_exists( 'settings', $data ) || ( null === $existing && 'automation' === $type ) ) {
			$settings = self::settings( array_merge( (array) ( $existing['settings'] ?? array() ), (array) ( $data['settings'] ?? array() ) ) );
			if ( 'recovery' !== $type ) {
				$settings['step'] = 0;
			} elseif ( null !== $existing ) {
				$settings['step'] = (int) $existing['settings']['step'];
			}
			// The automation an email belongs to is set when it is made and never changes.
			$settings['automation_id'] = 'automation' !== $type ? 0 : (int) ( null === $existing ? $settings['automation_id'] : $existing['settings']['automation_id'] );
			if ( 'automation' === $type && null === $existing && '' === Repo_Automations::status( $settings['automation_id'] ) ) {
				return self::invalid( 'stedica_crm_campaign_type', __( 'This email must belong to an automation.', 'stedica-crm' ) );
			}
			$out['settings'] = (string) wp_json_encode( $settings );
		}
		if ( array_key_exists( 'owner_id', $data ) ) {
			$out['owner_id'] = empty( $data['owner_id'] ) ? null : (int) $data['owner_id'];
		}
		return $out;
	}

	/**
	 * Changes the status if it is still one of the expected ones. Returns false when another
	 * request changed it first.
	 *
	 * @param int                  $id    Campaign.
	 * @param list<string>         $from  Statuses it may be in.
	 * @param string               $to    New status.
	 * @param array<string, mixed> $extra Other columns to set: scheduled_at, started_at, finished_at, prepared_to, recipients.
	 */
	public static function transition( int $id, array $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$set    = array( 'status = %s', 'updated_at = %s' );
		$params = array( self::table(), $to, current_time( 'mysql', true ) );
		foreach ( array( 'scheduled_at', 'started_at', 'finished_at', 'prepared_to', 'recipients' ) as $key ) {
			if ( array_key_exists( $key, $extra ) ) {
				if ( null === $extra[ $key ] ) {
					$set[] = $key . ' = NULL';
				} else {
					$set[]    = $key . ( in_array( $key, array( 'prepared_to', 'recipients' ), true ) ? ' = %d' : ' = %s' );
					$params[] = $extra[ $key ];
				}
			}
		}
		$params[] = $id;
		$in       = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$params   = array_merge( $params, $from );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are a fixed list; every value is a placeholder. Compare-and-swap on the status.
		$changed = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $set ) . " WHERE id = %d AND status IN ({$in})", $params ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		wp_cache_set_last_changed( self::cache_group() );
		if ( $changed > 0 ) {
			Audit::record( 'updated', 'campaign', $id, array( 'status' => $to ) );

			/**
			 * Fires after a campaign changes status.
			 *
			 * @param int    $id Campaign.
			 * @param string $to New status.
			 */
			do_action( 'stedica_crm_campaign_status', $id, $to );
		}
		return $changed > 0;
	}

	/**
	 * Adds to a campaign's counters (they only grow) without changing its version, so an
	 * editor open during sending does not get a conflict.
	 *
	 * @param int               $id     Campaign.
	 * @param array<string,int> $counts Counter => amount.
	 */
	public static function bump( int $id, array $counts ): void {
		global $wpdb;
		$set    = array();
		$params = array( self::table() );
		foreach ( $counts as $column => $amount ) {
			if ( in_array( $column, self::COUNTERS, true ) && $amount > 0 ) {
				$set[]    = $column . ' = ' . $column . ' + %d';
				$params[] = $amount;
			}
		}
		if ( ! $set || $id <= 0 ) {
			return;
		}
		$params[] = $id;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names come from COUNTERS; amounts are placeholders.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE id = %d', $params ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Campaigns in a status, for the queue.
	 *
	 * @param string $status A status.
	 * @param int    $limit  Rows.
	 * @return list<array<string, mixed>>
	 */
	public static function in_status( string $status, int $limit = 20 ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue reads status live.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE type = 'campaign' AND status = %s ORDER BY id ASC LIMIT %d", self::table(), $status, $limit ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * Scheduled campaigns that are due.
	 *
	 * @return list<int>
	 */
	public static function due(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue reads status live.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE type = 'campaign' AND status = 'scheduled' AND scheduled_at <= %s ORDER BY scheduled_at ASC LIMIT 20", self::table(), current_time( 'mysql', true ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The current status, read past the cache.
	 *
	 * @param int $id Campaign.
	 */
	public static function live_status( int $id ): string {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checked before each send so a pause takes effect at once.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', self::table(), $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The recovery series, in step order.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function recovery(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Three rows, read by the queue.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE type = 'recovery' ORDER BY id ASC", self::table() ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$series = array_map( array( self::class, 'hydrate' ), (array) $rows );
		usort( $series, static fn( $a, $b ) => $a['settings']['step'] <=> $b['settings']['step'] );
		return $series;
	}

	/**
	 * An automation's emails.
	 *
	 * @param int $automation_id Automation.
	 * @return list<int>
	 */
	public static function for_automation( int $automation_id ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A few rows, read live.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, settings FROM %i WHERE type = 'automation'", self::table() ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = array();
		foreach ( (array) $rows as $row ) {
			$settings = json_decode( (string) $row['settings'], true );
			if ( is_array( $settings ) && (int) ( $settings['automation_id'] ?? 0 ) === $automation_id ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	/**
	 * A campaign that is preparing or sending cannot be deleted, nor can a recovery email.
	 *
	 * @param int   $id    Campaign.
	 * @param Scope $scope The deleter's scope.
	 * @return true|WP_Error
	 */
	public static function delete( int $id, Scope $scope ) {
		$existing = self::find( $id, $scope );
		if ( null !== $existing ) {
			if ( 'recovery' === $existing['type'] ) {
				return new WP_Error( 'stedica_crm_campaign_locked', __( 'Recovery emails cannot be deleted. Turn this one off instead.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			if ( 'automation' === $existing['type'] && '' !== Repo_Automations::status( (int) $existing['settings']['automation_id'] ) ) {
				return new WP_Error( 'stedica_crm_campaign_locked', __( 'This email belongs to an automation. Remove its step from the automation instead.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			if ( in_array( $existing['status'], array( 'preparing', 'sending' ), true ) ) {
				return new WP_Error( 'stedica_crm_campaign_locked', __( 'Pause or cancel the campaign before deleting it.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
		}
		return parent::delete( $id, $scope );
	}

	/**
	 * Queued messages of a deleted campaign never go.
	 *
	 * @param int $id Campaign.
	 */
	protected static function after_delete( int $id ): void {
		Sends::skip_queued( 'campaign_id', $id, 'cancelled' );
	}

	/**
	 * A 400 error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	private static function invalid( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
