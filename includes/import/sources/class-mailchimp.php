<?php
/**
 * Mailchimp, read through its Marketing API with an API key.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Remote;
use Stedica\CRM\Import\Source;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads audiences (lists) and their members from {dc}.api.mailchimp.com, only while an
 * import runs and only with the key the browser sends with each request. The key ends with
 * the account's data center (-us21), which names the host. Each audience becomes a list and
 * each member's status comes with it: subscribed, unsubscribed, cleaned (bounced), pending,
 * transactional or archived. An unsubscribe applies to that audience's list only.
 */
final class Mailchimp extends Source {

	/**
	 * Audiences read at most.
	 */
	private const MAX_AUDIENCES = 100;

	/**
	 * Key.
	 */
	public function key(): string {
		return 'mailchimp';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Mailchimp';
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
		return __( 'Audiences as lists with each member’s status, tags and audience fields.', 'stedica-crm' );
	}

	/**
	 * Always offered: the key is checked when it is entered.
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * The API key.
	 *
	 * @return list<array{key: string, label: string, help: string}>
	 */
	public function credentials(): array {
		return array(
			array(
				'key'   => 'api_key',
				'label' => __( 'API key', 'stedica-crm' ),
				'help'  => __( 'In Mailchimp, open your profile, then Extras and API keys, and create a key. It ends with your data center, such as -us21. It is used for this import only and is never saved.', 'stedica-crm' ),
			),
		);
	}

	/**
	 * Counts, audiences and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>|WP_Error
	 */
	public function preview( array $context ) {
		$api = self::api( $context );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$audiences = self::audiences( $api );
		if ( is_wp_error( $audiences ) ) {
			return $audiences;
		}
		$lists  = array();
		$total  = 0;
		$fields = array();
		foreach ( $audiences as $audience ) {
			$members = self::get(
				$api,
				'/lists/' . rawurlencode( $audience['id'] ) . '/members',
				array(
					'count'  => 1,
					'fields' => 'total_items',
				)
			);
			if ( is_wp_error( $members ) ) {
				return $members;
			}
			$count   = (int) ( $members['total_items'] ?? 0 );
			$total  += $count;
			$lists[] = array(
				'name'  => $audience['name'],
				'count' => $count,
			);
			$merge   = self::merge_fields( $api, $audience['id'] );
			if ( is_wp_error( $merge ) ) {
				return $merge;
			}
			foreach ( $merge as $tag => $field ) {
				if ( null !== $field['field'] ) {
					$fields[ $tag ] ??= $field['field'];
				} elseif ( 'address' === $field['type'] ) {
					foreach ( self::standard_fields( array( 'address_1', 'address_2', 'city', 'state', 'postal_code', 'country' ) ) as $standard ) {
						$fields[ $standard['key'] ] ??= $standard;
					}
				}
			}
		}
		return array(
			'contacts'  => $total,
			'companies' => 0,
			'tags'      => 0,
			'notes'     => 0,
			'lists'     => $lists,
			'core'      => array( 'first_name', 'last_name', 'phone' ),
			'fields'    => array_values( $fields ),
		);
	}

