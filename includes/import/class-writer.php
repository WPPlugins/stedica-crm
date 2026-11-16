<?php
/**
 * Writes migrated records into the CRM.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

use Stedica\CRM\Core\Field_Types;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Suppressions;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The CSV importer's rules, for records from other systems:
 *
 * - People are matched by email address. "update" writes the values the source has (empty
 *   ones never erase) and adds tags, never removes them; "skip" leaves the contact as it is.
 *   A record without an email address is skipped: nothing could match it on a later run.
 * - A contact the importer may not see is never touched, not even its lists.
 * - Consent is never invented. A "subscribed" membership becomes a list membership only
 *   when the importer confirmed these people agreed, and the confirmation goes into the
 *   consent ledger with the source's name. Nobody who unsubscribed, withdrew email consent,
 *   objected or complained is ever subscribed.
 * - What people said no to always comes over, even when the contact is skipped: an
 *   unsubscribe becomes a list unsubscribe, an unsubscribe from everything an email-consent
 *   withdrawal (source "import"), and bounces and complaints become suppressions.
 * - Running an import again changes nothing: tags, lists and companies are matched by name,
 *   and notes carry a key from the source.
 */
final class Writer {

	/**
	 * Mapped targets, by source key (`core:first_name`, `field:city`).
	 *
	 * @var array<string, string>
	 */
	private array $mapping;

	/**
	 * Import options: dedupe, owner_id, lifecycle_stage, tag_ids, list_id, consent.
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Source key, for note keys.
	 *
	 * @var string
	 */
	private string $source;

	/**
	 * Source name, for the consent ledger and suppressions.
	 *
	 * @var string
	 */
	private string $label;

	/**
	 * Whether records may link site accounts.
	 *
	 * @var bool
	 */
	private bool $links;

	/**
	 * List ids by lowercased name.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $lists = null;

	/**
	 * Counts for the report.
	 *
	 * @var array<string, int>
	 */
	public array $stats;

	/**
	 * Stat names, all starting at zero.
	 */
	public const STATS = array( 'subscribed', 'not_confirmed', 'refused', 'unsubscribed', 'withdrawn', 'suppressed', 'notes', 'linked', 'no_email', 'values_skipped' );

	/**
	 * Constructor.
	 *
	 * @param Source               $source   Where the records come from.
	 * @param array<string, mixed> $settings The import's settings: mapping, options, stats.
	 */
	public function __construct( Source $source, array $settings ) {
		$this->source  = $source->key();
		$this->label   = $source->label();
		$this->links   = $source->links_accounts();
		$this->mapping = array_map( 'strval', (array) ( $settings['mapping'] ?? array() ) );
		$this->options = (array) ( $settings['options'] ?? array() );
		$this->stats   = array_merge( array_fill_keys( self::STATS, 0 ), array_map( 'intval', (array) ( $settings['stats'] ?? array() ) ) );
	}

	/**
	 * Writes one record.
	 *
	 * @param array<string, mixed> $record A record from Source::batch().
	 * @return array{0: string, 1: int|null}|WP_Error [created|updated|skipped, contact id].
	 */
	public function write( array $record ) {
		$email = strtolower( trim( (string) ( $record['email'] ?? '' ) ) );
		if ( '' === $email ) {
			++$this->stats['no_email'];
			return array( 'skipped', null );
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'stedica_crm_import_email', __( 'The email address is not valid.', 'stedica-crm' ) );
		}

