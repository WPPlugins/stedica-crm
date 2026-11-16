<?php
/**
 * Which records a query may return.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Every repository read takes a Scope, so visibility is enforced where the data is read
 * rather than in the screens that show it.
 */
final class Scope {

	/**
	 * Constructor.
	 *
	 * @param int|null $owner_id Null to see everything; otherwise the user whose own and
	 *                           unowned records are visible.
	 */
	private function __construct( public readonly ?int $owner_id ) {}

	/**
	 * Unrestricted, for system work such as uninstall and migrations.
	 */
	public static function everything(): self {
		return new self( null );
	}

	/**
	 * What a user may see.
	 *
	 * @param int $user_id User.
	 */
	public static function for_user( int $user_id ): self {
		return user_can( $user_id, Capabilities::VIEW_ALL ) ? new self( null ) : new self( $user_id );
	}

	/**
	 * What the current user may see.
	 */
	public static function current(): self {
		return self::for_user( get_current_user_id() );
	}

	/**
	 * Whether a record with this owner is inside the scope.
	 *
	 * @param int|null $owner_id Record owner.
	 */
	public function allows( ?int $owner_id ): bool {
		return null === $this->owner_id || null === $owner_id || 0 === $owner_id || $owner_id === $this->owner_id;
	}

	/**
	 * A WHERE fragment with its prepare() arguments, or an empty fragment when unrestricted.
	 *
	 * @param string $column Owner column.
	 * @return array{0: string, 1: list<int|string>}
	 */
	public function where( string $column = 'owner_id' ): array {
		if ( null === $this->owner_id ) {
			return array( '', array() );
		}
		return array( ' AND (%i = %d OR %i IS NULL)', array( $column, $this->owner_id, $column ) );
	}
}