	/**
	 * The next members: the cursor is the audience's position and the offset within it.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  "audience:offset".
	 * @param int                  $limit   Records.
	 * @return array<string, mixed>|WP_Error
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$api = self::api( $context );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$audiences = self::audiences( $api );
		if ( is_wp_error( $audiences ) ) {
			return $audiences;
		}
		$parts    = explode( ':', '' === $cursor ? '0:0' : $cursor );
		$index    = max( 0, (int) $parts[0] );
		$offset   = max( 0, (int) ( $parts[1] ?? 0 ) );
		$audience = $audiences[ $index ] ?? null;
		if ( null === $audience ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );
		$merge  = self::merge_fields( $api, $audience['id'] );
		if ( is_wp_error( $merge ) ) {
			return $merge;
		}
		$page = self::get(
			$api,
			'/lists/' . rawurlencode( $audience['id'] ) . '/members',
			array(
				'count'  => max( 1, min( 1000, $limit ) ),
				'offset' => $offset,
				'fields' => 'members.id,members.email_address,members.status,members.merge_fields,members.tags,total_items',
			)
		);
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$members = array_values( array_filter( (array) ( $page['members'] ?? array() ), 'is_array' ) );

		$records = array();
		foreach ( $members as $member ) {
			$values = (array) ( $member['merge_fields'] ?? array() );
			$fields = array();
			$core   = array(
				'first_name' => '',
				'last_name'  => '',
				'phone'      => '',
			);
			foreach ( $merge as $tag => $field ) {
				$value = $values[ $tag ] ?? null;
				if ( null === $value || '' === $value ) {
					continue;
				}
				if ( null !== $field['core'] ) {
					$core[ $field['core'] ] = is_scalar( $value ) ? trim( (string) $value ) : '';
				} elseif ( 'address' === $field['type'] && is_array( $value ) ) {
					foreach ( array(
						'addr1'   => 'address_1',
						'addr2'   => 'address_2',
						'city'    => 'city',
						'state'   => 'state',
						'zip'     => 'postal_code',
						'country' => 'country',
					) as $part => $key ) {
						if ( isset( $wanted[ $key ] ) && is_scalar( $value[ $part ] ?? null ) && '' !== trim( (string) $value[ $part ] ) ) {
							$fields[ $key ] ??= trim( (string) $value[ $part ] );
						}
					}
				} elseif ( null !== $field['field'] && isset( $wanted[ $tag ] ) && is_scalar( $value ) ) {
					$fields[ $tag ] = trim( (string) $value );
				}
			}
			$status    = array(
				'subscribed'    => 'subscribed',
				'unsubscribed'  => 'unsubscribed',
				'cleaned'       => 'bounced',
				'pending'       => 'pending',
				'transactional' => 'transactional',
			)[ (string) ( $member['status'] ?? '' ) ] ?? '';
			$records[] = self::record(
				array(
					'key'        => (string) ( $member['id'] ?? '' ),
					'email'      => (string) ( $member['email_address'] ?? '' ),
					'first_name' => $core['first_name'],
					'last_name'  => $core['last_name'],
					'phone'      => $core['phone'],
					// Mailchimp keeps an unsubscribe per audience: it takes the person off that
					// list here, and leaves their email consent and their other lists alone.
					'status'     => 'unsubscribed' === $status ? '' : $status,
					'lists'      => in_array( $status, array( 'subscribed', 'unsubscribed', 'pending' ), true ) ? array(
						array(
							'name'   => $audience['name'],
							'status' => $status,
						),
					) : array(),
					'tags'       => array_values(
						array_filter(
							array_map( static fn( $tag ) => is_array( $tag ) ? trim( (string) ( $tag['name'] ?? '' ) ) : '', (array) ( $member['tags'] ?? array() ) )
						)
					),
					'fields'     => $fields,
				)
			);
		}
		$next = $offset + count( $members );
		if ( count( $members ) < $limit || $next >= (int) ( $page['total_items'] ?? 0 ) ) {
			$cursor = isset( $audiences[ $index + 1 ] ) ? ( $index + 1 ) . ':0' : null;
		} else {
			$cursor = $index . ':' . $next;
		}
		return array(
			'records' => $records,
			'cursor'  => $cursor,
		);
	}

	/**
	 * The API's address and the request headers, from the key.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array{base: string, headers: array<string, string>}|WP_Error
	 */
	private static function api( array $context ) {
		$key = (string) ( $context['credentials']['api_key'] ?? '' );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}-([a-z]{2,4}[0-9]{1,3})$/i', $key, $match ) ) {
			return self::error( __( 'That does not look like a Mailchimp API key. A key is 32 letters and digits, a dash and your data center, such as -us21.', 'stedica-crm' ) );
		}
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication, which Mailchimp's API asks for.
		$basic = base64_encode( 'stedica:' . $key );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return array(
			'base'    => 'https://' . strtolower( $match[1] ) . '.api.mailchimp.com/3.0',
			'headers' => array( 'Authorization' => 'Basic ' . $basic ),
		);
	}

	/**
	 * A GET request.
	 *
	 * @param array{base: string, headers: array<string, string>} $api   API.
	 * @param string                                               $path  Path.
	 * @param array<string, int|string>                            $query Query.
	 * @return array<mixed>|WP_Error
	 */
	private static function get( array $api, string $path, array $query ) {
		return Remote::json( 'GET', add_query_arg( array_map( static fn( $value ) => rawurlencode( (string) $value ), $query ), $api['base'] . $path ), $api['headers'], 'Mailchimp' );
	}

	/**
	 * The account's audiences, in a stable order.
	 *
	 * @param array{base: string, headers: array<string, string>} $api API.
	 * @return list<array{id: string, name: string}>|WP_Error
	 */
	private static function audiences( array $api ) {
		$data = self::get(
			$api,
			'/lists',
			array(
				'count'      => self::MAX_AUDIENCES,
				'fields'     => 'lists.id,lists.name',
				'sort_field' => 'date_created',
				'sort_dir'   => 'ASC',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( (array) ( $data['lists'] ?? array() ) as $list ) {
			if ( is_array( $list ) && isset( $list['id'], $list['name'] ) ) {
				$out[] = array(
					'id'   => (string) $list['id'],
					'name' => (string) $list['name'],
				);
			}
		}
		return $out;
	}

	/**
	 * An audience's fields by merge tag: the core value it fills, or the field it becomes.
	 *
	 * @param array{base: string, headers: array<string, string>} $api API.
	 * @param string                                               $id  Audience id.
	 * @return array<string, array{type: string, core: string|null, field: array{key: string, label: string, type: string, options: list<string>}|null}>|WP_Error
	 */
	private static function merge_fields( array $api, string $id ) {
		$data = self::get(
			$api,
			'/lists/' . rawurlencode( $id ) . '/merge-fields',
			array(
				'count'  => 1000,
				'fields' => 'merge_fields.tag,merge_fields.name,merge_fields.type,merge_fields.options.choices',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$core  = array(
			'FNAME' => 'first_name',
			'LNAME' => 'last_name',
			'PHONE' => 'phone',
		);
		$types = array(
			'text'     => 'text',
			'number'   => 'number',
			'phone'    => 'phone',
			'date'     => 'date',
			'birthday' => 'text',
			'url'      => 'url',
			'imageurl' => 'url',
			'radio'    => 'select',
			'dropdown' => 'select',
			'zip'      => 'text',
		);
		$out   = array();
		foreach ( (array) ( $data['merge_fields'] ?? array() ) as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['tag'] ) ) {
				continue;
			}
			$tag         = (string) $field['tag'];
			$type        = (string) ( $field['type'] ?? 'text' );
			$out[ $tag ] = array(
				'type'  => $type,
				'core'  => $core[ $tag ] ?? null,
				'field' => ! isset( $core[ $tag ] ) && isset( $types[ $type ] ) ? array(
					'key'     => $tag,
					'label'   => (string) ( $field['name'] ?? $tag ),
					'type'    => $types[ $type ],
					'options' => 'select' === $types[ $type ] ? array_values( array_map( 'strval', (array) ( $field['options']['choices'] ?? array() ) ) ) : array(),
				) : null,
			);
		}
		return $out;
	}
}
