<?php
/**
 * Capabilities and how records map onto them.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Primitive capabilities are granted to roles. The three record capabilities are meta
 * capabilities: `current_user_can( Capabilities::EDIT_RECORD, $owner_id )` maps to the
 * primitive one only when the user may see that owner's records.
 *
 * Visibility: users with VIEW_ALL see every record; everyone else sees records they
 * own and unowned ones (the shared pool).
 */
final class Capabilities {

	public const ACCESS          = 'stedica_crm_access';
	public const VIEW_ALL        = 'stedica_crm_view_all';
	public const EDIT_RECORDS    = 'stedica_crm_edit_records';
	public const DELETE_RECORDS  = 'stedica_crm_delete_records';
	public const IMPORT          = 'stedica_crm_import';
	public const EXPORT          = 'stedica_crm_export';
	public const VIEW_REPORTS    = 'stedica_crm_view_reports';
	public const VIEW_AUDIT      = 'stedica_crm_view_audit_log';
	public const MANAGE_SETTINGS = 'stedica_crm_manage_settings';
	public const SEND_EMAIL      = 'stedica_crm_send_email';

	public const MANAGE_AUTOMATIONS = 'stedica_crm_manage_automations';

	public const VIEW_RECORD   = 'stedica_crm_view_record';
	public const EDIT_RECORD   = 'stedica_crm_edit_record';
	public const DELETE_RECORD = 'stedica_crm_delete_record';

	/**
	 * Every primitive capability.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::ACCESS,
			self::VIEW_ALL,
			self::EDIT_RECORDS,
			self::DELETE_RECORDS,
			self::IMPORT,
			self::EXPORT,
			self::VIEW_REPORTS,
			self::VIEW_AUDIT,
			self::MANAGE_SETTINGS,
			self::SEND_EMAIL,
			self::MANAGE_AUTOMATIONS,
		);
	}

	/**
	 * Hooks the meta-capability mapping.
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
	}

	/**
	 * Maps a record capability to its primitive one, or to do_not_allow when the record
	 * belongs to someone whose records this user may not see.
	 *
	 * @param string[] $caps    Primitive capabilities WordPress would check.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param mixed[]  $args    For record capabilities, [ owner_id|null ].
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		$primitive = array(
			self::VIEW_RECORD   => self::ACCESS,
			self::EDIT_RECORD   => self::EDIT_RECORDS,
			self::DELETE_RECORD => self::DELETE_RECORDS,
		);
		if ( ! isset( $primitive[ $cap ] ) ) {
			return $caps;
		}
		$owner_id = isset( $args[0] ) ? (int) $args[0] : 0;
		if ( ! self::can_see_owner( (int) $user_id, $owner_id ) ) {
			return array( 'do_not_allow' );
		}
		return array( $primitive[ $cap ] );
	}

	/**
	 * Whether a user may see records with this owner.
	 *
	 * @param int $user_id  User.
	 * @param int $owner_id Record owner, 0 for unowned.
	 */
	public static function can_see_owner( int $user_id, int $owner_id ): bool {
		return 0 === $owner_id || $owner_id === $user_id || user_can( $user_id, self::VIEW_ALL );
	}
}
