<?php
/**
 * HubSpot, read through its CRM API with a private app's access token.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Remote;
use Stedica\CRM\Import\Source;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads contacts (with their associated companies and notes) from api.hubapi.com, only while
 * an import runs and only with the token the browser sends with each request. HubSpot says
 * who opted out of all email (hs_email_optout) and who hard-bounced; it does not say who
 * agreed to receive email in a way the import can rely on, so nobody from HubSpot is added
 * to a list as subscribed.
 */
final class HubSpot extends Source {

	private const API = 'https://api.hubapi.com';

	/**
	 * HubSpot's own properties that map to standard fields.
	 */
	private const STANDARD = array(
		'address'     => 'address_1',
		'city'        => 'city',
		'state'       => 'state',
		'zip'         => 'postal_code',
		'country'     => 'country',
		'website'     => 'website',
		'mobilephone' => 'mobile',
	);

	/**
	 * Properties read for the core values and the email status.
	 */
	private const READ = array( 'email', 'firstname', 'lastname', 'phone', 'jobtitle', 'company', 'lifecyclestage', 'hs_email_optout', 'hs_email_hard_bounce_reason_enum' );

	/**
	 * Key.
	 */
	public function key(): string {
		return 'hubspot';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'HubSpot';
	}

	/**
	 * A service.
	 */
	public function kind(): string {
		return 'service';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Contacts, their companies, lifecycle stages, opt-outs, custom properties and notes.', 'stedica-crm' );
	}

	/**
	 * Always offered: the token is checked when it is entered.
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * The access token.
	 *
	 * @return list<array{key: string, label: string, help: string}>
	 */
	public function credentials(): array {
		return array(
			array(
				'key'   => 'token',
				'label' => __( 'Private app access token', 'stedica-crm' ),
				'help'  => __( 'In HubSpot, create a private app that may read contacts and companies, then copy its access token here. It is used for this import only and is never saved.', 'stedica-crm' ),
			),
		);
	}

	/**
	 * Counts and properties.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>|WP_Error
	 */
	public function preview( array $context ) {
		$token      = (string) ( $context['credentials']['token'] ?? '' );
		$properties = self::properties( $token );
		if ( is_wp_error( $properties ) ) {
			return $properties;
		}
		$counts = array();
		foreach ( array( 'contacts', 'companies', 'notes' ) as $object ) {
			$found = Remote::json( 'POST', self::API . '/crm/v3/objects/' . $object . '/search', self::headers( $token ), $this->label(), array( 'limit' => 1 ) );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$counts[ $object ] = (int) ( $found['total'] ?? 0 );
		}
		$fields = self::standard_fields( array_values( self::STANDARD ) );
		foreach ( $properties as $property ) {
			if ( null !== $property['field'] ) {
				$fields[] = $property['field'];
			}
		}
		return array(
			'contacts'  => $counts['contacts'],
			'companies' => $counts['companies'],
			'tags'      => 0,
			'notes'     => $counts['notes'],
			'lists'     => array(),
			'core'      => array( 'first_name', 'last_name', 'phone', 'job_title', 'company', 'lifecycle_stage' ),
			'fields'    => $fields,
		);
	}

