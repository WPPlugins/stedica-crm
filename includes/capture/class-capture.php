<?php
/**
 * The capture pipeline shared by every form.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Email\Optin;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Tracking;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own form entries table; entries are written once and read live.

/**
 * Turns a submission into a contact. The built-in form and every connected form plugin call
 * submit() with the values keyed by their own field keys; the form's mapping says where
 * each one goes.
 *
 * A public form can never overwrite what the CRM already knows: an existing contact (matched
 * by email) only gets values for fields that are empty. Joining a list needs the form's email
 * consent, and someone who unsubscribed stays unsubscribed.
 */
final class Capture {

	/**
	 * Processes a submission.
	 *
	 * @param array<string, mixed> $form    Form from Repo_Forms.
	 * @param array<string, mixed> $values  Field key => submitted value.
	 * @param array<string, mixed> $context page_url, gpc, attribution, validate (built-in forms),
	 *                                      answers (list of [label, answer] for the timeline) and
	 *                                      entry (id, url, plugin: the entry in the form plugin).
	 *                                      Since 1.19.0, remote (ip, user_agent, source) for a
	 *                                      submission sent from another site: consent records the
	 *                                      visitor's address and browser as that site saw them, the
	 *                                      request's own visitor, account and privacy signal are
	 *                                      ignored, and the contact's source is set when empty.
	 *                                      Its `wording`, when given, is what the visitor saw next
	 *                                      to the consent box on that site, recorded in place of
	 *                                      the form's own wording.
	 * @return array{contact_id: int|null, created: bool, confirmation: string}|WP_Error
	 */
	public static function submit( array $form, array $values, array $context = array() ) {
		$validate = ! empty( $context['validate'] );
		$remote   = is_array( $context['remote'] ?? null ) ? $context['remote'] : null;
		$ip       = null === $remote ? Consent::client_ip() : mb_substr( (string) ( $remote['ip'] ?? '' ), 0, 45 );
		$agent    = null === $remote ? Consent::user_agent() : mb_substr( sanitize_text_field( (string) ( $remote['user_agent'] ?? '' ) ), 0, 255 );
		$settings = Repo_Forms::settings_with_defaults( (array) $form['settings'] );
		$wording  = null !== $remote && '' !== trim( (string) ( $remote['wording'] ?? '' ) ) ? (string) $remote['wording'] : (string) $settings['consent']['wording'];
		$data     = array();
		$custom   = array();
		$notes    = array();
		$consent  = false;
		$builtin  = 'builtin' === ( $form['provider'] ?? '' );
		foreach ( (array) $form['fields'] as $field ) {
			$extra = $builtin && ! Field_Types::core( (string) $field['type'] );
			$type  = $extra ? Field_Types::get( (string) $field['type'] ) : null;
			if ( $extra && null === $type ) {
				// Its extension is off: the field is not on the page, so nothing is asked of it.
				continue;
			}
			$raw   = $values[ $field['key'] ] ?? null;
			$empty = null === $raw || '' === $raw || array() === $raw;
			if ( $validate && $field['required'] && $empty ) {
				return self::invalid(
					/* translators: %s: field label. */
					sprintf( __( 'Please fill in %s.', 'stedica-crm' ), $field['label'] )
				);
			}
			if ( $empty ) {
				continue;
			}
			if ( $validate && null !== $type && null !== $type['validate'] ) {
				$valid = call_user_func( $type['validate'], $raw, $field, $form );
				if ( is_wp_error( $valid ) ) {
					return self::invalid( $valid->get_error_message() );
				}
			}
			$target = (string) $field['target'];
			if ( 'consent' === $target ) {
				$consent = self::truthy( $raw );
				continue;
			}
			if ( 'none' === $target ) {
				continue;
			}
			$value = is_array( $raw ) ? implode( ', ', array_map( 'strval', $raw ) ) : (string) $raw;
			switch ( $target ) {
				case 'email':
					$email = strtolower( sanitize_email( $value ) );
					if ( ! is_email( $email ) ) {
						if ( $validate ) {
							return self::invalid( __( 'Please enter a valid email address.', 'stedica-crm' ) );
						}
						$notes[] = 'email';
						break;
					}
					$data['email'] = $email;
					break;
				case 'full_name':
					$parts              = preg_split( '/\s+/', trim( sanitize_text_field( $value ) ), 2 );
					$data['first_name'] = mb_substr( (string) ( $parts[0] ?? '' ), 0, 100 );
					$data['last_name']  = mb_substr( (string) ( $parts[1] ?? '' ), 0, 100 );
					break;
				case 'first_name':
				case 'last_name':
					$data[ $target ] = mb_substr( sanitize_text_field( $value ), 0, 100 );
					break;
				case 'phone':
					$data['phone'] = mb_substr( sanitize_text_field( $value ), 0, 50 );
					break;
				case 'job_title':
					$data['job_title'] = mb_substr( sanitize_text_field( $value ), 0, 150 );
					break;
				case 'company':
					$data['_company'] = mb_substr( sanitize_text_field( $value ), 0, 190 );
					break;
				default:
					if ( str_starts_with( $target, 'cf:' ) ) {
						$key      = substr( $target, 3 );
						$raw      = self::choice_value( $key, $raw );
						$prepared = Field_Values::prepare( 'contact', array( $key => $raw ) );
						if ( is_wp_error( $prepared ) ) {
							$notes[] = $key;
						} else {
							$custom[ $key ] = $raw;
						}
					}
			}
		}
		if ( '' !== $settings['consent']['purpose'] && array_key_exists( '_consent', $values ) ) {
			$consent = self::truthy( $values['_consent'] );
		}
		if ( $validate && $settings['consent']['required'] && ! $consent ) {
			return self::invalid( __( 'Please tick the box to agree before sending.', 'stedica-crm' ) );
		}
		if ( empty( $data['email'] ) && '' === trim( ( $data['first_name'] ?? '' ) . ( $data['last_name'] ?? '' ) ) ) {
			self::log( $form, null, 'rejected', $values, $context, 'no email or name' );
			return self::invalid( __( 'Please enter your email address.', 'stedica-crm' ) );
		}

		$everything = Scope::everything();
		$owner      = $settings['owner_id'] > 0 ? (int) $settings['owner_id'] : null;
		if ( isset( $data['_company'] ) ) {
			$company_id = Repo_Companies::id_by_name( $data['_company'] );
			if ( null === $company_id ) {
				$company    = Repo_Companies::create(
					array(
						'name'     => $data['_company'],
						'owner_id' => $owner,
					),
					$everything
				);
				$company_id = is_wp_error( $company ) ? null : (int) $company['id'];
			}
			$data['company_id'] = $company_id;
			unset( $data['_company'] );
		}

		$existing_id = empty( $data['email'] ) ? null : Repo_Contacts::id_by_email( $data['email'] );
		$created     = false;
		if ( null === $existing_id ) {
			Timeline::set_source( 'form' );
			$contact = Repo_Contacts::create(
				$data + array(
					'owner_id'        => $owner,
					'lifecycle_stage' => '' !== $settings['lifecycle_stage'] ? $settings['lifecycle_stage'] : Lifecycle::default_key(),
					'fields'          => $custom,
				),
				$everything
			);
			Timeline::set_source( 'manual' );
			if ( is_wp_error( $contact ) ) {
				self::log( $form, null, 'error', $values, $context, $contact->get_error_message() );
				return $contact;
			}
			$contact_id = (int) $contact['id'];
			$created    = true;
		} else {
			$contact_id = $existing_id;
			self::fill_empty( $contact_id, $data, $custom );
		}

		if ( null === $remote && is_user_logged_in() && ! empty( $data['email'] ) ) {
			// The account holder sent their own address: their account and contact are the same person.
			Repo_Contacts::link_account( get_current_user_id(), (string) $data['email'] );
		}
		foreach ( $settings['tag_ids'] as $tag_id ) {
			Repo_Tags::attach( array( $contact_id ), (int) $tag_id );
		}
		$purpose      = (string) $settings['consent']['purpose'];
		$state        = '' === $purpose ? array() : Consent::state( $contact_id );
		$objected     = in_array( 'objected', array_column( $state, 'status' ), true );
		$list_id      = (int) $settings['list_id'];
		$confirmation = '';
		// Double opt-in: consent and the subscription wait for the confirmation link, which
		// only the person can open, so it may also bring back someone who withdrew.
		$double = $consent && 'email' === $purpose && $list_id > 0 && ! $objected && Settings::get( 'email_double_opt_in' ) && 'subscribed' !== Repo_Lists::status( $contact_id, $list_id );
		if ( ! $double && $consent && '' !== $purpose && ( 'withdrawn' === ( $state[ $purpose ]['status'] ?? '' ) || $objected ) ) {
			// Anyone can type a person's email into a form, so a ticked box never overrides
			// their own withdrawal or objection (the import follows the same rule).
			$consent = false;
			$notes[] = 'consent kept withdrawn';
		}
		if ( $double ) {
			$confirmation = Optin::start( $contact_id, $list_id, (int) $form['id'], $wording );
		} elseif ( $consent && '' !== $purpose ) {
			Consent::record(
				$contact_id,
				$settings['consent']['purpose'],
				'granted',
				array(
					'source'     => 'form',
					'form_id'    => (int) $form['id'],
					'wording'    => $wording,
					'note'       => (string) ( $remote['note'] ?? '' ),
					'ip'         => $ip,
					'user_agent' => $agent,
				)
			);
			if ( $list_id > 0 && 'email' === $purpose ) {
				Repo_Lists::subscribe( array( $contact_id ), $list_id );
			}
		}
		if ( ! empty( $context['gpc'] ) || ( null === $remote && Consent::gpc_header() ) ) {
			$state = Consent::state( $contact_id )['ad_sharing']['status'] ?? '';
			if ( 'withdrawn' !== $state && 'objected' !== $state ) {
				Consent::record(
					$contact_id,
					'ad_sharing',
					'withdrawn',
					array(
						'source'     => 'gpc',
						'note'       => __( 'Global Privacy Control signal sent with a form.', 'stedica-crm' ),
						'ip'         => $ip,
						'user_agent' => $agent,
					)
				);
			}
		}

		// A request from another site carries that site's server or a stranger's browser, never this visitor.
		$linked = null === $remote && Tracking::link_current_visitor( $contact_id );
		if ( ! $linked && ! empty( $context['attribution'] ) && is_array( $context['attribution'] ) ) {
			$path  = (string) wp_parse_url( (string) ( $context['page_url'] ?? '' ), PHP_URL_PATH );
			$touch = Tracking::touch( $context['attribution'], '' === $path ? '/' : $path );
			if ( $touch ) {
				Tracking::apply_touch( $contact_id, $touch );
			}
		}
		if ( null !== $remote && '' !== (string) ( $remote['source'] ?? '' ) ) {
			// A contact the other site created is that site's lead, whatever its campaign.
			Repo_Contacts::set_source( $contact_id, (string) $remote['source'], ! $created );
		}

		$meta  = array(
			'form_id'  => (int) $form['id'],
			'provider' => (string) $form['provider'],
		);
		$entry = is_array( $context['entry'] ?? null ) ? $context['entry'] : array();
		if ( ! empty( $entry['id'] ) ) {
			$meta['entry_id'] = (int) $entry['id'];
			$entry_url        = esc_url_raw( (string) ( $entry['url'] ?? '' ), array( 'http', 'https' ) );
			// Only a link into this site's own admin.
			if ( '' !== $entry_url && str_starts_with( $entry_url, admin_url() ) ) {
				$meta['entry_url'] = $entry_url;
			}
		}
		$lines = array();
		foreach ( is_array( $context['answers'] ?? null ) ? array_slice( $context['answers'], 0, 50 ) : array() as $answer ) {
			if ( is_array( $answer ) && isset( $answer[0], $answer[1] ) && '' !== trim( (string) $answer[1] ) ) {
				/* translators: 1: question or field label, 2: the answer. */
				$lines[] = sprintf( __( '%1$s: %2$s', 'stedica-crm' ), sanitize_text_field( (string) $answer[0] ), sanitize_textarea_field( (string) $answer[1] ) );
			}
		}
		Repo_Activities::add(
			'contact',
			$contact_id,
			'form_submitted',
			array(
				'subject' => (string) $form['name'],
				'body'    => $lines ? implode( "\n", $lines ) : null,
				'meta'    => $meta,
				'user_id' => null,
			)
		);
		$detail = $notes ? 'ignored: ' . implode( ', ', $notes ) : '';
		if ( '' !== $confirmation ) {
			$detail = trim( $detail . '; confirmation email: ' . $confirmation, '; ' );
		}
		self::log( $form, $contact_id, 'accepted', $values, $context, $detail );
		Repo_Forms::count_submission( (int) $form['id'] );
		$context['values'] = self::run_values( $form, $values, $context );

		/**
		 * Fires after a form submission becomes (or updates) a contact.
		 *
		 * @param int                  $contact_id Contact.
		 * @param array<string, mixed> $form       Form.
		 * @param bool                 $created    Whether the contact is new.
		 * @param array<string, mixed> $context    Since 1.13.0: what came with the submission, such as
		 *                                         entry (id, url, plugin) for an entry stored by the
		 *                                         form plugin. Since 1.18.0, `values`: the submitted
		 *                                         values that go into automation runs (run_values()).
		 */
		do_action( 'stedica_crm_form_submitted', $contact_id, $form, $created, $context );

		return array(
			'contact_id'   => $contact_id,
			'created'      => $created,
			'confirmation' => $confirmation,
		);
	}

