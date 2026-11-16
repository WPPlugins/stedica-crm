<?php
/**
 * Records CRM events on timelines.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Core\Pipelines;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to repository events and writes them to the affected record's timeline, so the
 * contact page shows when the stage changed, who added a tag or when a task was done.
 * Names (of tags, lists, tasks) are copied at the time, so the history reads correctly
 * after a rename.
 */
final class Timeline {

	/**
	 * Where new contacts come from in this request (manual, import). Set by importers.
	 *
	 * @var string
	 */
	private static string $source = 'manual';

	/**
	 * Hooks the listeners.
	 */
	public static function register(): void {
		add_action( 'stedica_crm_contact_created', array( self::class, 'contact_created' ) );
		add_action( 'stedica_crm_contact_updated', array( self::class, 'contact_updated' ), 10, 3 );
		add_action( 'stedica_crm_tag_added', array( self::class, 'tag_added' ), 10, 2 );
		add_action( 'stedica_crm_tag_removed', array( self::class, 'tag_removed' ), 10, 2 );
		add_action( 'stedica_crm_list_subscribed', array( self::class, 'list_subscribed' ), 10, 2 );
		add_action( 'stedica_crm_list_unsubscribed', array( self::class, 'list_unsubscribed' ), 10, 2 );
		add_action( 'stedica_crm_list_removed', array( self::class, 'list_removed' ), 10, 2 );
		add_action( 'stedica_crm_task_updated', array( self::class, 'task_updated' ), 10, 2 );
		add_action( 'stedica_crm_deal_created', array( self::class, 'deal_created' ) );
		add_action( 'stedica_crm_deal_updated', array( self::class, 'deal_updated' ), 10, 3 );
	}

	/**
	 * Sets the source recorded on contacts created in this request.
	 *
	 * @param string $source manual or import.
	 */
	public static function set_source( string $source ): void {
		self::$source = $source;
	}

	/**
	 * The current source, to restore after a temporary change.
	 */
	public static function source(): string {
		return self::$source;
	}

	/**
	 * A contact was created.
	 *
	 * @param array<string, mixed>|null $record Contact.
	 */
	public static function contact_created( $record ): void {
		if ( is_array( $record ) ) {
			Repo_Activities::add( 'contact', (int) $record['id'], 'created', array( 'meta' => array( 'source' => self::$source ) ) );
		}
	}

	/**
	 * Stage and owner changes.
	 *
	 * @param array<string, mixed>|null $current  Contact after.
	 * @param list<string>              $fields   Changed fields.
	 * @param array<string, mixed>      $existing Contact before.
	 */
	public static function contact_updated( $current, $fields, $existing ): void {
		if ( ! is_array( $current ) ) {
			return;
		}
		foreach ( array(
			'lifecycle_stage' => 'stage_changed',
			'owner_id'        => 'owner_changed',
		) as $field => $type ) {
			if ( in_array( $field, (array) $fields, true ) ) {
				$meta = array(
					'from' => $existing[ $field ] ?? null,
					'to'   => $current[ $field ] ?? null,
				);
				$data = array( 'meta' => $meta );
				// A move made by scoring or the store is the system's, not the person's in the request.
				if ( in_array( self::$source, array( 'scoring', 'woocommerce', 'automation', 'webhook' ), true ) ) {
					$data = array(
						'meta'    => $meta + array( 'by' => self::$source ),
						'user_id' => null,
					);
				}
				Repo_Activities::add( 'contact', (int) $current['id'], $type, $data );
			}
		}
	}

	/**
	 * Tag added to contacts.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $tag_id      Tag.
	 */
	public static function tag_added( $contact_ids, $tag_id ): void {
		self::for_each( $contact_ids, 'tag_added', array( 'tag_id' => (int) $tag_id ), Repo_Tags::name( (int) $tag_id ) );
	}

	/**
	 * Tag removed from contacts.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $tag_id      Tag.
	 */
	public static function tag_removed( $contact_ids, $tag_id ): void {
		self::for_each( $contact_ids, 'tag_removed', array( 'tag_id' => (int) $tag_id ), Repo_Tags::name( (int) $tag_id ) );
	}

	/**
	 * Contacts subscribed to a list.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $list_id     List.
	 */
	public static function list_subscribed( $contact_ids, $list_id ): void {
		self::for_each( $contact_ids, 'list_subscribed', array( 'list_id' => (int) $list_id ), Repo_Lists::name( (int) $list_id ) );
	}

