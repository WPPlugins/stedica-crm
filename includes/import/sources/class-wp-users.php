<?php
/**
 * The site's own accounts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Accounts of the chosen roles become contacts linked to their account, with the name from
 * the profile and, on shops, the billing phone, company and country. An account says nothing
 * about email consent, so nobody is subscribed or unsubscribed by this source.
 */
final class WP_Users extends Source {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'wp_users';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return __( 'WordPress users', 'stedica-crm' );
	}

	/**
	 * The site itself.
	 */
	public function kind(): string {
		return 'site';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Accounts of the roles you choose, linked to their contacts, with name, phone, company and country.', 'stedica-crm' );
	}

	/**
	 * Always: the site has at least the account doing the import.
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * Only people who may list the site's accounts can import them.
	 */
	public function allowed(): bool {
		return current_user_can( 'list_users' );
	}

	/**
	 * Contacts created from accounts are linked to them.
	 */
	public function links_accounts(): bool {
		return true;
	}

	/**
	 * Roles, with how many accounts each has.
	 *
	 * @return list<array{key: string, label: string, options: list<array{value: string, label: string, count: int}>}>
	 */
	public function choices(): array {
		$counts  = count_users();
		$options = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$count = (int) ( $counts['avail_roles'][ $role ] ?? 0 );
			if ( $count > 0 ) {
				$options[] = array(
					'value' => (string) $role,
					'label' => translate_user_role( $name ),
					'count' => $count,
				);
			}
		}
		return array(
			array(
				'key'     => 'roles',
				'label'   => __( 'Roles', 'stedica-crm' ),
				'options' => $options,
			),
		);
	}

	/**
	 * Counts and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$query = new WP_User_Query(
			array(
				'role__in'    => self::roles( $context ),
				'fields'      => 'ID',
				'number'      => 1,
				'count_total' => true,
			)
		);
		return array(
			'contacts'  => (int) $query->get_total(),
			'companies' => 0,
			'tags'      => 0,
			'notes'     => 0,
			'lists'     => array(),
			'core'      => array( 'first_name', 'last_name', 'phone', 'company' ),
			'fields'    => self::standard_fields( array( 'country', 'website' ) ),
		);
	}

	/**
	 * The next accounts.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  Last account id.
	 * @param int                  $limit   Records.
	 * @return array<string, mixed>
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$after = (int) $cursor;
		$where = static function ( WP_User_Query $query ) use ( $after ): void {
			global $wpdb;
			$query->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID > %d", $after );
		};
		add_action( 'pre_user_query', $where );
		$users = ( new WP_User_Query(
			array(
				'role__in'    => self::roles( $context ),
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'number'      => $limit,
				'count_total' => false,
			)
		) )->get_results();
		remove_action( 'pre_user_query', $where );

		$wanted  = array_flip( (array) ( $context['fields'] ?? array() ) );
		$records = array();
		$last    = $after;
		foreach ( $users as $user ) {
			$last   = (int) $user->ID;
			$fields = array();
			$meta   = static fn( string $key ): string => trim( (string) get_user_meta( (int) $user->ID, $key, true ) );
			if ( isset( $wanted['country'] ) && '' !== $meta( 'billing_country' ) ) {
				$fields['country'] = $meta( 'billing_country' );
			}
			if ( isset( $wanted['website'] ) && '' !== trim( (string) $user->user_url ) ) {
				$fields['website'] = trim( (string) $user->user_url );
			}
			$first     = $meta( 'first_name' );
			$records[] = self::record(
				array(
					'key'        => (string) $user->ID,
					'email'      => (string) $user->user_email,
					'first_name' => '' !== $first ? $first : $meta( 'billing_first_name' ),
					'last_name'  => '' !== $meta( 'last_name' ) ? $meta( 'last_name' ) : $meta( 'billing_last_name' ),
					'phone'      => $meta( 'billing_phone' ),
					'company'    => $meta( 'billing_company' ),
					'fields'     => $fields,
					'wp_user_id' => (int) $user->ID,
				)
			);
		}
		return array(
			'records' => $records,
			'cursor'  => count( $users ) < $limit ? null : (string) $last,
		);
	}

	/**
	 * The roles chosen, or none at all.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return list<string>
	 */
	private static function roles( array $context ): array {
		$roles = array_values( array_map( 'strval', (array) ( $context['choices']['roles'] ?? array() ) ) );
		return $roles ? $roles : array( '__none__' );
	}
}