	/**
	 * The submitted values that go into the runs this submission starts: fields of an
	 * extension type marked `context`, and whatever the `stedica_crm_form_run_values` filter
	 * adds (a connected form's adapter, for example). Short text only, at most 20.
	 *
	 * @param array<string, mixed> $form    Form.
	 * @param array<string, mixed> $values  Field key => submitted value.
	 * @param array<string, mixed> $context What came with the submission.
	 * @return array<string, string>
	 */
	private static function run_values( array $form, array $values, array $context ): array {
		$out = array();
		if ( 'builtin' === ( $form['provider'] ?? '' ) ) {
			foreach ( (array) $form['fields'] as $field ) {
				$type = Field_Types::core( (string) $field['type'] ) ? null : Field_Types::get( (string) $field['type'] );
				$raw  = $values[ $field['key'] ] ?? null;
				if ( null !== $type && $type['context'] && is_scalar( $raw ) && '' !== (string) $raw ) {
					$out[ (string) $field['key'] ] = (string) $raw;
				}
			}
		}
		/**
		 * Filters the submitted values that go into automation runs, as `values.<key>`.
		 *
		 * @since 1.18.0
		 *
		 * @param array<string, mixed>  $out     Key => value; only short text is kept.
		 * @param array<string, mixed>  $form    Form.
		 * @param array<string, mixed>  $values  Field key => submitted value.
		 * @param array<string, mixed>  $context What came with the submission.
		 */
		$out   = apply_filters( 'stedica_crm_form_run_values', $out, $form, $values, $context );
		$clean = array();
		foreach ( (array) $out as $key => $value ) {
			if ( count( $clean ) >= 20 ) {
				break;
			}
			if ( is_scalar( $value ) && 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,60}$/', (string) $key ) ) {
				$clean[ (string) $key ] = mb_substr( sanitize_text_field( (string) $value ), 0, 200 );
			}
		}
		return $clean;
	}

	/**
	 * A form's recent entries.
	 *
	 * @param int $form_id Form.
	 * @param int $limit   Entries.
	 * @return list<array<string, mixed>>
	 */
	public static function entries( int $form_id, int $limit = 50 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE form_id = %d ORDER BY created_at DESC, id DESC LIMIT %d', Schema::table( 'form_entries' ), $form_id, $limit ), ARRAY_A );
		return array_map( array( self::class, 'entry_row' ), (array) $rows );
	}

	/**
	 * A contact's entries, for the personal-data export.
	 *
	 * @param int $contact_id Contact.
	 * @return list<array<string, mixed>>
	 */
	public static function entries_for_contact( int $contact_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY created_at DESC LIMIT 500', Schema::table( 'form_entries' ), $contact_id ), ARRAY_A );
		return array_map( array( self::class, 'entry_row' ), (array) $rows );
	}

	/**
	 * Deletes a contact's entries (the contact was deleted or erased).
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'form_entries' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Deletes entries that never reached a contact (refused or failed) after 90 days. They
	 * can hold what someone typed, and with no contact no erasure request could find them.
	 */
	public static function purge_entries(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE contact_id IS NULL AND created_at < %s', Schema::table( 'form_entries' ), gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Takes the values of password fields out of entries already logged. Before 1.18.1 the
	 * entries of connected forms kept them. A password field is known by its type in the
	 * form's fields; log() keyed each value by the field's label, or its key without one.
	 *
	 * @since 1.18.1
	 */
	public static function forget_logged_passwords(): void {
		global $wpdb;
		$entries = Schema::table( 'form_entries' );
		$forms   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, fields FROM %i WHERE provider <> %s', Schema::table( 'forms' ), 'builtin' ), ARRAY_A );
		foreach ( $forms as $form ) {
			$secret = array();
			$fields = json_decode( (string) $form['fields'], true );
			foreach ( is_array( $fields ) ? $fields : array() as $field ) {
				if ( is_array( $field ) && in_array( strtolower( (string) ( $field['type'] ?? '' ) ), Provider::SECRET_TYPES, true ) ) {
					$secret[ (string) ( $field['key'] ?? '' ) ]   = true;
					$secret[ (string) ( $field['label'] ?? '' ) ] = true;
				}
			}
			unset( $secret[''] );
			if ( ! $secret ) {
				continue;
			}
			$after = 0;
			do {
				$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, data FROM %i WHERE form_id = %d AND id > %d ORDER BY id LIMIT 500', $entries, (int) $form['id'], $after ), ARRAY_A );
				$batch = count( $rows );
				foreach ( $rows as $row ) {
					$after = (int) $row['id'];
					$data  = json_decode( (string) $row['data'], true );
					if ( ! is_array( $data ) ) {
						continue;
					}
					$kept = array_diff_key( $data, $secret );
					if ( count( $kept ) < count( $data ) ) {
						$wpdb->update( $entries, array( 'data' => (string) wp_json_encode( (object) $kept ) ), array( 'id' => $after ), array( '%s' ), array( '%d' ) );
					}
				}
			} while ( 500 === $batch );
		}
	}

	/**
	 * Moves a merged contact's entries to the surviving contact.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'form_entries' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Gives an existing contact the submitted values for fields it has no value for.
	 *
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $data       Core values.
	 * @param array<string, mixed> $custom     Custom field key => value.
	 */
	private static function fill_empty( int $contact_id, array $data, array $custom ): void {
		$everything = Scope::everything();
		$contact    = Repo_Contacts::find( $contact_id, $everything );
		if ( null === $contact ) {
			return;
		}
		$changes = array();
		foreach ( $data as $key => $value ) {
			if ( 'email' !== $key && ( null === ( $contact[ $key ] ?? null ) || '' === $contact[ $key ] ) && '' !== $value && null !== $value ) {
				$changes[ $key ] = $value;
			}
		}
		$stored = Field_Values::for_objects( 'contact', array( $contact_id ) )[ $contact_id ] ?? array();
		$fields = array();
		foreach ( $custom as $key => $value ) {
			$current = $stored[ $key ] ?? null;
			if ( null === $current || '' === $current || array() === $current ) {
				$fields[ $key ] = $value;
			}
		}
		if ( $fields ) {
			$changes['fields'] = $fields;
		}
		if ( $changes ) {
			Repo_Contacts::update( $contact_id, $changes, (int) $contact['version'], $everything );
		}
	}

	/**
	 * Stores an entry. Values are kept as submitted, by field label, so the site owner can
	 * see what came in; consent wording is not repeated here (the ledger has it).
	 *
	 * @param array<string, mixed> $form       Form.
	 * @param int|null             $contact_id Contact.
	 * @param string               $outcome    accepted, rejected or error.
	 * @param array<string, mixed> $values     Submitted values.
	 * @param array<string, mixed> $context    page_url.
	 * @param string               $message    Note.
	 */
	private static function log( array $form, ?int $contact_id, string $outcome, array $values, array $context, string $message ): void {
		global $wpdb;
		$labels = array_column( (array) $form['fields'], 'label', 'key' );
		$data   = array();
		foreach ( $values as $key => $value ) {
			if ( '_' === substr( (string) $key, 0, 1 ) ) {
				continue;
			}
			$label          = '' !== (string) ( $labels[ $key ] ?? '' ) ? (string) $labels[ $key ] : (string) $key;
			$data[ $label ] = mb_substr( is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value, 0, 2000 );
		}
		$wpdb->insert(
			Schema::table( 'form_entries' ),
			array(
				'form_id'    => (int) $form['id'],
				'contact_id' => $contact_id,
				'outcome'    => $outcome,
				'data'       => (string) wp_json_encode( $data ),
				// Without its query string, which can carry emails or tokens from links.
				'page_url'   => mb_substr( esc_url_raw( strtok( (string) ( $context['page_url'] ?? '' ), '?#' ) ), 0, 255 ),
				'message'    => mb_substr( $message, 0, 255 ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Casts an entry row.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function entry_row( array $row ): array {
		$data = json_decode( (string) $row['data'], true );
		return array(
			'id'         => (int) $row['id'],
			'form_id'    => (int) $row['form_id'],
			'contact_id' => null === $row['contact_id'] ? null : (int) $row['contact_id'],
			'outcome'    => (string) $row['outcome'],
			'data'       => is_array( $data ) ? $data : array(),
			'page_url'   => (string) $row['page_url'],
			'message'    => (string) $row['message'],
			'created_at' => (string) $row['created_at'],
		);
	}

	/**
	 * A form's answer for a contact choice field, as the option's stored value: a form's options
	 * are the words visitors see ("11-50", "Pro"), and the field keeps a value for each ("11_50",
	 * "pro"). An answer that is neither stays as it was, for Field_Values to refuse.
	 *
	 * @param string $key Contact field key.
	 * @param mixed  $raw Submitted answer.
	 * @return mixed
	 */
	private static function choice_value( string $key, $raw ) {
		$field = Repo_Fields::by_key( 'contact' )[ $key ] ?? null;
		if ( null === $field || ! in_array( $field['type'], array( 'select', 'multiselect' ), true ) ) {
			return $raw;
		}
		$by = array();
		foreach ( (array) $field['options'] as $option ) {
			$by[ mb_strtolower( (string) $option['label'] ) ] = (string) $option['value'];
			$by[ mb_strtolower( (string) $option['value'] ) ] = (string) $option['value'];
		}
		$one = static fn( $part ) => is_scalar( $part ) ? ( $by[ mb_strtolower( trim( (string) $part ) ) ] ?? $part ) : $part;
		return is_array( $raw ) ? array_map( $one, $raw ) : $one( $raw );
	}

	/**
	 * Whether a checkbox-like value means yes.
	 *
	 * @param mixed $value Submitted value.
	 */
	private static function truthy( $value ): bool {
		if ( is_array( $value ) ) {
			return (bool) array_filter( $value, static fn( $item ) => '' !== (string) $item );
		}
		return ! in_array( strtolower( trim( (string) $value ) ), array( '', '0', 'false', 'no', 'off' ), true );
	}

	/**
	 * A 400 error people see under the form.
	 *
	 * @param string $message Message.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'stedica_crm_form_invalid', $message, array( 'status' => 400 ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
