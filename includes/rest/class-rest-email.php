<?php
/**
 * /email: connections, keys, the send log, suppressions, webhooks and one-to-one email.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Email\Connections;
use Stedica\CRM\Email\Dns_Check;
use Stedica\CRM\Email\Direct;
use Stedica\CRM\Email\Events;
use Stedica\CRM\Email\Mailer;
use Stedica\CRM\Email\Merge_Tags;
use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Optin;
use Stedica\CRM\Email\Queue;
use Stedica\CRM\Email\Renderer;
use Stedica\CRM\Email\Secrets;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Email\Suppressions;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Connections and keys need "manage settings"; keys are write-only, so a saved key is never
 * sent back, only whether one is saved. The send log and suppressions need the send-email
 * capability, and lifting a suppression needs "manage settings". One-to-one email follows
 * record visibility, like logging an email. Webhooks are public and checked by the
 * provider's own signature plus the secret in their address.
 */
final class Rest_Email extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/email/dns',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'dns' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'fresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/connections',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'connections' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/secrets',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_secrets' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'secrets' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/test-connection',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test_connection' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'kind'  => array(
							'type'     => 'string',
							'enum'     => array( 'marketing', 'transactional' ),
							'required' => true,
						),
						'email' => array(
							'type'     => 'string',
							'format'   => 'email',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/overview',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'overview' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/merge-tags',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'merge_tags' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/sends',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'sends' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'status'      => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), Sends::STATUSES ),
						),
						'kind'        => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), Sends::KINDS ),
						),
						'campaign_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'search'      => array( 'type' => 'string' ),
						'page'        => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/suppressions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'suppressions' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'reason' => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), Suppressions::REASONS ),
						),
						'search' => array( 'type' => 'string' ),
						'page'   => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_suppression' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'email'  => array(
							'type'     => 'string',
							'required' => true,
						),
						'detail' => array(
							'type'      => 'string',
							'maxLength' => 255,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/suppressions/(?P<id>[\d]+)',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_suppression' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/email/webhook/(?P<provider>[a-z_]+)/(?P<token>[A-Za-z0-9]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'webhook' ),
					// Providers call this without a WordPress login. The secret in the address and the provider's signature are checked in the callback.
					'permission_callback' => '__return_true',
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/email',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'contact_email' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_to_contact' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'subject' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 255,
						),
						'body'    => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 20000,
						),
						'ai'      => array(
							'description' => __( 'Whether AI assist drafted the email. The message then says so in a header.', 'stedica-crm' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/optins/(?P<optin>[\d]+)/resend',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resend_optin' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
				),
			)
		);
	}

	/**
	 * Providers, whether each is ready, which keys are saved, and the webhook addresses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function connections( $request ) {
		$providers = array();
		foreach ( Connections::overview() as $provider ) {
			$provider['webhook_url'] = 'wp_mail' === $provider['key'] ? '' : Connections::webhook_url( $provider['key'] );
			$providers[]             = $provider;
		}
		$sender = Mailer::sender();
		return rest_ensure_response(
			array(
				'providers'    => $providers,
				'secrets'      => (object) Secrets::status(),
				'sender'       => $sender,
				'dns'          => Dns_Check::check( $sender['email'], Connections::provider_for( 'marketing' ) ),
				'hourly_limit' => Queue::hourly_limit(),
				'encryption'   => function_exists( 'sodium_crypto_secretbox' ),
			)
		);
	}

	/**
	 * Checks the sender's DNS records. With `fresh`, asks DNS again, so a fix shows at once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function dns( $request ) {
		return rest_ensure_response( Dns_Check::check( Mailer::sender()['email'], Connections::provider_for( 'marketing' ), (bool) $request['fresh'] ) );
	}

	/**
	 * Saves provider keys. An empty value removes a saved key. Keys set by a constant cannot
	 * be changed here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_secrets( $request ) {
		$secrets = (array) $request['secrets'];
		foreach ( $secrets as $name => $value ) {
			if ( ! in_array( $name, Secrets::NAMES, true ) || ! is_string( $value ) ) {
				return new WP_Error( 'stedica_crm_secret_name', __( 'That key is not one the CRM uses.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
		}
		foreach ( $secrets as $name => $value ) {
			// A key set in wp-config.php wins and is left alone.
			if ( ! defined( Secrets::constant( (string) $name ) ) ) {
				Secrets::set( (string) $name, trim( (string) $value ) );
			}
		}
		return rest_ensure_response( array( 'secrets' => (object) Secrets::status() ) );
	}

	/**
	 * Sends a short test through a connection to an address the user chooses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function test_connection( $request ) {
		if ( ! Rate_Limit::allow( 'email-connection-test-' . get_current_user_id(), 10, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many test emails. Wait a few minutes and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$kind     = (string) $request['kind'];
		$to       = Suppressions::normalise( (string) $request['email'] );
		$site     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$provider = Connections::provider_for( $kind );
		$label    = Connections::catalogue()[ $provider ]['label'] ?? $provider;
		$rendered = Renderer::render(
			array(
				/* translators: %s: provider name. */
				'content' => '<p>' . esc_html( sprintf( __( 'This test was sent by Stedica CRM through %s. If you can read it, the connection works.', 'stedica-crm' ), $label ) ) . '</p>',
				/* translators: %s: site name. */
				'subject' => sprintf( __( 'Test email from %s', 'stedica-crm' ), $site ),
			),
			array(
				'values'    => array(),
				'marketing' => false,
			)
		);
		$sender   = Mailer::sender();
		$send_id  = Sends::start( 'test', $to, null );

		$message             = new Message();
		$message->to         = $to;
		$message->from_email = $sender['email'];
		$message->from_name  = $sender['name'];
		$message->reply_to   = (string) Settings::get( 'email_reply_to' );
		$message->subject    = $rendered['subject'];
		$message->html       = $rendered['html'];
		$message->text       = $rendered['text'];
		$message->kind       = $kind;
		$message->send_id    = $send_id;
		$result              = Mailer::send( $message );
		if ( $result->ok ) {
			Sends::sent( $send_id, $kind, $result );
			return rest_ensure_response(
				array(
					'sent'     => true,
					'provider' => $result->provider,
					'note'     => $result->error,
				)
			);
		}
		Sends::not_sent( $send_id, 'failed', 'provider', $result->error, $result->provider );
		return new WP_Error(
			'stedica_crm_send_failed',
			/* translators: %s: the connection's error message. */
			sprintf( __( 'The email was not sent: %s', 'stedica-crm' ), $result->error ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Figures for the dashboard: the latest campaign, totals and warnings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function overview( $request ) {
		$latest   = Repo_Campaigns::list(
			array(
				'filters'  => array( 'type' => 'campaign' ),
				'orderby'  => 'started_at',
				'order'    => 'desc',
				'per_page' => 1,
				'where'    => array( 'started_at IS NOT NULL', array() ),
			),
			Scope::current()
		)['items'][0] ?? null;
		$warnings = array();
		if ( '' === trim( (string) Settings::get( 'email_postal_address' ) ) ) {
			$warnings[] = array(
				'code'    => 'postal_address',
				'message' => __( 'Add a postal address for the email footer before sending campaigns.', 'stedica-crm' ),
			);
		}
		foreach ( array( 'marketing', 'transactional' ) as $kind ) {
			if ( ! Connections::driver( Connections::provider_for( $kind ) )->configured() ) {
				$warnings[] = array(
					'code'    => 'connection_' . $kind,
					'message' => 'marketing' === $kind ? __( 'The marketing connection is missing its key.', 'stedica-crm' ) : __( 'The transactional connection is missing its key.', 'stedica-crm' ),
				);
			}
		}
		if ( null !== $latest && (int) $latest['sent'] >= 50 && (int) $latest['bounces'] / max( 1, (int) $latest['sent'] ) > 0.05 ) {
			$warnings[] = array(
				'code'    => 'bounce_rate',
				'message' => __( 'More than 5% of the last campaign bounced. Clean the list before the next one: providers suspend senders with high bounce rates.', 'stedica-crm' ),
			);
		}
		return rest_ensure_response(
			array(
				'latest'       => null === $latest ? null : array(
					'id'           => (int) $latest['id'],
					'name'         => (string) $latest['name'],
					'status'       => (string) $latest['status'],
					'started_at'   => $this->rfc3339( $latest['started_at'] ),
					'recipients'   => (int) $latest['recipients'],
					'sent'         => (int) $latest['sent'],
					'opens'        => (int) $latest['opens'],
					'clicks'       => (int) $latest['clicks'],
					'unsubscribes' => (int) $latest['unsubscribes'],
					'bounces'      => (int) $latest['bounces'],
				),
				'suppressions' => (object) Suppressions::counts(),
				'warnings'     => $warnings,
				'queue'        => Queue::has_work(),
			)
		);
	}

	/**
	 * Merge tags for the editor.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function merge_tags( $request ) {
		$tags = array();
		foreach ( Merge_Tags::all() as $key => $label ) {
			$tags[] = array(
				'key'   => (string) $key,
				'label' => (string) $label,
			);
		}
		return rest_ensure_response( $tags );
	}

	/**
	 * The send log.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function sends( $request ) {
		$result   = Sends::list(
			array(
				'status'      => (string) $request['status'],
				'kind'        => (string) $request['kind'],
				'campaign_id' => (int) $request['campaign_id'],
				'search'      => (string) $request['search'],
				'page'        => (int) $request['page'],
				'per_page'    => 50,
			)
		);
		$names    = array();
		$response = rest_ensure_response(
			array_map(
				static function ( $send ) use ( &$names ) {
					$campaign_id = (int) ( $send['campaign_id'] ?? 0 );
					if ( $campaign_id > 0 && ! array_key_exists( $campaign_id, $names ) ) {
						$campaign              = Repo_Campaigns::find( $campaign_id, Scope::everything() );
						$names[ $campaign_id ] = null === $campaign ? '' : (string) $campaign['name'];
					}
					$send['campaign_name'] = $campaign_id > 0 ? $names[ $campaign_id ] : '';
					return $send;
				},
				$result['items']
			)
		);
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / 50 ) ) );
		return $response;
	}

	/**
	 * Suppressed addresses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function suppressions( $request ) {
		$result   = Suppressions::list( (string) $request['search'], (string) $request['reason'], (int) $request['page'] );
		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / 50 ) ) );
		return $response;
	}

	/**
	 * Suppresses an address by hand.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_suppression( $request ) {
		$added = Suppressions::add( (string) $request['email'], 'manual', (string) $request['detail'], 'manual' );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		$response = rest_ensure_response( Suppressions::find( (string) $request['email'] ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Lifts a suppression.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_suppression( $request ) {
		$removed = Suppressions::remove( (int) $request['id'] );
		return is_wp_error( $removed ) ? $removed : rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * A provider's webhook: bounces, complaints, deliveries and unsubscribes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function webhook( $request ) {
		$provider = (string) $request['provider'];
		if ( ! in_array( $provider, Connections::PROVIDERS, true ) || 'wp_mail' === $provider || ! hash_equals( Connections::webhook_token(), (string) $request['token'] ) ) {
			return new WP_Error( 'stedica_crm_webhook', __( 'Not a valid webhook address.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		if ( ! Rate_Limit::allow( 'email-webhook', 600, MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many requests.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$headers = array();
		foreach ( $request->get_headers() as $name => $values ) {
			$headers[ strtolower( str_replace( '_', '-', (string) $name ) ) ] = (string) ( is_array( $values ) ? reset( $values ) : $values );
		}
		$events = Connections::driver( $provider )->webhook( (string) $request->get_body(), $headers );
		if ( null === $events ) {
			return new WP_Error( 'stedica_crm_webhook_signature', __( 'The signature does not match.', 'stedica-crm' ), array( 'status' => 401 ) );
		}
		foreach ( array_slice( $events, 0, 1000 ) as $event ) {
			Events::provider( $event, $provider );
		}
		return rest_ensure_response( array( 'received' => count( $events ) ) );
	}

	/**
	 * A contact's email card: figures, recent emails and sign-ups waiting for confirmation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function contact_email( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		if ( null === $contact ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$recent      = Sends::list(
			array(
				'contact_id' => (int) $contact['id'],
				'per_page'   => 10,
			)
		)['items'];
		$suppression = empty( $contact['email'] ) ? null : Suppressions::find( (string) $contact['email'] );
		$names       = array();
		foreach ( $recent as &$send ) {
			$campaign_id = (int) ( $send['campaign_id'] ?? 0 );
			if ( $campaign_id > 0 && ! isset( $names[ $campaign_id ] ) ) {
				$campaign              = Repo_Campaigns::find( $campaign_id, Scope::everything() );
				$names[ $campaign_id ] = null === $campaign ? '' : (string) $campaign['name'];
			}
			$send['campaign_name'] = $campaign_id > 0 ? $names[ $campaign_id ] : '';
		}
		unset( $send );
		return rest_ensure_response(
			array(
				'summary'     => Sends::summary( (int) $contact['id'] ),
				'recent'      => $recent,
				'suppression' => $suppression,
				'optins'      => Optin::pending_for( (int) $contact['id'] ),
				'can_send'    => current_user_can( Capabilities::EDIT_RECORDS ) && ! empty( $contact['email'] ) && ( null === $suppression || ! in_array( $suppression['reason'], array( 'bounce', 'complaint' ), true ) ),
			)
		);
	}

	/**
	 * Emails a contact.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_to_contact( $request ) {
		$result = Direct::send( (int) $request['id'], (string) $request['subject'], (string) $request['body'], get_current_user_id(), (bool) $request['ai'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Sends a sign-up's confirmation email again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function resend_optin( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		$optin   = Optin::find( (int) $request['optin'] );
		if ( null === $contact || null === $optin || (int) $optin['contact_id'] !== (int) $contact['id'] || 'pending' !== $optin['status'] ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		if ( ! Rate_Limit::allow( 'optin-resend-' . (int) $optin['id'], 1, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'The confirmation was sent a moment ago. Wait a few minutes before sending it again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		return Optin::send( (int) $optin['id'] ) ? rest_ensure_response( array( 'sent' => true ) ) : new WP_Error( 'stedica_crm_send_failed', __( 'The confirmation email could not be sent. Check the send log.', 'stedica-crm' ), array( 'status' => 502 ) );
	}
}
