<?php
/**
 * Ready-made automations.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\Email\Starters;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Each recipe makes a draft with its emails written, ready to read through, adjust and turn
 * on. A recipe that needs something the site does not have (WooCommerce, a date field) says
 * so and is not offered. Email steps name their email as `@key`; the email is made when the
 * recipe is used.
 *
 * Extensions add recipes through `stedica_crm_automation_recipes` (since 1.17.0), in the shape
 * `specs()` documents, plus an optional `check` callable that returns what the site lacks, in
 * words, or "". `step()`, `wait()`, `send()` and `body()` help build one.
 */
final class Recipes {

	/**
	 * The recipes, without their steps.
	 *
	 * @return list<array{key: string, label: string, description: string, group: string, needs: string, available: bool}>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::specs() as $key => $spec ) {
			$needs = self::missing( $spec['requires'], $spec['check'] ?? null );
			$out[] = array(
				'key'         => $key,
				'label'       => $spec['label'],
				'description' => $spec['description'],
				'group'       => $spec['group'],
				'needs'       => $needs,
				'available'   => '' === $needs,
			);
		}
		return $out;
	}

	/**
	 * Makes a draft from a recipe.
	 *
	 * @param string $key Recipe.
	 * @return array<string, mixed>|WP_Error The new automation.
	 */
	public static function create( string $key ) {
		$spec = self::specs()[ $key ] ?? null;
		if ( null === $spec ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That recipe does not exist.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$needs = self::missing( $spec['requires'], $spec['check'] ?? null );
		if ( '' !== $needs ) {
			return new WP_Error( 'stedica_crm_recipe_needs', $needs, array( 'status' => 400 ) );
		}
		$built      = call_user_func( $spec['build'] );
		$automation = Repo_Automations::create(
			array(
				'name'        => $spec['label'],
				'description' => $spec['description'],
				'definition'  => array(),
				'owner_id'    => get_current_user_id() > 0 ? get_current_user_id() : null,
			),
			Scope::everything()
		);
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$ids = array();
		foreach ( $built['emails'] as $email_key => $email ) {
			$copy = Repo_Campaigns::create(
				array(
					'type'      => 'automation',
					'name'      => $email['name'],
					'subject'   => $email['subject'],
					'preheader' => $email['preheader'] ?? '',
					'content'   => $email['content'],
					'design'    => array(),
					'settings'  => array( 'automation_id' => (int) $automation['id'] ),
					'owner_id'  => get_current_user_id() > 0 ? get_current_user_id() : null,
				),
				Scope::everything()
			);
			if ( ! is_wp_error( $copy ) ) {
				$ids[ '@' . $email_key ] = (int) $copy['id'];
			}
		}
		$definition = self::with_emails( $built['definition'], $ids );
		return Repo_Automations::update( (int) $automation['id'], array( 'definition' => $definition ), (int) $automation['version'], Scope::everything() );
	}

	/**
	 * What a recipe needs that the site lacks, in words, or "".
	 *
	 * @param list<string> $requires Requirements.
	 * @param mixed        $check    An extension's own check, if any.
	 */
	private static function missing( array $requires, $check = null ): string {
		if ( is_callable( $check ) ) {
			$lacking = call_user_func( $check );
			if ( is_string( $lacking ) && '' !== $lacking ) {
				return $lacking;
			}
		}
		if ( in_array( 'woocommerce', $requires, true ) && ! Woo::active() ) {
			return __( 'Needs WooCommerce.', 'stedica-crm' );
		}
		if ( in_array( 'date_field', $requires, true ) && '' === self::date_field() ) {
			return __( 'Needs a date field on contacts, such as a birthday (Settings, Fields).', 'stedica-crm' );
		}
		return '';
	}

	/**
	 * The contact date field a birthday recipe uses: one called "birthday" if there is one.
	 */
	private static function date_field(): string {
		$found = '';
		foreach ( Repo_Fields::by_key( 'contact' ) as $key => $field ) {
			if ( ! in_array( (string) $field['type'], array( 'date', 'datetime' ), true ) ) {
				continue;
			}
			if ( '' === $found || str_contains( strtolower( (string) $key . ' ' . (string) $field['label'] ), 'birth' ) ) {
				$found = 'cf:' . $key;
			}
		}
		return $found;
	}

	/**
	 * Steps with `@key` email references replaced by the emails made.
	 *
	 * @param array<string, mixed> $definition Definition.
	 * @param array<string, int>   $ids        Email ids by `@key`.
	 * @return array<string, mixed>
	 */
	private static function with_emails( array $definition, array $ids ): array {
		$swap                = static function ( array $steps ) use ( &$swap, $ids ): array {
			foreach ( $steps as &$step ) {
				if ( isset( $step['settings']['email'] ) && is_string( $step['settings']['email'] ) ) {
					$step['settings']['email'] = $ids[ $step['settings']['email'] ] ?? 0;
				}
				$step = Definition::map_children( $step, $swap );
			}
			return $steps;
		};
		$definition['steps'] = $swap( (array) $definition['steps'] );
		return $definition;
	}

	/**
	 * A step.
	 *
	 * @param string               $type     Step type.
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $extra    Branches.
	 * @return array<string, mixed>
	 */
	public static function step( string $type, array $settings = array(), array $extra = array() ): array {
		return array(
			'id'       => Definition::new_id(),
			'type'     => $type,
			'settings' => $settings,
		) + $extra;
	}

	/**
	 * A wait.
	 *
	 * @param int    $amount How many.
	 * @param string $unit   minutes, hours, days or weeks.
	 * @return array<string, mixed>
	 */
	public static function wait( int $amount, string $unit = 'days' ): array {
		return self::step(
			'wait',
			array(
				'amount' => $amount,
				'unit'   => $unit,
			)
		);
	}

	/**
	 * Sends a recipe email.
	 *
	 * @param string $key The email's key in the recipe.
	 * @return array<string, mixed>
	 */
	public static function send( string $key ): array {
		return self::step( 'send_email', array( 'email' => '@' . $key ) );
	}

	/**
	 * An email's body: a greeting, paragraphs, an optional button and a sign-off.
	 *
	 * @param list<string> $paragraphs Paragraphs.
	 * @param string       $button     Button label, or "".
	 * @param string       $url        Button address.
	 */
	public static function body( array $paragraphs, string $button = '', string $url = '' ): string {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: {{first_name|there}} is a merge tag: keep "first_name" as it is; the word after | is what shows when the name is unknown and may be translated. */
		$html = Starters::paragraph( __( 'Hello {{first_name|there}},', 'stedica-crm' ) );
		foreach ( $paragraphs as $paragraph ) {
			$html .= Starters::paragraph( $paragraph );
		}
		if ( '' !== $button ) {
			$html .= Starters::button( $button, '' !== $url ? $url : home_url( '/' ) );
		}
		/* translators: %s: site name. */
		return $html . Starters::paragraph( sprintf( __( 'Thank you, the %s team', 'stedica-crm' ), $site ) );
	}

	/**
	 * The shop's address, or the home page.
	 */
	private static function shop_url(): string {
		$url = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '';
		return '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * A tag's id, made if needed.
	 *
	 * @param string $name Tag name.
	 * @return list<int>
	 */
	private static function tag( string $name ): array {
		return Repo_Tags::ensure( array( $name ) );
	}

	/**
	 * Every recipe: free's and those extensions add.
	 *
	 * @return array<string, array{label: string, description: string, group: string, requires: list<string>, check?: callable, build: callable(): array{definition: array<string, mixed>, emails: array<string, array{name: string, subject: string, preheader?: string, content: string}>}}>
	 */
	private static function specs(): array {
		$specs = self::built_in();
		/**
		 * Filters the recipes. Each is keyed by 1 to 40 characters from a-z, 0-9 and _, with a
		 * label, a description, a group (nurture, sales, store, dates or other; anything else is other), `requires` (a list of
		 * built-in requirements, may be empty), an optional `check` callable returning what the
		 * site lacks in words or "", and a `build` callable returning the definition and its
		 * emails. A recipe that lacks any of these is left out; built-in recipes cannot be replaced.
		 *
		 * @since 1.17.0
		 *
		 * @param array<string, mixed> $specs Recipes by key.
		 */
		foreach ( (array) apply_filters( 'stedica_crm_automation_recipes', $specs ) as $key => $spec ) {
			if ( isset( $specs[ $key ] ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/', (string) $key ) ) {
				continue;
			}
			if ( ! is_string( $spec['label'] ?? null ) || ! is_string( $spec['description'] ?? null ) || ! is_callable( $spec['build'] ?? null ) || ( isset( $spec['check'] ) && ! is_callable( $spec['check'] ) ) ) {
				continue;
			}
			$specs[ $key ] = array(
				'label'       => $spec['label'],
				'description' => $spec['description'],
				'group'       => in_array( $spec['group'] ?? '', array( 'nurture', 'sales', 'store', 'dates', 'other' ), true ) ? (string) $spec['group'] : 'other',
				'requires'    => array_values( array_filter( (array) ( $spec['requires'] ?? array() ), 'is_string' ) ),
				'build'       => $spec['build'],
			) + ( isset( $spec['check'] ) ? array( 'check' => $spec['check'] ) : array() );
		}
		return $specs;
	}

	/**
	 * The recipes free ships.
	 *
	 * @return array<string, array{label: string, description: string, group: string, requires: list<string>, build: callable(): array{definition: array<string, mixed>, emails: array<string, array{name: string, subject: string, preheader?: string, content: string}>}}>
	 */
	private static function built_in(): array {
		return array(
			'welcome'        => array(
				'label'       => __( 'Welcome series', 'stedica-crm' ),
				'description' => __( 'Three emails over a week for people who join a list.', 'stedica-crm' ),
				'group'       => 'nurture',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'list_joined',
							'settings' => array(),
						),
						'entry'   => 'once',
						'steps'   => array( self::send( 'w1' ), self::wait( 2 ), self::send( 'w2' ), self::wait( 4 ), self::send( 'w3' ) ),
					),
					'emails'     => array(
						'w1' => array(
							'name'    => __( 'Welcome 1: hello', 'stedica-crm' ),
							'subject' => __( 'Welcome, {{first_name|friend}}', 'stedica-crm' ),
							'content' => self::body( array( __( 'Thank you for joining. Here is what to expect: a short email now and then with things we think are worth your time.', 'stedica-crm' ) ), __( 'Visit the site', 'stedica-crm' ) ),
						),
						'w2' => array(
							'name'    => __( 'Welcome 2: the best of', 'stedica-crm' ),
							'subject' => __( 'Where to start', 'stedica-crm' ),
							'content' => self::body( array( __( 'People who are new here usually start with these. Replace this paragraph with two or three links you are proud of.', 'stedica-crm' ) ), __( 'Start here', 'stedica-crm' ) ),
						),
						'w3' => array(
							'name'    => __( 'Welcome 3: say hello', 'stedica-crm' ),
							'subject' => __( 'Anything we can help with?', 'stedica-crm' ),
							'content' => self::body( array( __( 'Just reply to this email if you have a question. A person reads every reply.', 'stedica-crm' ) ) ),
						),
					),
				),
			),
			'nurture'        => array(
				'label'       => __( 'Nurture until qualified', 'stedica-crm' ),
				'description' => __( 'Helpful emails to new contacts until their score qualifies them; then the owner hears about it.', 'stedica-crm' ),
				'group'       => 'nurture',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'contact_created',
							'settings' => array(),
						),
						'entry'   => 'once',
						'steps'   => array(
							self::send( 'n1' ),
							self::wait( 4 ),
							self::send( 'n2' ),
							self::wait( 7 ),
							self::send( 'n3' ),
							self::wait( 14 ),
							self::step(
								'goal',
								array(
									'event'    => array(
										'key'      => 'score_qualified',
										'settings' => array(),
									),
									'on_reach' => 'continue',
								)
							),
							self::step(
								'notify_team',
								array(
									'to'      => 'owner',
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'subject' => __( '{{first_name}} {{last_name}} is ready for a conversation', 'stedica-crm' ),
									'message' => __( 'Their score reached a qualifying threshold. Open the contact to see why.', 'stedica-crm' ),
								)
							),
						),
					),
					'emails'     => array(
						'n1' => array(
							'name'    => __( 'Nurture 1: a useful idea', 'stedica-crm' ),
							'subject' => __( 'One idea you can use this week', 'stedica-crm' ),
							'content' => self::body( array( __( 'Share one practical tip your customers can use straight away. Keep it short and useful.', 'stedica-crm' ) ), __( 'Read more', 'stedica-crm' ) ),
						),
						'n2' => array(
							'name'    => __( 'Nurture 2: a story', 'stedica-crm' ),
							'subject' => __( 'How one customer did it', 'stedica-crm' ),
							'content' => self::body( array( __( 'Tell the story of a customer like them: the problem, what they tried, and what changed.', 'stedica-crm' ) ), __( 'See the story', 'stedica-crm' ) ),
						),
						'n3' => array(
							'name'    => __( 'Nurture 3: next step', 'stedica-crm' ),
							'subject' => __( 'Want to talk it through?', 'stedica-crm' ),
							'content' => self::body( array( __( 'If any of this sounds like you, we are happy to help. Book a time or simply reply.', 'stedica-crm' ) ), __( 'Get in touch', 'stedica-crm' ) ),
						),
					),
				),
			),
			'hot_lead'       => array(
				'label'       => __( 'Hot lead alert', 'stedica-crm' ),
				'description' => __( 'When a score crosses a threshold, the owner gets a task and an email.', 'stedica-crm' ),
				'group'       => 'sales',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'score_qualified',
							'settings' => array(),
						),
						'entry'   => 'every',
						'steps'   => array(
							self::step(
								'create_task',
								array(
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'title'    => __( 'Call {{first_name}} {{last_name}}', 'stedica-crm' ),
									'due_days' => 1,
									'assignee' => 'owner',
								)
							),
							self::step(
								'notify_team',
								array(
									'to'      => 'owner',
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'subject' => __( 'Hot lead: {{first_name}} {{last_name}}', 'stedica-crm' ),
									'message' => __( 'Their score just crossed a threshold. A call today is a good idea.', 'stedica-crm' ),
								)
							),
						),
					),
					'emails'     => array(),
				),
			),
			're_engage'      => array(
				'label'       => __( 'Re-engagement', 'stedica-crm' ),
				'description' => __( 'Two emails to people who have gone quiet. Choose a segment of people with no opens or clicks lately. Those who click are tagged Re-engaged; the rest are tagged Unengaged.', 'stedica-crm' ),
				'group'       => 'nurture',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'segment_entered',
							'settings' => array(),
						),
						'entry'   => 'after',
						'steps'   => array(
							self::send( 'r1' ),
							self::wait( 7 ),
							self::send( 'r2' ),
							self::wait( 7 ),
							self::step(
								'if_else',
								array( 'check' => 'clicked' ),
								array(
									'yes' => array( self::step( 'add_tag', array( 'tag_ids' => self::tag( __( 'Re-engaged', 'stedica-crm' ) ) ) ) ),
									'no'  => array( self::step( 'add_tag', array( 'tag_ids' => self::tag( __( 'Unengaged', 'stedica-crm' ) ) ) ) ),
								)
							),
						),
					),
					'emails'     => array(
						'r1' => array(
							'name'    => __( 'Re-engagement 1: we miss you', 'stedica-crm' ),
							'subject' => __( 'Still interested, {{first_name|friend}}?', 'stedica-crm' ),
							'content' => self::body( array( __( 'We have not heard from you in a while. Here is what is new since your last visit.', 'stedica-crm' ) ), __( 'See what is new', 'stedica-crm' ) ),
						),
						'r2' => array(
							'name'    => __( 'Re-engagement 2: last check', 'stedica-crm' ),
							'subject' => __( 'Should we keep writing?', 'stedica-crm' ),
							'content' => self::body( array( __( 'If these emails are still useful, click below and we will keep them coming. If not, you can unsubscribe at the bottom of this email.', 'stedica-crm' ) ), __( 'Yes, keep me posted', 'stedica-crm' ) ),
						),
					),
				),
			),
			'birthday'       => array(
				'label'       => __( 'Birthday', 'stedica-crm' ),
				'description' => __( 'A greeting every year on the contact’s birthday.', 'stedica-crm' ),
				'group'       => 'dates',
				'requires'    => array( 'date_field' ),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'date_field',
							'settings' => array(
								'field'  => self::date_field(),
								'repeat' => 'yearly',
								'offset' => 0,
							),
						),
						'entry'   => 'every',
						'steps'   => array( self::step( 'wait_time', array( 'time' => '09:00' ) ), self::send( 'b1' ) ),
					),
					'emails'     => array(
						'b1' => array(
							'name'    => __( 'Birthday greeting', 'stedica-crm' ),
							'subject' => __( 'Happy birthday, {{first_name|friend}}!', 'stedica-crm' ),
							'content' => self::body( array( __( 'Everyone here wishes you a very happy birthday. Have a wonderful day.', 'stedica-crm' ) ) ),
						),
					),
				),
			),
			'first_order'    => array(
				'label'       => __( 'First-order welcome', 'stedica-crm' ),
				'description' => __( 'A welcome after a customer’s first order, and a tip a week later.', 'stedica-crm' ),
				'group'       => 'store',
				'requires'    => array( 'woocommerce' ),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'order_placed',
							'settings' => array( 'first' => true ),
						),
						'entry'   => 'once',
						'steps'   => array( self::wait( 1, 'hours' ), self::send( 'f1' ), self::wait( 7 ), self::send( 'f2' ) ),
					),
					'emails'     => array(
						'f1' => array(
							'name'    => __( 'First order 1: welcome', 'stedica-crm' ),
							'subject' => __( 'Welcome, and thank you for your first order', 'stedica-crm' ),
							'content' => self::body( array( __( 'Thank you for choosing us. Your order is on its way through; you will get the usual order emails as it moves along.', 'stedica-crm' ) ) ),
						),
						'f2' => array(
							'name'    => __( 'First order 2: getting the most from it', 'stedica-crm' ),
							'subject' => __( 'Getting the most from your purchase', 'stedica-crm' ),
							'content' => self::body( array( __( 'A few tips to get the most from what you bought. Replace this with care instructions, a how-to or a short video.', 'stedica-crm' ) ), __( 'Visit the shop', 'stedica-crm' ), self::shop_url() ),
						),
					),
				),
			),
			'post_purchase'  => array(
				'label'       => __( 'Thank-you and review request', 'stedica-crm' ),
				'description' => __( 'Thanks when an order is completed, and a request for a review a week later.', 'stedica-crm' ),
				'group'       => 'store',
				'requires'    => array( 'woocommerce' ),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'order_completed',
							'settings' => array(),
						),
						'entry'   => 'every',
						'steps'   => array( self::send( 'p1' ), self::wait( 7 ), self::send( 'p2' ) ),
					),
					'emails'     => array(
						'p1' => array(
							'name'    => __( 'Order completed: thank you', 'stedica-crm' ),
							'subject' => __( 'Thank you for your order', 'stedica-crm' ),
							'content' => self::body( array( __( 'Your order is complete. Thank you for shopping with us.', 'stedica-crm' ) ) ),
						),
						'p2' => array(
							'name'    => __( 'Review request', 'stedica-crm' ),
							'subject' => __( 'How did we do?', 'stedica-crm' ),
							'content' => self::body( array( __( 'We would love to know what you think of your purchase. A short review helps other shoppers and helps us improve.', 'stedica-crm' ) ), __( 'Leave a review', 'stedica-crm' ), self::shop_url() ),
						),
					),
				),
			),
			'win_back'       => array(
				'label'       => __( 'Win-back after 90 days', 'stedica-crm' ),
				'description' => __( 'Two emails to customers who have not ordered for 90 days. A new order resets the clock.', 'stedica-crm' ),
				'group'       => 'store',
				'requires'    => array( 'woocommerce' ),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'order_placed',
							'settings' => array(),
						),
						'entry'   => 'every',
						'steps'   => array(
							self::step(
								'wait_event',
								array(
									'kind'   => 'event',
									'event'  => array(
										'key'      => 'order_placed',
										'settings' => array(),
									),
									'amount' => 90,
									'unit'   => 'days',
								),
								array(
									'yes' => array(),
									'no'  => array( self::send( 'wb1' ), self::wait( 14 ), self::send( 'wb2' ) ),
								)
							),
						),
					),
					'emails'     => array(
						'wb1' => array(
							'name'    => __( 'Win-back 1: it has been a while', 'stedica-crm' ),
							'subject' => __( 'It has been a while, {{first_name|friend}}', 'stedica-crm' ),
							'content' => self::body( array( __( 'We have added new things since your last order. Come and have a look.', 'stedica-crm' ) ), __( 'Visit the shop', 'stedica-crm' ), self::shop_url() ),
						),
						'wb2' => array(
							'name'    => __( 'Win-back 2: still here', 'stedica-crm' ),
							'subject' => __( 'We are still here when you need us', 'stedica-crm' ),
							'content' => self::body( array( __( 'If there is anything we could do better, just reply and tell us.', 'stedica-crm' ) ), __( 'Visit the shop', 'stedica-crm' ), self::shop_url() ),
						),
					),
				),
			),
			'deal_follow_up' => array(
				'label'       => __( 'New deal follow-up', 'stedica-crm' ),
				'description' => __( 'Tasks for the owner to follow up on a new deal, and again a week later.', 'stedica-crm' ),
				'group'       => 'sales',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'deal_created',
							'settings' => array(),
						),
						'entry'   => 'every',
						'steps'   => array(
							self::step(
								'create_task',
								array(
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'title'    => __( 'Follow up with {{first_name}} {{last_name}}', 'stedica-crm' ),
									'due_days' => 2,
									'assignee' => 'owner',
								)
							),
							self::wait( 7 ),
							self::step(
								'create_task',
								array(
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'title'    => __( 'Check in again with {{first_name}} {{last_name}}', 'stedica-crm' ),
									'due_days' => 1,
									'assignee' => 'owner',
								)
							),
						),
					),
					'emails'     => array(),
				),
			),
			'deal_won'       => array(
				'label'       => __( 'Deal won onboarding', 'stedica-crm' ),
				'description' => __( 'A welcome email to the new customer and a kick-off task for the owner when a deal is won.', 'stedica-crm' ),
				'group'       => 'sales',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'deal_won',
							'settings' => array(),
						),
						'entry'   => 'every',
						'steps'   => array(
							self::send( 'd1' ),
							self::step(
								'create_task',
								array(
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'title'    => __( 'Book a kick-off call with {{first_name}} {{last_name}}', 'stedica-crm' ),
									'due_days' => 1,
									'assignee' => 'owner',
								)
							),
							self::wait( 14 ),
							self::send( 'd2' ),
						),
					),
					'emails'     => array(
						'd1' => array(
							'name'    => __( 'Onboarding 1: welcome aboard', 'stedica-crm' ),
							'subject' => __( 'Welcome aboard, {{first_name|friend}}', 'stedica-crm' ),
							'content' => self::body( array( __( 'Thank you for choosing us. Your contact will be in touch shortly to plan the first steps together.', 'stedica-crm' ) ) ),
						),
						'd2' => array(
							'name'    => __( 'Onboarding 2: how is it going?', 'stedica-crm' ),
							'subject' => __( 'How is it going so far?', 'stedica-crm' ),
							'content' => self::body( array( __( 'Two weeks in, we would like to hear how things are going. Reply with any questions.', 'stedica-crm' ) ) ),
						),
					),
				),
			),
			'form_thanks'    => array(
				'label'       => __( 'Form sign-up thank-you', 'stedica-crm' ),
				'description' => __( 'A thank-you email after someone submits a form.', 'stedica-crm' ),
				'group'       => 'nurture',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'form_submitted',
							'settings' => array(),
						),
						'entry'   => 'every',
						'steps'   => array( self::send( 't1' ) ),
					),
					'emails'     => array(
						't1' => array(
							'name'    => __( 'Form thank-you', 'stedica-crm' ),
							'subject' => __( 'Thank you for getting in touch', 'stedica-crm' ),
							'content' => self::body( array( __( 'We have your details and will be in touch soon.', 'stedica-crm' ) ) ),
						),
					),
				),
			),
			'webhook_to_crm' => array(
				'label'       => __( 'Webhook to CRM', 'stedica-crm' ),
				'description' => __( 'Another service sends people to this automation’s address; each one is saved as a contact, tagged and noted, and the owner is told.', 'stedica-crm' ),
				'group'       => 'other',
				'requires'    => array(),
				'build'       => static fn(): array => array(
					'definition' => array(
						'trigger' => array(
							'key'      => 'webhook',
							'settings' => array( 'tag_ids' => self::tag( __( 'From webhook', 'stedica-crm' ) ) ),
						),
						'entry'   => 'every',
						'steps'   => array(
							self::step( 'add_note', array( 'text' => __( 'Arrived through the webhook automation.', 'stedica-crm' ) ) ),
							self::step(
								'notify_team',
								array(
									'to'      => 'owner',
									/* translators: {{first_name}} and {{last_name}} are merge tags: keep them as they are. */
									'subject' => __( 'New contact from a webhook: {{first_name}} {{last_name}}', 'stedica-crm' ),
									'message' => __( 'A contact arrived through the webhook automation.', 'stedica-crm' ),
								)
							),
						),
					),
					'emails'     => array(),
				),
			),
		);
	}
}