		$data   = $this->core( $record );
		$fields = $this->fields( (array) ( $record['fields'] ?? array() ), $data );
		if ( isset( $data['company'] ) ) {
			$company = Importer::company_id( (string) $data['company'], $this->owner() );
			unset( $data['company'] );
			if ( null !== $company ) {
				$data['company_id'] = $company;
			}
		}
		$tag_ids = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $this->options['tag_ids'] ?? array() ) ), Repo_Tags::ensure( array_map( 'strval', (array) ( $record['tags'] ?? array() ) ) ) ) ) );
		if ( $fields ) {
			$data['fields'] = $fields;
		}

		$scope    = Scope::current();
		$existing = Repo_Contacts::id_by_email( $email );
		if ( null !== $existing ) {
			$current = Repo_Contacts::find( $existing, $scope );
			if ( null === $current ) {
				// Someone else's contact is never touched, and the record says no more than any
				// duplicate would.
				return new WP_Error( 'stedica_crm_import_hidden', __( 'Another contact already uses this email address.', 'stedica-crm' ) );
			}
			if ( 'skip' === ( $this->options['dedupe'] ?? 'update' ) ) {
				$this->statuses( $existing, $email, $record, false );
				return array( 'skipped', $existing );
			}
			if ( $tag_ids ) {
				$current_tags    = array_column( Repo_Tags::for_contacts( array( $existing ) )[ $existing ] ?? array(), 'id' );
				$data['tag_ids'] = array_values( array_unique( array_merge( array_map( 'intval', $current_tags ), $tag_ids ) ) );
			}
			$updated = Repo_Contacts::update( $existing, $data, (int) $current['version'], $scope );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$this->statuses( $existing, $email, $record, true );
			$this->notes( $existing, (array) ( $record['notes'] ?? array() ) );
			return array( 'updated', $existing );
		}

		$data += array(
			'email'           => $email,
			'owner_id'        => $this->owner(),
			'lifecycle_stage' => (string) ( $this->options['lifecycle_stage'] ?? '' ),
		);
		if ( '' === $data['lifecycle_stage'] ) {
			unset( $data['lifecycle_stage'] );
		}
		if ( $tag_ids ) {
			$data['tag_ids'] = $tag_ids;
		}
		$created = Repo_Contacts::create( $data, $scope );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$id = (int) $created['id'];
		if ( $this->links && ! empty( $record['wp_user_id'] ) && Repo_Contacts::link_account( (int) $record['wp_user_id'] ) ) {
			// Only a contact made from the account itself is linked: an account's address can be
			// changed to anyone's, so an existing contact is never linked from an email alone.
			++$this->stats['linked'];
		}
		$this->statuses( $id, $email, $record, true );
		$this->notes( $id, (array) ( $record['notes'] ?? array() ) );

		/**
		 * Fires after an import creates a contact.
		 *
		 * @param int $id The new contact's id.
		 */
		do_action( 'stedica_crm_contact_imported', $id );
		return array( 'created', $id );
	}

	/**
	 * Core values the mapping keeps: names, phone, job title, company name and stage.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, string>
	 */
	private function core( array $record ): array {
		$data = array();
		foreach ( Source::CORE as $key ) {
			if ( ( $this->mapping[ 'core:' . $key ] ?? 'skip' ) !== $key ) {
				continue;
			}
			$value = trim( (string) ( $record[ $key ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( 'lifecycle_stage' === $key ) {
				$stage = Importer::stage_key( $value );
				if ( null !== $stage ) {
					$data['lifecycle_stage'] = $stage;
				}
				continue;
			}
			$data[ $key ] = $value;
		}
		return $data;
	}

	/**
	 * Custom values converted for the CRM's fields. A value a field cannot hold (a choice it
	 * does not offer, a date it cannot read) is left out and counted, never fatal for the
	 * contact. Source fields mapped to phone, job title or company fill those when empty.
	 *
	 * @param array<string, mixed>  $values Values by source field key.
	 * @param array<string, string> $data   Core values, filled in place.
	 * @return array<string, mixed> Values by CRM field key.
	 */
	private function fields( array $values, array &$data ): array {
		$definitions = Repo_Fields::by_key( 'contact' );
		$out         = array();
		foreach ( $values as $key => $value ) {
			$target = $this->mapping[ 'field:' . $key ] ?? 'skip';
			if ( 'skip' === $target || null === $value || '' === $value || array() === $value ) {
				continue;
			}
			if ( in_array( $target, array( 'phone', 'job_title', 'company' ), true ) ) {
				if ( empty( $data[ $target ] ) && is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					$data[ $target ] = trim( (string) $value );
				}
				continue;
			}
			if ( ! str_starts_with( $target, 'cf:' ) || ! isset( $definitions[ substr( $target, 3 ) ] ) ) {
				continue;
			}
			$field     = $definitions[ substr( $target, 3 ) ];
			$converted = self::convert( $field, $value );
			$stored    = Field_Types::store( $field, $converted );
			if ( is_wp_error( $stored ) ) {
				++$this->stats['values_skipped'];
				continue;
			}
			if ( null !== $stored ) {
				$out[ $field['key'] ] = $converted;
			}
		}
		return $out;
	}

	/**
	 * A source value in the shape a CRM field takes: choice labels become values, dates
	 * become YYYY-MM-DD, lists become text where the field is text.
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @param mixed                $value Source value.
	 * @return mixed
	 */
	public static function convert( array $field, $value ) {
		$by_label = array();
		foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
			$by_label[ strtolower( (string) $option['label'] ) ] = (string) $option['value'];
			$by_label[ strtolower( (string) $option['value'] ) ] = (string) $option['value'];
		}
		$list = is_array( $value ) ? array_values( array_filter( array_map( static fn( $part ) => is_scalar( $part ) ? trim( (string) $part ) : '', $value ), static fn( string $part ): bool => '' !== $part ) ) : null;
		switch ( $field['type'] ) {
			case 'select':
				$choice = null === $list ? trim( (string) $value ) : (string) ( $list[0] ?? '' );
				return $by_label[ strtolower( $choice ) ] ?? $choice;
			case 'multiselect':
				$parts = $list ?? array_map( 'trim', (array) preg_split( '/\s*[,;|]\s*/', (string) $value ) );
				return array_values( array_filter( array_map( static fn( $part ) => $by_label[ strtolower( (string) $part ) ] ?? (string) $part, $parts ), static fn( string $part ): bool => '' !== $part ) );
			case 'checkbox':
				if ( is_bool( $value ) ) {
					return $value;
				}
				return null !== $list ? (bool) $list : in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'y', 'si', 'sí', 'true', 'on', 'x' ), true );
			case 'date':
				return self::date( null === $list ? (string) $value : (string) ( $list[0] ?? '' ) );
			default:
				return null === $list ? ( is_scalar( $value ) ? (string) $value : '' ) : implode( ', ', $list );
		}
	}

	/**
	 * YYYY-MM-DD from a date, a datetime or a Unix timestamp; the input when unreadable.
	 *
	 * @param string $value Date.
	 */
	private static function date( string $value ): string {
		$value = trim( $value );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) ) {
			return substr( $value, 0, 10 );
		}
		if ( 1 === preg_match( '/^\d{9,11}$/', $value ) ) {
			return gmdate( 'Y-m-d', (int) $value );
		}
		$time = strtotime( $value );
		return false === $time ? $value : gmdate( 'Y-m-d', $time );
	}

	/**
	 * Applies what the source says about email: refusals always, subscriptions only when
	 * confirmed and when nothing stands against them.
	 *
	 * @param int                  $contact_id Contact.
	 * @param string               $email      Address.
	 * @param array<string, mixed> $record     Record.
	 * @param bool                 $subscribe  Whether subscriptions may be added (false when skipping).
	 */
	private function statuses( int $contact_id, string $email, array $record, bool $subscribe ): void {
		$status      = (string) ( $record['status'] ?? '' );
		$suppression = array(
			'bounced'    => 'bounce',
			'complained' => 'complaint',
			'blocked'    => 'manual',
		)[ $status ] ?? null;
		if ( null !== $suppression ) {
			$this->suppress( $email, $suppression );
		}
		if ( 'unsubscribed' === $status && ! Consent::refuses_email( $contact_id ) ) {
			Consent::record(
				$contact_id,
				'email',
				'withdrawn',
				array(
					'source' => 'import',
					'note'   => $this->label,
				)
			);
			++$this->stats['withdrawn'];
		}

		$wanted = array();
		foreach ( (array) ( $record['lists'] ?? array() ) as $membership ) {
			$name = trim( (string) ( $membership['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$list_id = $this->list_id( $name );
			if ( null === $list_id ) {
				continue;
			}
			$member = (string) ( $membership['status'] ?? '' );
			if ( 'unsubscribed' === $member ) {
				if ( Repo_Lists::unsubscribe( array( $contact_id ), $list_id ) ) {
					++$this->stats['unsubscribed'];
				}
			} elseif ( 'subscribed' === $member ) {
				$wanted[] = $list_id;
			} elseif ( $subscribe && 'subscribed' !== Repo_Lists::status( $contact_id, $list_id ) ) {
				++$this->stats['not_confirmed'];
			}
		}
		$extra = (int) ( $this->options['list_id'] ?? 0 );
		if ( $extra > 0 && 'subscribed' === $status ) {
			$wanted[] = $extra;
		}
		if ( ! $subscribe ) {
			return;
		}
		foreach ( array_unique( $wanted ) as $list_id ) {
			if ( 'subscribed' === Repo_Lists::status( $contact_id, $list_id ) ) {
				continue;
			}
			if ( ! in_array( $status, array( '', 'subscribed' ), true ) ) {
				// Unsubscribed, bounced or complained everywhere, or never confirmed: a membership
				// on one list in the source does not outweigh that.
				++$this->stats[ in_array( $status, array( 'pending', 'transactional' ), true ) ? 'not_confirmed' : 'refused' ];
				continue;
			}
			if ( empty( $this->options['consent'] ) ) {
				++$this->stats['not_confirmed'];
				continue;
			}
			if ( Consent::refuses_email( $contact_id ) || $this->suppressed( $email ) ) {
				++$this->stats['refused'];
				continue;
			}
			$result = Repo_Lists::subscribe( array( $contact_id ), $list_id );
			if ( $result['skipped_unsubscribed'] ) {
				++$this->stats['refused'];
				continue;
			}
			if ( $result['added'] ) {
				++$this->stats['subscribed'];
				if ( 'granted' !== ( Consent::state( $contact_id )['email']['status'] ?? '' ) ) {
					Consent::record(
						$contact_id,
						'email',
						'granted',
						array(
							'source' => 'import',
							'note'   => $this->label,
						)
					);
				}
			}
		}
	}

	/**
	 * Whether an address is suppressed for anything but a bounce: an unsubscribe, a
	 * complaint or the owner's own block all mean "do not add to a list".
	 *
	 * @param string $email Address.
	 */
	private function suppressed( string $email ): bool {
		$row = Suppressions::find( $email );
		return null !== $row && 'bounce' !== $row['reason'];
	}

	/**
	 * Suppresses an address once: a second run, or a weaker reason, changes nothing.
	 *
	 * @param string $email  Address.
	 * @param string $reason bounce, complaint or manual.
	 */
	private function suppress( string $email, string $reason ): void {
		$row = Suppressions::find( $email );
		if ( null !== $row && ( $row['reason'] === $reason || in_array( $row['reason'], array( 'bounce', 'complaint' ), true ) || 'manual' === $reason ) ) {
			return;
		}
		$added = Suppressions::add(
			$email,
			$reason,
			/* translators: %s: where the contacts came from, such as FluentCRM. */
			sprintf( __( 'Imported from %s', 'stedica-crm' ), $this->label ),
			'import'
		);
		if ( true === $added ) {
			++$this->stats['suppressed'];
		}
	}

	/**
	 * A list's id by name, creating it when it does not exist.
	 *
	 * @param string $name List name.
	 */
	private function list_id( string $name ): ?int {
		$name = mb_substr( sanitize_text_field( $name ), 0, 100 );
		if ( null === $this->lists ) {
			$this->lists = array();
			foreach ( Repo_Lists::all() as $list ) {
				$this->lists[ mb_strtolower( $list['name'] ) ] = $list['id'];
			}
		}
		$key = mb_strtolower( $name );
		if ( '' === $key ) {
			return null;
		}
		if ( ! isset( $this->lists[ $key ] ) ) {
			$created = Repo_Lists::create( $name );
			if ( is_wp_error( $created ) ) {
				$this->lists = null;
				return 'stedica_crm_list_exists' === $created->get_error_code() ? $this->list_id( $name ) : null;
			}
			$this->lists[ $key ] = (int) $created['id'];
		}
		return $this->lists[ $key ];
	}

	/**
	 * Adds the record's notes to the contact's timeline, each once: a note carries its key
	 * from the source, and one already there is not added again.
	 *
	 * @param int                     $contact_id Contact.
	 * @param list<array<string, mixed>> $notes   Notes.
	 */
	private function notes( int $contact_id, array $notes ): void {
		global $wpdb;
		foreach ( $notes as $note ) {
			$body    = trim( (string) ( $note['body'] ?? '' ) );
			$subject = trim( (string) ( $note['subject'] ?? '' ) );
			if ( '' === $body && '' === $subject ) {
				continue;
			}
			$key    = $this->source . ':' . (string) ( $note['key'] ?? md5( $subject . $body ) );
			$needle = '%' . $wpdb->esc_like( substr( (string) wp_json_encode( array( 'import_key' => $key ) ), 1, -1 ) ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live check on the plugin's own timeline, so a second run adds nothing.
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE object_type = %s AND object_id = %d AND type = %s AND meta LIKE %s LIMIT 1', Schema::table( 'activities' ), 'contact', $contact_id, 'note', $needle ) );
			if ( null !== $exists ) {
				continue;
			}
			$author = (int) ( $note['user_id'] ?? 0 );
			$at     = (string) ( $note['at'] ?? '' );
			Repo_Activities::add(
				'contact',
				$contact_id,
				'note',
				array(
					'subject'     => sanitize_text_field( $subject ),
					'body'        => sanitize_textarea_field( $body ),
					'occurred_at' => 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at ) ? $at : current_time( 'mysql', true ),
					'user_id'     => $author > 0 && false !== get_userdata( $author ) ? $author : null,
					'meta'        => array(
						'import_key' => $key,
						'source'     => 'import',
						'from'       => $this->label,
					),
				)
			);
			++$this->stats['notes'];
		}
	}

	/**
	 * Owner of new contacts and companies.
	 */
	private function owner(): ?int {
		$owner = (int) ( $this->options['owner_id'] ?? 0 );
		return $owner > 0 ? $owner : null;
	}
}
