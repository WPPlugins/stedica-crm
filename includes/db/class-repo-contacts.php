<?php
/**
 * Contacts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Capture\Capture;
use Stedica\CRM\Commerce\Carts;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Commerce\Orders;
use Stedica\CRM\Integrations\Integrations;
use Stedica\CRM\Mail\Inbox;
use Stedica\CRM\Quality\Duplicates;
use Stedica\CRM\Quality\Quality;
use Stedica\CRM\Portal\Portal;
use Stedica\CRM\Portal\Portal_Files;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Scoring\Email_Type;
use Stedica\CRM\Scoring\Engine;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Tracking;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * People. An email address is optional but unique, and stored lowercased.
 */
final class Repo_Contacts extends Repository {

	public const STATUSES = array( 'active', 'archived' );

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'contacts';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'contact';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'first_name'         => '%s',
			'last_name'          => '%s',
			'email'              => '%s',
			'phone'              => '%s',
			'job_title'          => '%s',
			'company_id'         => '%d',
			'owner_id'           => '%d',
			'lifecycle_stage'    => '%s',
			'status'             => '%s',
			'email_type'         => '%s',
			'quality'            => '%s',
			'quality_checked_at' => '%s',
			'name_key'           => '%s',
			'phone_key'          => '%s',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'id', 'first_name', 'last_name', 'email', 'lifecycle_stage', 'created_at', 'updated_at', 'last_seen_at', 'fit_score', 'engagement_score', 'grade', 'orders_count', 'total_spent', 'last_order_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'owner_id', 'company_id', 'lifecycle_stage', 'status' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'first_name', 'last_name', 'email', 'phone' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'company_id', 'wp_user_id', 'fit_score', 'engagement_score', 'orders_count' ) );
	}

	/**
	 * Adds the display name.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record         = parent::hydrate( $row );
		$name           = trim( ( $record['first_name'] ?? '' ) . ' ' . ( $record['last_name'] ?? '' ) );
		$record['name'] = '' !== $name ? $name : (string) ( $record['email'] ?? '' );
		return $record;
	}

	/**
	 * Validates and normalises a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current record, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		$out = array();

		foreach ( array(
			'first_name' => 100,
			'last_name'  => 100,
			'phone'      => 50,
			'job_title'  => 150,
		) as $key => $max ) {
			if ( array_key_exists( $key, $data ) ) {
				$out[ $key ] = mb_substr( sanitize_text_field( (string) $data[ $key ] ), 0, $max );
			}
		}

		if ( array_key_exists( 'email', $data ) ) {
			$email             = strtolower( trim( (string) $data['email'] ) );
			$out['email_type'] = Email_Type::classify( $email );
			if ( '' === $email ) {
				$out['email'] = null;
			} elseif ( ! is_email( $email ) ) {
				return new WP_Error( 'stedica_crm_invalid_email', __( 'Enter a valid email address.', 'stedica-crm' ), array( 'status' => 400 ) );
			} else {
				$owner_of_email = self::id_by_email( $email );
				if ( null !== $owner_of_email && ( null === $existing || $owner_of_email !== $existing['id'] ) ) {
					return new WP_Error( 'stedica_crm_duplicate_email', __( 'Another contact already uses this email address.', 'stedica-crm' ), array( 'status' => 409 ) );
				}
				$out['email'] = sanitize_email( $email );
			}
		}

		if ( array_key_exists( 'company_id', $data ) ) {
			$company_id = (int) $data['company_id'];
			if ( $company_id > 0 && null === Repo_Companies::find( $company_id, $scope ) ) {
				return new WP_Error( 'stedica_crm_invalid_company', __( 'That company does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['company_id'] = $company_id > 0 ? $company_id : null;
		}

		if ( array_key_exists( 'owner_id', $data ) ) {
			$owner_id = (int) $data['owner_id'];
			if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
				return new WP_Error( 'stedica_crm_invalid_owner', __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['owner_id'] = $owner_id > 0 ? $owner_id : null;
		}

		if ( null === $existing && ! array_key_exists( 'lifecycle_stage', $data ) ) {
			$out['lifecycle_stage'] = Lifecycle::default_key();
		}
		if ( array_key_exists( 'lifecycle_stage', $data ) ) {
			$stage = (string) $data['lifecycle_stage'];
			if ( ! in_array( $stage, Lifecycle::keys(), true ) ) {
				return new WP_Error( 'stedica_crm_invalid_stage', __( 'Choose a lifecycle stage from the list.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['lifecycle_stage'] = $stage;
		}

		if ( array_key_exists( 'status', $data ) ) {
			if ( ! in_array( $data['status'], self::STATUSES, true ) ) {
				return new WP_Error( 'stedica_crm_invalid_status', __( 'Choose a valid status.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['status'] = $data['status'];
		}

		$merged = array_merge( $existing ?? array(), $out );
		if ( '' === trim( ( $merged['first_name'] ?? '' ) . ( $merged['last_name'] ?? '' ) . ( $merged['email'] ?? '' ) ) ) {
			return new WP_Error( 'stedica_crm_empty_contact', __( 'A contact needs a name or an email address.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( null === $existing || array_intersect( array( 'first_name', 'last_name', 'email', 'phone' ), array_keys( $out ) ) ) {
			$out = array_merge( $out, self::quality_fields( $merged, $existing ) );
		}

		return $out;
	}

	/**
	 * The data-quality flags and duplicate keys for a contact's details. The mail-domain
	 * check needs DNS, so it is left to the background job when the email changed; otherwise
	 * its last answer stands.
	 *
	 * @param array<string, mixed>      $merged   The contact as it will be.
	 * @param array<string, mixed>|null $existing The contact as it was.
	 * @return array<string, string|null>
	 */
	public static function quality_fields( array $merged, ?array $existing ): array {
		$same_email = null !== $existing && ( $existing['email'] ?? null ) === ( $merged['email'] ?? null ) && null !== ( $existing['quality_checked_at'] ?? null );
		$takes_mail = $same_email && in_array( 'email_no_mx', Quality::decode( (string) ( $existing['quality'] ?? '' ) ), true ) ? false : null;
		$fields     = array(
			'quality'   => Quality::encode( Quality::flags( $merged, $takes_mail ) ),
			'name_key'  => Quality::name_key( (string) ( $merged['first_name'] ?? '' ), (string) ( $merged['last_name'] ?? '' ) ),
			'phone_key' => Quality::phone_key( (string) ( $merged['phone'] ?? '' ) ),
		);
		if ( ! $same_email ) {
			$fields['quality_checked_at'] = null;
		}
		return $fields;
	}

	/**
	 * Custom field values (`fields`) and the full tag set (`tag_ids`) sent with a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current record, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare_related( array $data, ?array $existing, Scope $scope ) {
		$related = array();
		if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
			$fields = Field_Values::prepare( 'contact', $data['fields'] );
			if ( is_wp_error( $fields ) ) {
				return $fields;
			}
			$related['fields'] = $fields;
		}
		if ( array_key_exists( 'tag_ids', $data ) ) {
			$tag_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $data['tag_ids'] ) ) ) );
			if ( ! Repo_Tags::all_exist( $tag_ids ) ) {
				return new WP_Error( 'stedica_crm_invalid_tag', __( 'One of those tags no longer exists.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$related['tag_ids'] = $tag_ids;
		}
		return $related;
	}

	/**
	 * Which related values would change.
	 *
	 * @param int                  $id      Contact id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 * @return list<string>
	 */
	protected static function changed_related( int $id, array $related ): array {
		$changed = array();
		if ( isset( $related['fields'] ) ) {
			foreach ( Field_Values::changed( 'contact', $id, $related['fields'] ) as $key ) {
				$changed[] = 'cf:' . $key;
			}
		}
		if ( isset( $related['tag_ids'] ) ) {
			$current = array_column( Repo_Tags::for_contacts( array( $id ) )[ $id ] ?? array(), 'id' );
			sort( $current );
			$next = $related['tag_ids'];
			sort( $next );
			if ( $current !== $next ) {
				$changed[] = 'tags';
			}
		}
		return $changed;
	}

	/**
	 * Stores related values.
	 *
	 * @param int                  $id      Contact id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 */
	protected static function write_related( int $id, array $related ): void {
		if ( isset( $related['fields'] ) ) {
			Field_Values::save( 'contact', $id, $related['fields'] );
		}
		if ( isset( $related['tag_ids'] ) ) {
			Repo_Tags::set_for_contact( $id, $related['tag_ids'] );
		}
	}

	/**
	 * Deletes everything about a deleted contact: field values, tags, list memberships,
	 * timeline and tasks. Unsubscribe records go too: the person no longer exists here.
	 *
	 * @param int $id Contact id.
	 */
	protected static function after_delete( int $id ): void {
		Field_Values::delete_object( 'contact', $id );
		Repo_Tags::delete_for_contact( $id );
		Repo_Lists::delete_for_contact( $id );
		Repo_Activities::delete_for( 'contact', $id );
		Repo_Tasks::delete_for_contact( $id );
		Repo_Deals::forget_contact( $id );
		Repo_Documents::forget_contact( $id );
		Portal_Files::delete_for_contact( $id );
		Portal::forget_contact( $id );
		Consent::delete_for_contact( $id );
		Capture::forget_contact( $id );
		Tracking::forget_contact( $id );
		Engine::forget_contact( $id );
		Orders::forget_contact( $id );
		Carts::forget_contact( $id );
		Integrations::forget_contact( $id );
		Sends::forget( $id );
		Inbox::forget_contact( $id );
		Duplicates::forget_contact( $id );
	}

	/**
	 * Merges one contact into another. The surviving contact keeps every value it has;
	 * empty ones are filled from the merged contact. Tags, lists (an unsubscribe on either
	 * side wins), custom fields, timeline and tasks move over; then the merged contact is
	 * deleted.
	 *
	 * @param int   $keep_id Contact that survives.
	 * @param int   $drop_id Contact merged into it.
	 * @param Scope $scope   The merger's scope; both contacts must be inside it.
	 * @return array<string, mixed>|WP_Error The surviving contact.
	 */
	public static function merge( int $keep_id, int $drop_id, Scope $scope ) {
		global $wpdb;
		if ( $keep_id === $drop_id ) {
			return new WP_Error( 'stedica_crm_merge_same', __( 'Choose two different contacts to merge.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$keep = self::find( $keep_id, $scope );
		$drop = self::find( $drop_id, $scope );
		if ( null === $keep || null === $drop ) {
			return self::not_found();
		}

		$fill = array();
		foreach ( array( 'first_name', 'last_name', 'phone', 'job_title', 'company_id', 'owner_id', 'email' ) as $column ) {
			$empty = null === $keep[ $column ] || '' === $keep[ $column ];
			if ( $empty && null !== $drop[ $column ] && '' !== $drop[ $column ] ) {
				$fill[ $column ] = $drop[ $column ];
			}
		}

		Audit::mute( true );
		Field_Values::fill_missing( 'contact', $drop_id, $keep_id );
		Repo_Tags::merge( $drop_id, $keep_id );
		Repo_Lists::merge( $drop_id, $keep_id );
		Repo_Activities::reassign( 'contact', $drop_id, $keep_id );
		Repo_Tasks::relink( 'contact_id', $drop_id, $keep_id );
		Repo_Deals::merge_contact( $drop_id, $keep_id );
		Repo_Documents::merge_contact( $drop_id, $keep_id );
		Portal_Files::merge( $drop_id, $keep_id );
		Portal::merge_contact( $drop_id, $keep_id );
		Consent::merge( $drop_id, $keep_id );
		Capture::merge_contact( $drop_id, $keep_id );
		Tracking::merge_contact( $drop_id, $keep_id );
		Carts::merge_contact( $drop_id, $keep_id );
		Sends::merge( $drop_id, $keep_id );
		Orders::merge_contact( $drop_id, $keep_id );
		Integrations::merge_contact( $drop_id, $keep_id );
		Engine::merge_contact( $drop_id, $keep_id );
		Inbox::merge_contact( $drop_id, $keep_id );
		Duplicates::forget_contact( $drop_id );
		// The email is unique: free it before copying it across.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Merge on the plugin's own table; the cache group is invalidated below.
		$wpdb->delete( self::table(), array( 'id' => $drop_id ), array( '%d' ) );
		if ( $fill ) {
			$fill               = array_merge( $fill, self::quality_fields( array_merge( $keep, $fill ), $keep ) );
			$fill['updated_at'] = current_time( 'mysql', true );
			$fill['version']    = $keep['version'] + 1;
			$wpdb->update( self::table(), $fill, array( 'id' => $keep_id ), self::formats( $fill ), array( '%d' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		Audit::mute( false );
		wp_cache_set_last_changed( self::cache_group() );

		Repo_Activities::add( 'contact', $keep_id, 'merged', array( 'meta' => array( 'merged_id' => $drop_id ) ) );
		Audit::record(
			'merged',
			'contact',
			$keep_id,
			array(
				'merged_id' => $drop_id,
				'fields'    => array_keys( array_diff_key( $fill, array_flip( array( 'updated_at', 'version', 'quality', 'quality_checked_at', 'name_key', 'phone_key' ) ) ) ),
			)
		);

		/**
		 * Fires after one contact is merged into another. Extensions holding data about the
		 * merged contact move it here.
		 *
		 * @param int $keep_id Surviving contact.
		 * @param int $drop_id Merged (deleted) contact.
		 */
		do_action( 'stedica_crm_contact_merged', $keep_id, $drop_id );

		return self::find( $keep_id, Scope::everything() ) ?? self::not_found();
	}

	/**
	 * The id of the contact using an email address, across all owners.
	 *
	 * @param string $email Lowercased email.
	 */
	public static function id_by_email( string $email ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uniqueness check; a cached answer could allow a duplicate.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE email = %s', self::table(), $email ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Links a site account to the contact with the account's email, when neither is linked.
	 * Restricted content trusts this link, so it is made only where the address is proven:
	 * on registration (WordPress and WooCommerce email a link to set the password), and when
	 * the account holder sends a form or places an order with that same address. Never from
	 * an email alone: an account's address can be changed to anyone's.
	 *
	 * @param int    $user_id Account.
	 * @param string $email   The address the account holder used; empty on registration.
	 */
	public static function link_account( int $user_id, string $email = '' ): bool {
		global $wpdb;
		$user = get_userdata( $user_id );
		if ( false === $user || '' === (string) $user->user_email ) {
			return false;
		}
		$address = strtolower( trim( (string) $user->user_email ) );
		if ( '' !== $email && strtolower( trim( $email ) ) !== $address ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live link check and write; the cache group is invalidated below.
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id = %d', self::table(), $user_id ) ) ) {
			return false;
		}
		$linked = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET wp_user_id = %d WHERE email = %s AND wp_user_id IS NULL', self::table(), $user_id, $address ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $linked > 0 ) {
			wp_cache_set_last_changed( self::cache_group() );
		}
		return $linked > 0;
	}

	/**
	 * Sets where a contact came from, such as a connected site's name, shown in the Lead
	 * sources report and usable in segments. With $only_if_empty, a source already set (by
	 * website activity or an earlier site) stays.
	 *
	 * @since 1.19.0
	 * @param int    $id            Contact.
	 * @param string $source        Source, cut to 100 characters.
	 * @param bool   $only_if_empty Keep a source already set.
	 */
	public static function set_source( int $id, string $source, bool $only_if_empty = true ): bool {
		global $wpdb;
		$source = mb_substr( sanitize_text_field( $source ), 0, 100 );
		if ( '' === $source ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One column write; the cache group is invalidated below.
		$changed = $only_if_empty
			? (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET source = %s WHERE id = %d AND source = ''", self::table(), $source, $id ) )
			: (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET source = %s WHERE id = %d', self::table(), $source, $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $changed > 0 ) {
			wp_cache_set_last_changed( self::cache_group() );
		}
		return $changed > 0;
	}

	/**
	 * The contact linked to an account, if any.
	 *
	 * @param int $user_id Account.
	 */
	public static function id_for_user( int $user_id ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live check before linking; a cached answer could link one account to two contacts.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id = %d ORDER BY id ASC LIMIT 1', self::table(), $user_id ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Links an account to a contact that staff confirmed is the account holder's. Any other
	 * contact linked to the account is unlinked, so one account never has two contacts.
	 *
	 * @param int $contact_id Contact.
	 * @param int $user_id    Account.
	 */
	public static function set_account( int $contact_id, int $user_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Link write on the plugin's own table; the cache group is invalidated below.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET wp_user_id = NULL WHERE wp_user_id = %d AND id <> %d', self::table(), $user_id, $contact_id ) );
		$wpdb->update( self::table(), array( 'wp_user_id' => $user_id ), array( 'id' => $contact_id ), array( '%d' ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * A deleted account: its contact keeps everything but the link.
	 *
	 * @param int $user_id Account.
	 */
	public static function unlink_account( int $user_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Link write on the plugin's own table; the cache group is invalidated below.
		if ( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET wp_user_id = NULL WHERE wp_user_id = %d', self::table(), $user_id ) ) ) {
			wp_cache_set_last_changed( self::cache_group() );
		}
	}

	/**
	 * A new account: link it to its contact (`user_register`).
	 *
	 * @param int $user_id Account.
	 */
	public static function on_user_register( $user_id ): void {
		self::link_account( (int) $user_id );
	}

	/**
	 * Migration step 7: links existing accounts to the contacts that share their email, once.
	 * Earlier versions matched by email at every page view instead.
	 */
	public static function link_existing_accounts(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration over the plugin's own table.
		$pairs = $wpdb->get_results( $wpdb->prepare( 'SELECT c.id AS contact_id, u.ID AS user_id FROM %i AS c INNER JOIN %i AS u ON LOWER(u.user_email) = c.email WHERE c.wp_user_id IS NULL', self::table(), $wpdb->users ), ARRAY_A );
		$taken = array_flip( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT wp_user_id FROM %i WHERE wp_user_id IS NOT NULL', self::table() ) ) ) );
		foreach ( (array) $pairs as $pair ) {
			$user_id = (int) $pair['user_id'];
			if ( isset( $taken[ $user_id ] ) ) {
				continue;
			}
			$wpdb->update( self::table(), array( 'wp_user_id' => $user_id ), array( 'id' => (int) $pair['contact_id'] ), array( '%d' ), array( '%d' ) );
			$taken[ $user_id ] = true;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}
}