	/**
	 * The next contacts.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  HubSpot's "after" token.
	 * @param int                  $limit   Records (HubSpot gives at most 100).
	 * @return array<string, mixed>|WP_Error
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$token  = (string) ( $context['credentials']['token'] ?? '' );
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );
		$read   = self::READ;
		$custom = array();
		foreach ( self::STANDARD as $property => $key ) {
			if ( isset( $wanted[ $key ] ) ) {
				$read[] = $property;
			}
		}
		$custom_wanted = array_diff_key( $wanted, array_flip( self::STANDARD ) );
		if ( $custom_wanted ) {
			$properties = self::properties( $token );
			if ( is_wp_error( $properties ) ) {
				return $properties;
			}
			foreach ( $properties as $name => $property ) {
				if ( null !== $property['field'] && isset( $custom_wanted[ $name ] ) ) {
					$custom[ $name ] = $property;
					$read[]          = $name;
				}
			}
		}
		$query = array(
			'limit'        => max( 1, min( 100, $limit ) ),
			'properties'   => implode( ',', array_unique( $read ) ),
			'associations' => 'companies,notes',
			'archived'     => 'false',
		);
		if ( '' !== $cursor ) {
			$query['after'] = $cursor;
		}
		$page = Remote::json( 'GET', add_query_arg( array_map( 'rawurlencode', $query ), self::API . '/crm/v3/objects/contacts' ), self::headers( $token ), $this->label() );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$people      = array_values( array_filter( (array) ( $page['results'] ?? array() ), 'is_array' ) );
		$company_ids = array();
		$note_ids    = array();
		foreach ( $people as $person ) {
			$first = self::associated( $person, 'companies' )[0] ?? null;
			if ( null !== $first ) {
				$company_ids[ $first ] = $first;
			}
			foreach ( self::associated( $person, 'notes' ) as $note_id ) {
				$note_ids[ $note_id ] = $note_id;
			}
		}
		$companies = self::read( $token, 'companies', array_values( $company_ids ), array( 'name' ) );
		if ( is_wp_error( $companies ) ) {
			return $companies;
		}
		$notes = self::read( $token, 'notes', array_values( $note_ids ), array( 'hs_note_body', 'hs_timestamp' ) );
		if ( is_wp_error( $notes ) ) {
			return $notes;
		}

		$records = array();
		foreach ( $people as $person ) {
			$values = (array) ( $person['properties'] ?? array() );
			$text   = static fn( string $name ): string => is_scalar( $values[ $name ] ?? null ) ? trim( (string) $values[ $name ] ) : '';
			$fields = array();
			foreach ( self::STANDARD as $property => $key ) {
				if ( isset( $wanted[ $key ] ) && '' !== $text( $property ) ) {
					$fields[ $key ] = $text( $property );
				}
			}
			foreach ( $custom as $name => $property ) {
				$value = $text( $name );
				if ( '' === $value ) {
					continue;
				}
				$labels = $property['labels'];
				if ( 'multiselect' === $property['field']['type'] ) {
					$fields[ $name ] = array_map( static fn( $part ) => $labels[ $part ] ?? $part, self::split( str_replace( ';', ',', $value ) ) );
				} else {
					$fields[ $name ] = $labels[ $value ] ?? $value;
				}
			}
			$company_id = self::associated( $person, 'companies' )[0] ?? '';
			$company    = (string) ( $companies[ $company_id ]['name'] ?? '' );
			$status     = '';
			if ( 'true' === strtolower( $text( 'hs_email_optout' ) ) ) {
				$status = 'unsubscribed';
			}
			if ( '' !== $text( 'hs_email_hard_bounce_reason_enum' ) ) {
				$status = 'bounced';
			}
			$list = array();
			foreach ( self::associated( $person, 'notes' ) as $note_id ) {
				$note = $notes[ $note_id ] ?? null;
				if ( null === $note || '' === trim( (string) ( $note['hs_note_body'] ?? '' ) ) ) {
					continue;
				}
				$time   = strtotime( (string) ( $note['hs_timestamp'] ?? '' ) );
				$list[] = array(
					'key'     => 'note:' . $note_id,
					'subject' => '',
					'body'    => self::plain( (string) $note['hs_note_body'] ),
					'at'      => false === $time ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s', $time ),
				);
			}
			$stage     = $text( 'lifecyclestage' );
			$records[] = self::record(
				array(
					'key'             => (string) ( $person['id'] ?? '' ),
					'email'           => $text( 'email' ),
					'first_name'      => $text( 'firstname' ),
					'last_name'       => $text( 'lastname' ),
					'phone'           => $text( 'phone' ),
					'job_title'       => $text( 'jobtitle' ),
					'company'         => '' !== $company ? $company : $text( 'company' ),
					'lifecycle_stage' => array(
						'marketingqualifiedlead' => 'mql',
						'salesqualifiedlead'     => 'sql',
					)[ $stage ] ?? $stage,
					'status'          => $status,
					'fields'          => $fields,
					'notes'           => $list,
				)
			);
		}
		$after = $page['paging']['next']['after'] ?? null;
		return array(
			'records' => $records,
			'cursor'  => is_scalar( $after ) && '' !== (string) $after ? (string) $after : null,
		);
	}

	/**
	 * The request headers.
	 *
	 * @param string $token Access token.
	 * @return array<string, string>
	 */
	private static function headers( string $token ): array {
		return array( 'Authorization' => 'Bearer ' . $token );
	}

