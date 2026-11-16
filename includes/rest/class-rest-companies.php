<?php
/**
 * /companies.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Companies\Logos;
use Stedica\CRM\Companies\Registries;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Companies endpoints.
 */
final class Rest_Companies extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'companies';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Companies>
	 */
	protected function repository(): string {
		return Repo_Companies::class;
	}

	/**
	 * Company properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$text = array(
			'type'    => 'string',
			'context' => array( 'view', 'edit' ),
		);
		return array(
			'name'           => $text + array( 'maxLength' => 190 ),
			'domain'         => array(
				'type'    => array( 'string', 'null' ),
				'context' => array( 'view', 'edit' ),
			),
			'phone'          => $text + array( 'maxLength' => 50 ),
			'industry'       => $text + array( 'maxLength' => 100 ),
			'country'        => $text + array( 'maxLength' => 2 ),
			'fields'         => array(
				'description'          => __( 'Custom field values by field key.', 'stedica-crm' ),
				'type'                 => 'object',
				'additionalProperties' => true,
				'context'              => array( 'view', 'edit' ),
			),
			'logo_url'       => array(
				'description' => __( 'The logo from the company’s own website, when logos are on.', 'stedica-crm' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'registry'       => array(
				'description' => __( 'What a public registry holds for the company, when someone looked it up.', 'stedica-crm' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'contacts_count' => array(
				'description' => __( 'Active contacts at the company that the user can see. In lists only.', 'stedica-crm' ),
				'type'        => array( 'integer', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'open_deals'     => array(
				'description' => __( 'Open deals with the company that the user can see. In lists only.', 'stedica-crm' ),
				'type'        => array( 'integer', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Adds custom field values and the counts of contacts and open deals, a few queries per
	 * page. The counts stay inside what the user may see.
	 *
	 * @param list<array<string, mixed>> $records Companies.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		$ids      = array_map( 'intval', array_column( $records, 'id' ) );
		$values   = Field_Values::for_objects( 'company', $ids );
		$scope    = Scope::current();
		$contacts = Repo_Contacts::count_by( 'company_id', $ids, array( 'status' => 'active' ), $scope );
		$deals    = Repo_Deals::count_by(
			'company_id',
			$ids,
			array(
				'outcome' => 'open',
				'status'  => 'active',
			),
			$scope
		);
		foreach ( $records as &$record ) {
			$record['contacts_count'] = $contacts[ (int) $record['id'] ] ?? 0;
			$record['open_deals']     = $deals[ (int) $record['id'] ] ?? 0;
			$record['fields']         = (object) ( $values[ (int) $record['id'] ] ?? array() );
			$record['logo_url']       = Logos::url( (string) ( $record['logo'] ?? '' ), $record['logo_checked_at'] ?? null );
			$record['registry']       = self::registry( $record );
		}
		unset( $record );
		return $records;
	}

	/**
	 * A company's registry details, or null when it was never looked up.
	 *
	 * @param array<string, mixed> $record Company row.
	 * @return array<string, string|null>|null
	 */
	public static function registry( array $record ): ?array {
		if ( '' === (string) ( $record['registry'] ?? '' ) ) {
			return null;
		}
		$checked = $record['registry_checked_at'] ?? null;
		return array(
			'source'     => (string) $record['registry'],
			'label'      => Registries::label( (string) $record['registry'] ),
			'id'         => (string) $record['registry_id'],
			'legal_name' => (string) $record['legal_name'],
			'status'     => (string) $record['legal_status'],
			'address'    => (string) $record['registered_address'],
			'checked_at' => $checked ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $checked . ' UTC' ) ) : null,
		);
	}

	/**
	 * Company filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array(
			'country' => array(
				'country',
				array(
					'type'              => 'string',
					'pattern'           => '^[A-Za-z]{2}$',
					'sanitize_callback' => static fn( $value ) => strtoupper( (string) $value ),
				),
			),
			'status'  => array(
				'status',
				array(
					'type' => 'string',
					'enum' => Repo_Contacts::STATUSES,
				),
			),
		);
	}
}
