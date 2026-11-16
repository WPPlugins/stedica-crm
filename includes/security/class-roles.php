<?php
/**
 * CRM roles.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Security;

use Stedica\CRM\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Five roles plus the administrator. sync() makes the stored roles match grants()
 * exactly, so it is safe to run on every upgrade and after a settings change.
 */
final class Roles {

	/**
	 * Role slug => display name. Stored untranslated, as WordPress stores role names.
	 */
	public const ROLES = array(
		'stedica_crm_admin'     => 'CRM Admin',
		'stedica_crm_manager'   => 'CRM Manager',
		'stedica_crm_sales'     => 'CRM Sales',
		'stedica_crm_marketing' => 'CRM Marketing',
		'stedica_crm_viewer'    => 'CRM Viewer',
	);

	/**
	 * Capabilities each role holds.
	 *
	 * @return array<string, list<string>>
	 */
	public static function grants(): array {
		$all   = Capabilities::all();
		$sales = array(
			Capabilities::ACCESS,
			Capabilities::VIEW_ALL,
			Capabilities::EDIT_RECORDS,
			Capabilities::VIEW_REPORTS,
		);
		if ( Settings::get( 'sales_sees_own_only' ) ) {
			$sales = array_values( array_diff( $sales, array( Capabilities::VIEW_ALL ) ) );
		}

		return array(
			'administrator'         => $all,
			'stedica_crm_admin'     => $all,
			'stedica_crm_manager'   => array_values( array_diff( $all, array( Capabilities::MANAGE_SETTINGS ) ) ),
			'stedica_crm_sales'     => $sales,
			'stedica_crm_marketing' => array(
				Capabilities::ACCESS,
				Capabilities::VIEW_ALL,
				Capabilities::EDIT_RECORDS,
				Capabilities::IMPORT,
				Capabilities::EXPORT,
				Capabilities::VIEW_REPORTS,
				Capabilities::SEND_EMAIL,
				Capabilities::MANAGE_AUTOMATIONS,
			),
			'stedica_crm_viewer'    => array(
				Capabilities::ACCESS,
				Capabilities::VIEW_ALL,
				Capabilities::VIEW_REPORTS,
			),
		);
	}

	/**
	 * Creates missing roles and makes every role's CRM capabilities match grants().
	 */
	public static function sync(): void {
		foreach ( self::grants() as $slug => $caps ) {
			$role = get_role( $slug );
			if ( null === $role ) {
				if ( 'administrator' === $slug ) {
					continue;
				}
				$role = add_role( $slug, self::ROLES[ $slug ], array( 'read' => true ) );
				if ( null === $role ) {
					continue;
				}
			}
			foreach ( Capabilities::all() as $cap ) {
				$should = in_array( $cap, $caps, true );
				if ( $should && ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				} elseif ( ! $should && $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Removes the CRM roles and every CRM capability from every role. Uninstall only.
	 */
	public static function remove_all(): void {
		foreach ( array_keys( self::ROLES ) as $slug ) {
			remove_role( $slug );
		}
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( Capabilities::all() as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}
}