	/**
	 * Contact properties, keyed by name: the field each custom one becomes (null for those
	 * that do not come over) and its option labels by value.
	 *
	 * @param string $token Access token.
	 * @return array<string, array{field: array{key: string, label: string, type: string, options: list<string>}|null, labels: array<string, string>}>|WP_Error
	 */
	private static function properties( string $token ) {
		$data = Remote::json( 'GET', self::API . '/crm/v3/properties/contacts?archived=false', self::headers( $token ), 'HubSpot' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( (array) ( $data['results'] ?? array() ) as $property ) {
			if ( ! is_array( $property ) || ! isset( $property['name'] ) ) {
				continue;
			}
			$name   = (string) $property['name'];
			$labels = array();
			foreach ( (array) ( $property['options'] ?? array() ) as $option ) {
				if ( is_array( $option ) && isset( $option['value'] ) && empty( $option['hidden'] ) ) {
					$labels[ (string) $option['value'] ] = (string) ( $option['label'] ?? $option['value'] );
				}
			}
			$type = self::type( (string) ( $property['type'] ?? '' ), (string) ( $property['fieldType'] ?? '' ) );
			$own  = empty( $property['hubspotDefined'] ) && empty( $property['hidden'] ) && empty( $property['calculated'] ) && empty( $property['modificationMetadata']['readOnlyValue'] );
			if ( isset( self::STANDARD[ $name ] ) || in_array( $name, self::READ, true ) ) {
				$own = false;
			}
			$out[ $name ] = array(
				'field'  => $own && null !== $type ? array(
					'key'     => $name,
					'label'   => (string) ( $property['label'] ?? $name ),
					'type'    => $type,
					'options' => in_array( $type, array( 'select', 'multiselect' ), true ) ? array_values( $labels ) : array(),
				) : null,
				'labels' => $labels,
			);
		}
		return $out;
	}

	/**
	 * The CRM field type for a HubSpot property, or null when it does not come over.
	 *
	 * @param string $type       HubSpot type.
	 * @param string $field_type HubSpot field type.
	 */
	private static function type( string $type, string $field_type ): ?string {
		if ( 'enumeration' === $type ) {
			if ( 'booleancheckbox' === $field_type ) {
				return 'checkbox';
			}
			return 'checkbox' === $field_type ? 'multiselect' : 'select';
		}
		return array(
			'string'       => 'textarea' === $field_type ? 'textarea' : 'text',
			'number'       => 'number',
			'date'         => 'date',
			'datetime'     => 'date',
			'bool'         => 'checkbox',
			'phone_number' => 'phone',
		)[ $type ] ?? null;
	}

	/**
	 * Ids of the objects of one kind associated with a contact.
	 *
	 * @param array<string, mixed> $person Contact.
	 * @param string               $kind   companies or notes.
	 * @return list<string>
	 */
	private static function associated( array $person, string $kind ): array {
		$ids = array();
		foreach ( (array) ( $person['associations'][ $kind ]['results'] ?? array() ) as $link ) {
			if ( is_array( $link ) && isset( $link['id'] ) && is_scalar( $link['id'] ) ) {
				$ids[] = (string) $link['id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Objects read by id, a hundred at a time.
	 *
	 * @param string       $token      Access token.
	 * @param string       $kind       companies or notes.
	 * @param list<string> $ids        Ids.
	 * @param list<string> $properties Properties wanted.
	 * @return array<string, array<string, mixed>>|WP_Error Properties by id.
	 */
	private static function read( string $token, string $kind, array $ids, array $properties ) {
		$out = array();
		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			$data = Remote::json(
				'POST',
				self::API . '/crm/v3/objects/' . $kind . '/batch/read',
				self::headers( $token ),
				'HubSpot',
				array(
					'properties' => $properties,
					'inputs'     => array_map( static fn( $id ) => array( 'id' => $id ), $chunk ),
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( (array) ( $data['results'] ?? array() ) as $object ) {
				if ( is_array( $object ) && isset( $object['id'] ) ) {
					$out[ (string) $object['id'] ] = (array) ( $object['properties'] ?? array() );
				}
			}
		}
		return $out;
	}
}
