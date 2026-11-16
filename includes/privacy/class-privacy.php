<?php
/**
 * WordPress privacy tools: export and erase a person's CRM data.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Privacy;

use Stedica\CRM\Automation\Runs;
use Stedica\CRM\Capture\Capture;
use Stedica\CRM\Commerce\Carts;
use Stedica\CRM\Commerce\Orders;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Repo_Documents;
use Stedica\CRM\Documents\Money;
use Stedica\CRM\Portal\Portal_Files;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Repo_Tasks;
use Stedica\CRM\Email\Connections;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Email\Suppressions;
use Stedica\CRM\Scoring\Engine;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into Tools → Export Personal Data and Erase Personal Data, so a request made
 * through WordPress covers the CRM too. The export includes everything held about the
 * person, sensitive fields, the timeline, quotes, invoices and shared files included: it is
 * their own data. Erasing deletes the contact and everything attached to it (portal files
 * and access too), and their quotes and draft invoices; issued invoices are legal records
 * and stay, with the billing details printed on them.
 */
final class Privacy {

	/**
	 * Hooks the exporter, the eraser and the suggested policy text.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy_text' ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function exporters( $exporters ): array {
		$exporters['stedica-crm'] = array(
			'exporter_friendly_name' => __( 'Stedica CRM', 'stedica-crm' ),
			'callback'               => array( self::class, 'export' ),
		);
		return (array) $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function erasers( $erasers ): array {
		$erasers['stedica-crm'] = array(
			'eraser_friendly_name' => __( 'Stedica CRM', 'stedica-crm' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return (array) $erasers;
	}

	/**
	 * Everything the CRM holds about an email address. WordPress calls this page by page
	 * until done: the first page has everything, later ones the rest of the timeline.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$id   = Repo_Contacts::id_by_email( strtolower( trim( (string) $email ) ) );
		$page = max( 1, (int) $page );
		if ( null !== $id && $page > 1 ) {
			return self::timeline_export( $id, $page );
		}
		if ( null === $id ) {
			// A shopper who left a cart may not be a contact.
			return array(
				'data' => array_merge( self::carts_export( Carts::for_contact( 0, (string) $email ) ), self::emails_export( Sends::export( 0, (string) $email ) ), self::documents_export( null, (string) $email ) ),
				'done' => true,
			);
		}
		$scope   = Scope::everything();
		$contact = (array) Repo_Contacts::find( $id, $scope );
		$stages  = array_column( Lifecycle::stages(), 'label', 'value' );
		$company = Repo_Companies::names( array( (int) $contact['company_id'] ), $scope )[ (int) $contact['company_id'] ] ?? '';
		$values  = Field_Values::for_objects( 'contact', array( $id ) )[ $id ] ?? array();

		$details = array(
			array(
				'name'  => __( 'First name', 'stedica-crm' ),
				'value' => $contact['first_name'],
			),
			array(
				'name'  => __( 'Last name', 'stedica-crm' ),
				'value' => $contact['last_name'],
			),
			array(
				'name'  => __( 'Email', 'stedica-crm' ),
				'value' => $contact['email'],
			),
			array(
				'name'  => __( 'Phone', 'stedica-crm' ),
				'value' => $contact['phone'],
			),
			array(
				'name'  => __( 'Job title', 'stedica-crm' ),
				'value' => $contact['job_title'],
			),
			array(
				'name'  => __( 'Company', 'stedica-crm' ),
				'value' => $company,
			),
			array(
				'name'  => __( 'Stage', 'stedica-crm' ),
				'value' => $stages[ $contact['lifecycle_stage'] ] ?? $contact['lifecycle_stage'],
			),
			array(
				'name'  => __( 'Tags', 'stedica-crm' ),
				'value' => implode( wp_get_list_item_separator(), array_column( Repo_Tags::for_contacts( array( $id ) )[ $id ] ?? array(), 'name' ) ),
			),
			array(
				'name'  => __( 'Lists', 'stedica-crm' ),
				'value' => implode( wp_get_list_item_separator(), array_map( array( self::class, 'membership' ), Repo_Lists::for_contacts( array( $id ) )[ $id ] ?? array() ) ),
			),
		);
		foreach ( Repo_Fields::all( 'contact' ) as $field ) {
			if ( array_key_exists( $field['key'], $values ) ) {
				$value     = $values[ $field['key'] ];
				$details[] = array(
					'name'  => $field['label'],
					'value' => is_array( $value ) ? implode( wp_get_list_item_separator(), $value ) : ( is_bool( $value ) ? ( $value ? __( 'Yes', 'stedica-crm' ) : __( 'No', 'stedica-crm' ) ) : (string) $value ),
				);
			}
		}

		$data     = array(
			array(
				'group_id'    => 'stedica-crm-contact',
				'group_label' => __( 'CRM contact', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-contact-' . $id,
				'data'        => $details,
			),
		);
		$timeline = self::timeline_export( $id, 1 );
		$data     = array_merge( $data, $timeline['data'] );
		$tasks    = Repo_Tasks::list(
			array(
				'filters'  => array( 'contact_id' => $id ),
				'per_page' => 100,
			),
			$scope
		);
		foreach ( $tasks['items'] as $task ) {
			$data[] = array(
				'group_id'    => 'stedica-crm-tasks',
				'group_label' => __( 'CRM tasks', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-task-' . $task['id'],
				'data'        => array(
					array(
						'name'  => __( 'Task', 'stedica-crm' ),
						'value' => $task['title'],
					),
					array(
						'name'  => __( 'Notes', 'stedica-crm' ),
						'value' => (string) $task['notes'],
					),
				),
			);
		}
		$deals = Repo_Deals::list(
			array(
				'where'    => Repo_Deals::contact_where( $id ),
				'per_page' => 100,
			),
			$scope
		);
		$roles = Repo_Deals::contacts_for( array_map( 'intval', array_column( $deals['items'], 'id' ) ) );
		foreach ( $deals['items'] as $deal ) {
			$role = '';
			foreach ( $roles[ (int) $deal['id'] ] ?? array() as $link ) {
				if ( $link['contact_id'] === $id ) {
					$role = Repo_Deals::role_label( $link['role'] );
				}
			}
			$stage  = Pipelines::stage( (int) $deal['stage_id'] );
			$data[] = array(
				'group_id'    => 'stedica-crm-deals',
				'group_label' => __( 'CRM deals', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-deal-' . $deal['id'],
				'data'        => array(
					array(
						'name'  => __( 'Deal', 'stedica-crm' ),
						'value' => $deal['name'],
					),
					array(
						'name'  => __( 'Stage', 'stedica-crm' ),
						'value' => $stage['name'] ?? '',
					),
					array(
						'name'  => __( 'Role', 'stedica-crm' ),
						'value' => $role,
					),
				),
			);
		}
		foreach ( Consent::history( $id ) as $row ) {
			$data[] = array(
				'group_id'    => 'stedica-crm-consents',
				'group_label' => __( 'CRM consent records', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-consent-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Purpose', 'stedica-crm' ),
						'value' => $row['purpose'],
					),
					array(
						'name'  => __( 'Status', 'stedica-crm' ),
						'value' => $row['status'],
					),
					array(
						'name'  => __( 'Date', 'stedica-crm' ),
						'value' => $row['occurred_at'],
					),
					array(
						'name'  => __( 'Wording', 'stedica-crm' ),
						'value' => (string) $row['wording'],
					),
					array(
						'name'  => __( 'IP address', 'stedica-crm' ),
						'value' => $row['ip'],
					),
				),
			);
		}
		foreach ( Capture::entries_for_contact( $id ) as $entry ) {
			$fields = array();
			foreach ( $entry['data'] as $label => $value ) {
				$fields[] = array(
					'name'  => (string) $label,
					'value' => (string) $value,
				);
			}
			$data[] = array(
				'group_id'    => 'stedica-crm-form-entries',
				'group_label' => __( 'CRM form submissions', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-entry-' . $entry['id'],
				'data'        => array_merge(
					array(
						array(
							'name'  => __( 'Date', 'stedica-crm' ),
							'value' => $entry['created_at'],
						),
						array(
							'name'  => __( 'Page', 'stedica-crm' ),
							'value' => $entry['page_url'],
						),
					),
					$fields
				),
			);
		}
		$website = Tracking::activity( $id );
		if ( $website['page_views'] > 0 || $website['source'] ) {
			$data[] = array(
				'group_id'    => 'stedica-crm-website',
				'group_label' => __( 'CRM website activity', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-website-' . $id,
				'data'        => array(
					array(
						'name'  => __( 'Source', 'stedica-crm' ),
						'value' => $website['source'],
					),
					array(
						'name'  => __( 'Page views', 'stedica-crm' ),
						'value' => (string) $website['page_views'],
					),
					array(
						'name'  => __( 'Pages visited recently', 'stedica-crm' ),
						'value' => implode( wp_get_list_item_separator(), array_column( $website['recent_pages'], 'path' ) ),
					),
					array(
						'name'  => __( 'Searches', 'stedica-crm' ),
						'value' => implode( wp_get_list_item_separator(), array_column( $website['searches'], 'query' ) ),
					),
				),
			);
		}
		$orders = Orders::for_contact( $id );
		foreach ( $orders['orders'] as $order ) {
			$data[] = array(
				'group_id'    => 'stedica-crm-orders',
				'group_label' => __( 'CRM orders', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-order-' . ( 'woocommerce' === $order['source'] ? '' : $order['source'] . '-' ) . $order['order_id'],
				'data'        => array(
					array(
						'name'  => __( 'Order', 'stedica-crm' ),
						'value' => $order['number'],
					),
					array(
						'name'  => __( 'Status', 'stedica-crm' ),
						'value' => $order['status'],
					),
					array(
						'name'  => __( 'Total', 'stedica-crm' ),
						'value' => $order['total'] . ' ' . $order['currency'],
					),
					array(
						'name'  => __( 'Date', 'stedica-crm' ),
						'value' => $order['ordered_at'],
					),
				),
			);
		}
		$data  = array_merge( $data, self::carts_export( Carts::for_contact( $id, (string) $contact['email'] ) ), self::emails_export( Sends::export( $id, (string) $contact['email'] ) ), self::documents_export( $id, (string) $contact['email'] ), Portal_Files::export_items( $id ) );
		$score = Engine::explain( $id );
		if ( $score['grade'] || $score['fit'] || $score['engagement'] || $score['receipts'] ) {
			// "Meaningful information about the logic involved" (GDPR Art. 15): the rules that apply and every receipt.
			$why = array_merge(
				array_map(
					/* translators: 1: rule name, 2: points. */
					static fn( $rule ) => sprintf( __( '%1$s: %2$+d', 'stedica-crm' ), $rule['rule'], $rule['points'] ),
					$score['fit_rules']
				),
				array_map(
					/* translators: 1: day, 2: rule name, 3: points. */
					static fn( $receipt ) => sprintf( __( '%1$s, %2$s: %3$+d', 'stedica-crm' ), $receipt['day'], $receipt['rule'], $receipt['points'] ),
					$score['receipts']
				)
			);
			$data[] = array(
				'group_id'    => 'stedica-crm-scoring',
				'group_label' => __( 'CRM lead score', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-score-' . $id,
				'data'        => array(
					array(
						'name'  => __( 'Grade', 'stedica-crm' ),
						'value' => $score['grade'],
					),
					array(
						'name'  => __( 'Fit', 'stedica-crm' ),
						'value' => (string) $score['fit'],
					),
					array(
						'name'  => __( 'Engagement', 'stedica-crm' ),
						'value' => (string) $score['engagement'],
					),
					array(
						'name'  => __( 'How the score was worked out', 'stedica-crm' ),
						'value' => implode( '; ', $why ),
					),
				),
			);
		}
		$runs = Runs::export( $id );
		if ( $runs ) {
			$data[] = array(
				'group_id'    => 'stedica-crm-automations',
				'group_label' => __( 'CRM automations', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-automations-' . $id,
				'data'        => $runs,
			);
		}
		return array(
			'data' => $data,
			'done' => $timeline['done'],
		);
	}

	/**
	 * One page of a contact's timeline for the export: 100 entries a page, so a long history
	 * is exported in full over WordPress's paged requests.
	 *
	 * @param int $id   Contact.
	 * @param int $page Page, from 1.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	private static function timeline_export( int $id, int $page ): array {
		$timeline = Repo_Activities::list_for( 'contact', $id, $page, 100 );
		$data     = array();
		foreach ( $timeline['items'] as $activity ) {
			$data[] = array(
				'group_id'    => 'stedica-crm-timeline',
				'group_label' => __( 'CRM timeline', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-activity-' . $activity['id'],
				'data'        => array(
					array(
						'name'  => __( 'Type', 'stedica-crm' ),
						'value' => $activity['type'],
					),
					array(
						'name'  => __( 'When', 'stedica-crm' ),
						'value' => $activity['occurred_at'],
					),
					array(
						'name'  => __( 'Subject', 'stedica-crm' ),
						'value' => $activity['subject'],
					),
					array(
						'name'  => __( 'Details', 'stedica-crm' ),
						'value' => (string) $activity['body'],
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => (int) $timeline['total'] <= $page * 100,
		);
	}

	/**
	 * Deletes the contact with this email and everything attached to it.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( $email ): array {
		$id = Repo_Contacts::id_by_email( strtolower( trim( (string) $email ) ) );
		// Quotes and draft invoices go; issued invoices are legal records and stay, with the
		// details printed on them.
		$documents = Repo_Documents::erase_person( $id, (string) $email );
		$removed   = null !== $id && true === Repo_Contacts::delete( $id, Scope::everything() );
		$removed   = $documents['removed'] > 0 || $removed;
		// Carts saved under the email, whether or not the shopper became a contact.
		$removed = Carts::forget_email( (string) $email ) > 0 || $removed;
		$removed = Sends::forget( 0, (string) $email ) > 0 || $removed;
		// A suppression is the record that the address must never be emailed again; it holds
		// nothing but the address and why.
		$suppressed = null !== Suppressions::find( (string) $email );
		$messages   = $suppressed ? array( __( 'The email address stays on the CRM’s suppression list, so it is never emailed again.', 'stedica-crm' ) ) : array();
		if ( $documents['kept'] > 0 ) {
			$messages[] = sprintf(
				/* translators: %d: number of invoices. */
				_n( '%d issued invoice is kept, with the billing details printed on it, because invoices are legal records.', '%d issued invoices are kept, with the billing details printed on them, because invoices are legal records.', $documents['kept'], 'stedica-crm' ),
				$documents['kept']
			);
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $suppressed || $documents['kept'] > 0,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Quotes and invoices about the person, as export items.
	 *
	 * @param int|null $contact_id Contact, if any.
	 * @param string   $email      Email address.
	 * @return list<array<string, mixed>>
	 */
	private static function documents_export( ?int $contact_id, string $email ): array {
		$items = array();
		foreach ( Repo_Documents::for_person( $contact_id, $email ) as $id ) {
			$document = Repo_Documents::find( $id, Scope::everything() );
			if ( null === $document ) {
				continue;
			}
			$currency = (string) $document['currency'];
			$lines    = array_map(
				/* translators: 1: quantity, 2: item name. */
				static fn( $line ) => sprintf( __( '%1$s × %2$s', 'stedica-crm' ), number_format_i18n( $line['quantity'], floor( $line['quantity'] ) === $line['quantity'] ? 0 : 2 ), $line['name'] ),
				Repo_Documents::items_for( array( $id ) )[ $id ] ?? array()
			);
			$payments = array_map(
				/* translators: 1: date, 2: amount. */
				static fn( $payment ) => sprintf( __( '%1$s: %2$s', 'stedica-crm' ), $payment['paid_on'], Money::format( $payment['amount'], $currency ) ),
				Repo_Documents::payments_for( $id )
			);
			$data = array(
				array(
					'name'  => __( 'Type', 'stedica-crm' ),
					'value' => 'quote' === $document['type'] ? __( 'Quote', 'stedica-crm' ) : __( 'Invoice', 'stedica-crm' ),
				),
				array(
					'name'  => __( 'Number', 'stedica-crm' ),
					'value' => (string) $document['number'],
				),
				array(
					'name'  => __( 'Status', 'stedica-crm' ),
					'value' => Repo_Documents::state_label( (string) $document['state'] ),
				),
				array(
					'name'  => __( 'Date', 'stedica-crm' ),
					'value' => (string) ( $document['issue_date'] ?? '' ),
				),
				array(
					'name'  => __( 'Total', 'stedica-crm' ),
					'value' => Money::format( (float) $document['total'], $currency ),
				),
				array(
					'name'  => __( 'Bill to', 'stedica-crm' ),
					'value' => implode( wp_get_list_item_separator(), array_filter( array_map( 'strval', (array) $document['bill_to'] ) ) ),
				),
				array(
					'name'  => __( 'Lines', 'stedica-crm' ),
					'value' => implode( wp_get_list_item_separator(), $lines ),
				),
			);
			if ( '' !== (string) $document['accepted_name'] ) {
				$data[] = array(
					'name'  => __( 'Accepted by', 'stedica-crm' ),
					'value' => sprintf(
						/* translators: 1: a name, 2: a date and time in UTC. */
						__( '%1$s, %2$s UTC', 'stedica-crm' ),
						(string) $document['accepted_name'],
						(string) $document['accepted_at']
					),
				);
			}
			if ( '' !== (string) $document['decline_reason'] ) {
				$data[] = array(
					'name'  => __( 'Reason for declining', 'stedica-crm' ),
					'value' => (string) $document['decline_reason'],
				);
			}
			if ( $payments ) {
				$data[] = array(
					'name'  => __( 'Payments', 'stedica-crm' ),
					'value' => implode( wp_get_list_item_separator(), $payments ),
				);
			}
			$items[] = array(
				'group_id'    => 'stedica-crm-documents',
				'group_label' => __( 'CRM quotes and invoices', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-document-' . $id,
				'data'        => $data,
			);
		}
		return $items;
	}

	/**
	 * Emails sent and what happened to them, as export items.
	 *
	 * @param list<array<string, mixed>> $sends Sends with their events.
	 * @return list<array<string, mixed>>
	 */
	private static function emails_export( array $sends ): array {
		$types = array(
			'open'        => __( 'Opened', 'stedica-crm' ),
			'click'       => __( 'Clicked', 'stedica-crm' ),
			'unsubscribe' => __( 'Unsubscribed', 'stedica-crm' ),
			'bounce'      => __( 'Bounced', 'stedica-crm' ),
			'soft_bounce' => __( 'Temporary failure', 'stedica-crm' ),
			'complaint'   => __( 'Marked as spam', 'stedica-crm' ),
		);
		return array_map(
			static function ( $send ) use ( $types ) {
				$events = array_map(
					/* translators: 1: date and time, 2: what happened, e.g. Clicked. */
					static fn( $event ) => sprintf( __( '%1$s: %2$s', 'stedica-crm' ), $event['occurred_at'], ( $types[ $event['type'] ] ?? $event['type'] ) . ( empty( $event['url'] ) ? '' : ' ' . $event['url'] ) ),
					(array) $send['events']
				);
				return array(
					'group_id'    => 'stedica-crm-emails',
					'group_label' => __( 'CRM emails', 'stedica-crm' ),
					'item_id'     => 'stedica-crm-email-' . $send['id'],
					'data'        => array(
						array(
							'name'  => __( 'Address', 'stedica-crm' ),
							'value' => (string) $send['email'],
						),
						array(
							'name'  => __( 'Status', 'stedica-crm' ),
							'value' => (string) $send['status'],
						),
						array(
							'name'  => __( 'Sent', 'stedica-crm' ),
							'value' => (string) ( $send['sent_at'] ?? '' ),
						),
						array(
							'name'  => __( 'What happened', 'stedica-crm' ),
							'value' => implode( '; ', $events ),
						),
					),
				);
			},
			$sends
		);
	}

	/**
	 * Saved carts as export items.
	 *
	 * @param list<array<string, mixed>> $carts Carts.
	 * @return list<array<string, mixed>>
	 */
	private static function carts_export( array $carts ): array {
		return array_map(
			static fn( $cart ) => array(
				'group_id'    => 'stedica-crm-carts',
				'group_label' => __( 'CRM saved carts', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-cart-' . $cart['id'],
				'data'        => array(
					array(
						'name'  => __( 'Status', 'stedica-crm' ),
						'value' => $cart['status'],
					),
					array(
						'name'  => __( 'Products', 'stedica-crm' ),
						'value' => implode( wp_get_list_item_separator(), array_map( static fn( $item ) => $item['quantity'] . ' × ' . $item['name'], $cart['items'] ) ),
					),
					array(
						'name'  => __( 'Total', 'stedica-crm' ),
						'value' => $cart['total'] . ' ' . $cart['currency'],
					),
					array(
						'name'  => __( 'Saved', 'stedica-crm' ),
						'value' => $cart['updated_at'],
					),
				),
			),
			$carts
		);
	}

	/**
	 * Suggests text for the site's privacy policy (Settings → Privacy).
	 */
	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'We keep the contact details you give us, such as your name, email address, phone number and company, in our customer relationship system on this website, together with notes about our conversations with you and the lists you have joined.', 'stedica-crm' ) . '</p>'
			. '<p>' . esc_html__( 'When you fill in a form on this site, we keep what you sent and, if you agreed to something (for example to receive our newsletter), the exact wording you agreed to, when, and the IP address and browser you used, as proof of your consent.', 'stedica-crm' ) . '</p>'
			. '<p>' . esc_html__( 'If you fill in a form to read content reserved for subscribers, we set a cookie, scrm_unlock, that lasts six months so that content stays open for you on this browser.', 'stedica-crm' ) . '</p>'
			. self::sharing_text();
		if ( Settings::get( 'carts_enabled' ) ) {
			$text .= '<p>' . esc_html__( 'If you enter your email address at checkout and do not finish your order, we may keep your cart and email address for a short time, as explained under the email field, so you can come back to it. You can choose not to have it saved.', 'stedica-crm' ) . '</p>';
		}
		$text .= '<p>' . esc_html__( 'When we send you a quote or an invoice, we keep it with the name, address and amounts on it, and the dates it was sent, opened, accepted or paid. If you accept a quote online, we keep the name you typed and when you accepted. Issued invoices are legal records: we keep them, with the billing details printed on them, even if you ask us to delete your other information.', 'stedica-crm' ) . '</p>'
			. '<p>' . esc_html__( 'If we give you access to our client area, you sign in with an account on this website. There you can see your quotes and invoices, download the files we share with you, correct your name and phone number, choose which emails you get, and ask for a copy of your information or for it to be deleted. Files we share with you are kept in a private folder on this website, and we note when you first download each one.', 'stedica-crm' ) . '</p>';
		$text .= '<p>' . esc_html__( 'We score contacts to decide whom to follow up first: how well they match the customers we work with, and how much interest they have shown recently. The score is never used for prices, eligibility, credit, insurance, hiring or any other decision with legal or similarly significant effects. You can ask how your score was worked out, or object to it, and we will stop scoring you.', 'stedica-crm' ) . '</p>';
		if ( \Stedica\CRM\Tracking\Tracking::enabled() ) {
			$text .= '<p>' . esc_html__( 'With your permission (or, where the law allows it, unless you opt out), we count the pages you visit and the searches you make on this site with our own first-party cookie, scrm_vid, which lasts 13 months. If you later fill in a form, those visits are linked to your contact record so we can understand what interests you. We honour the Global Privacy Control signal. Anonymous visits are deleted after a few months.', 'stedica-crm' ) . '</p>';
		}
		wp_add_privacy_policy_content( __( 'Stedica CRM', 'stedica-crm' ), wp_kses_post( $text ) );
	}

	/**
	 * Whether the information leaves the site: only when an email provider is chosen.
	 */
	private static function sharing_text(): string {
		$providers = array();
		foreach ( array( 'marketing', 'transactional' ) as $kind ) {
			$provider = Connections::provider_for( $kind );
			if ( 'wp_mail' !== $provider ) {
				$providers[ $provider ] = Connections::catalogue()[ $provider ]['label'] ?? $provider;
			}
		}
		if ( ! $providers ) {
			return '<p>' . esc_html__( 'This information stays on this website and is not shared with other services. You can ask us for a copy of it, or ask us to delete it, at any time.', 'stedica-crm' ) . '</p>';
		}
		return '<p>' . esc_html(
			/* translators: %s: list of email service names, e.g. "Postmark". */
			sprintf( __( 'This information stays on this website, except that we send our emails through %s, which receives your email address and each message in order to deliver it and tells us if it bounced or was marked as spam. You can ask us for a copy of your information, or ask us to delete it, at any time.', 'stedica-crm' ), implode( wp_get_list_item_separator(), $providers ) )
		) . '</p>'
			. '<p>' . esc_html__( 'Links in our marketing emails go through this website first, so we know which links interest you; every email has a link to unsubscribe or choose which emails you get.', 'stedica-crm' ) . '</p>';
	}

	/**
	 * A list membership for the export, such as "Newsletter (unsubscribed)", in the reader's language.
	 *
	 * @param array{name: string, status: string} $membership List name and status.
	 */
	public static function membership( array $membership ): string {
		switch ( $membership['status'] ) {
			case 'subscribed':
				/* translators: %s: list name. */
				return sprintf( __( '%s (subscribed)', 'stedica-crm' ), $membership['name'] );
			case 'pending':
				/* translators: %s: list name. */
				return sprintf( __( '%s (waiting for confirmation)', 'stedica-crm' ), $membership['name'] );
			default:
				/* translators: %s: list name. */
				return sprintf( __( '%s (unsubscribed)', 'stedica-crm' ), $membership['name'] );
		}
	}
}