	/**
	 * Contacts unsubscribed from a list.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $list_id     List.
	 */
	public static function list_unsubscribed( $contact_ids, $list_id ): void {
		self::for_each( $contact_ids, 'list_unsubscribed', array( 'list_id' => (int) $list_id ), Repo_Lists::name( (int) $list_id ) );
	}

	/**
	 * Contacts taken off a list.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $list_id     List.
	 */
	public static function list_removed( $contact_ids, $list_id ): void {
		self::for_each( $contact_ids, 'list_removed', array( 'list_id' => (int) $list_id ), Repo_Lists::name( (int) $list_id ) );
	}

	/**
	 * A task was completed or reopened.
	 *
	 * @param array<string, mixed>|null $current Task after.
	 * @param list<string>              $fields  Changed fields.
	 */
	public static function task_updated( $current, $fields ): void {
		if ( ! is_array( $current ) || ! in_array( 'status', (array) $fields, true ) || 'done' !== $current['status'] ) {
			return;
		}
		$data = array(
			'subject' => (string) $current['title'],
			'meta'    => array( 'task_id' => (int) $current['id'] ),
		);
		if ( ! empty( $current['contact_id'] ) ) {
			Repo_Activities::add( 'contact', (int) $current['contact_id'], 'task_completed', $data );
		}
		if ( ! empty( $current['company_id'] ) ) {
			Repo_Activities::add( 'company', (int) $current['company_id'], 'task_completed', $data );
		}
		if ( ! empty( $current['deal_id'] ) ) {
			Repo_Activities::add( 'deal', (int) $current['deal_id'], 'task_completed', $data );
		}
	}

	/**
	 * A deal was created.
	 *
	 * @param array<string, mixed>|null $record Deal.
	 */
	public static function deal_created( $record ): void {
		if ( is_array( $record ) ) {
			Repo_Activities::add( 'deal', (int) $record['id'], 'created', array( 'meta' => array( 'source' => self::$source ) ) );
		}
	}

	/**
	 * Stage, owner and outcome changes. Stage names are copied, so the history reads
	 * correctly after a stage is renamed or removed.
	 *
	 * @param array<string, mixed>|null $current  Deal after.
	 * @param list<string>              $fields   Changed fields.
	 * @param array<string, mixed>      $existing Deal before.
	 */
	public static function deal_updated( $current, $fields, $existing ): void {
		if ( ! is_array( $current ) ) {
			return;
		}
		$fields = (array) $fields;
		$id     = (int) $current['id'];
		if ( in_array( 'stage_id', $fields, true ) ) {
			$from = Pipelines::stage( (int) $existing['stage_id'] );
			$to   = Pipelines::stage( (int) $current['stage_id'] );
			Repo_Activities::add(
				'deal',
				$id,
				'stage_changed',
				array(
					'meta' => array(
						'from'      => (int) $existing['stage_id'],
						'to'        => (int) $current['stage_id'],
						'from_name' => $from['name'] ?? '',
						'to_name'   => $to['name'] ?? '',
					),
				)
			);
		}
		if ( in_array( 'owner_id', $fields, true ) ) {
			Repo_Activities::add(
				'deal',
				$id,
				'owner_changed',
				array(
					'meta' => array(
						'from' => $existing['owner_id'] ?? null,
						'to'   => $current['owner_id'] ?? null,
					),
				)
			);
		}
		if ( in_array( 'outcome', $fields, true ) ) {
			$types = array(
				'won'  => 'won',
				'lost' => 'lost',
				'open' => 'reopened',
			);
			Repo_Activities::add(
				'deal',
				$id,
				$types[ (string) $current['outcome'] ] ?? 'reopened',
				array(
					'subject' => 'lost' === $current['outcome'] ? (string) $current['lost_reason'] : '',
					'meta'    => array( 'value' => $current['value'] ),
				)
			);
		}
	}

	/**
	 * Writes the same event on several contacts.
	 *
	 * @param mixed                $contact_ids Contacts.
	 * @param string               $type        Activity type.
	 * @param array<string, mixed> $meta        Meta.
	 * @param string               $subject     Name copied at the time.
	 */
	private static function for_each( $contact_ids, string $type, array $meta, string $subject ): void {
		foreach ( (array) $contact_ids as $contact_id ) {
			Repo_Activities::add(
				'contact',
				(int) $contact_id,
				$type,
				array(
					'subject' => $subject,
					'meta'    => $meta,
				)
			);
		}
	}
}
