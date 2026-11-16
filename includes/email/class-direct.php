<?php
/**
 * One-to-one email and test sends.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Mail\Inbox;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A user writes to a contact from the contact's page: the email goes through the
 * transactional connection from the site's sender address with the user's name, replies go
 * to the user, and the text is kept on the contact's timeline.
 *
 * A test send renders a campaign for the person testing, with their own name in the merge
 * tags, through the marketing connection, so it shows exactly what recipients will get.
 */
final class Direct {

	/**
	 * Emails a contact.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $subject    Subject.
	 * @param string $body       Plain text; paragraphs and links are kept.
	 * @param int    $user_id    The user writing.
	 * @param bool   $ai_drafted Whether AI assist drafted it: the message says so in a header.
	 * @return array{send_id: int, activity_id: int}|WP_Error
	 */
	public static function send( int $contact_id, string $subject, string $body, int $user_id, bool $ai_drafted = false ) {
		$contact = Repo_Contacts::find( $contact_id, Scope::for_user( $user_id ) );
		if ( null === $contact ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$email = (string) ( $contact['email'] ?? '' );
		if ( '' === $email ) {
			return new WP_Error( 'stedica_crm_no_email', __( 'This contact has no email address.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( Suppressions::blocks( $email, 'transactional' ) ) {
			return new WP_Error( 'stedica_crm_suppressed', __( 'This address bounced or reported an email as spam, so it is not emailed. Remove it from Suppressions if that was a mistake.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$subject = mb_substr( sanitize_text_field( $subject ), 0, 255 );
		$body    = sanitize_textarea_field( $body );
		if ( '' === $subject || '' === trim( $body ) ) {
			return new WP_Error( 'stedica_crm_email_empty', __( 'Write a subject and a message.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( ! Rate_Limit::allow( 'direct-email-' . $user_id, 60, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'You have sent a lot of emails in the last hour. Try again later.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$user     = get_userdata( $user_id );
		$sender   = Mailer::sender();
		$rendered = Renderer::render(
			array(
				'content' => make_clickable( wpautop( esc_html( $body ) ) ),
				'subject' => $subject,
			),
			array(
				'values'    => array(),
				'marketing' => false,
			)
		);
		$send_id  = Sends::start( 'direct', $email, $contact_id );

		$message             = new Message();
		$message->to         = $email;
		$message->to_name    = trim( $contact['first_name'] . ' ' . $contact['last_name'] );
		$message->from_email = $sender['email'];
		$message->from_name  = $user ? (string) $user->display_name : $sender['name'];
		$message->reply_to   = $user ? (string) $user->user_email : '';
		$message->subject    = $rendered['subject'];
		$message->html       = $rendered['html'];
		$message->text       = $body;
		$message->kind       = 'transactional';
		$message->send_id    = $send_id;
		$message->user_id    = $user_id;
		if ( $ai_drafted ) {
			$message->headers['X-Stedica-CRM-AI'] = 'drafted';
		}
		if ( ! Queue::finish( array( 'id' => $send_id ), $message, 0 ) ) {
			$row = Sends::find( $send_id );
			return new WP_Error(
				'stedica_crm_send_failed',
				/* translators: %s: the connection's error message. */
				sprintf( __( 'The email was not sent: %s', 'stedica-crm' ), (string) ( $row['detail'] ?? '' ) ),
				array( 'status' => 502 )
			);
		}
		$activity = Repo_Activities::add(
			'contact',
			$contact_id,
			'email',
			array(
				'subject' => $subject,
				'body'    => $body,
				'meta'    => array(
					'direction' => 'out',
					'sent'      => true,
					'send_id'   => $send_id,
				) + ( $ai_drafted ? array( 'ai' => 'drafted' ) : array() ),
				'user_id' => $user_id,
			)
		);
		Inbox::remember_delivered_id( $message->message_id, $contact_id, (int) $activity );
		return array(
			'send_id'     => $send_id,
			'activity_id' => $activity,
		);
	}

	/**
	 * Sends a test of a campaign or recovery email.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $to          Address chosen by the person testing.
	 * @param int    $user_id     The person testing.
	 * @return true|WP_Error
	 */
	public static function test( int $campaign_id, string $to, int $user_id ) {
		$campaign = Repo_Campaigns::find( $campaign_id, Scope::for_user( $user_id ) );
		if ( null === $campaign ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$to = Suppressions::normalise( $to );
		if ( '' === $to ) {
			return new WP_Error( 'stedica_crm_invalid_email', __( 'Enter a valid email address.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( ! Rate_Limit::allow( 'test-email-' . $user_id, 10, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many test emails. Wait a few minutes and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$user    = get_userdata( $user_id );
		$sample  = array(
			'id'         => 0,
			'first_name' => $user ? (string) $user->first_name : '',
			'last_name'  => $user ? (string) $user->last_name : '',
			'email'      => $to,
			'phone'      => '',
			'job_title'  => '',
			'owner_id'   => $user_id,
		);
		$send_id = Sends::start( 'test', $to, null, $campaign_id );
		$row     = array(
			'id'      => $send_id,
			'email'   => $to,
			'variant' => '',
		);
		$extra   = array();
		if ( 'recovery' === $campaign['type'] ) {
			$extra = array(
				'cart_total' => Renderer::money( 74, (string) Settings::get( 'currency' ) ),
				'cart_url'   => home_url( '/' ),
			);
		}
		$message = Queue::compose( $campaign, $row, $sample, $extra );
		/* translators: %s: email subject. */
		$message->subject = sprintf( __( '[Test] %s', 'stedica-crm' ), $message->subject );
		if ( 'recovery' === $campaign['type'] ) {
			// The cart block shows sample products in a test.
			$preview       = Renderer::render(
				array(
					'content'   => (string) $campaign['content'],
					'design'    => (array) $campaign['design'],
					'subject'   => $message->subject,
					'preheader' => (string) $campaign['preheader'],
				),
				array(
					'values'          => Merge_Tags::values( $sample, $extra ),
					'marketing'       => true,
					'preview'         => true,
					'unsubscribe_url' => Public_Pages::url( 'u', array( 's' => $send_id ) ),
				)
			);
			$message->html = $preview['html'];
			$message->text = $preview['text'];
		}
		if ( ! Queue::finish( $row, $message, 0 ) ) {
			$sent = Sends::find( $send_id );
			return new WP_Error(
				'stedica_crm_send_failed',
				/* translators: %s: the connection's error message. */
				sprintf( __( 'The email was not sent: %s', 'stedica-crm' ), (string) ( $sent['detail'] ?? '' ) ),
				array( 'status' => 502 )
			);
		}
		return true;
	}
}
