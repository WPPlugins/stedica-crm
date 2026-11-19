<?php
/**
 * Scoring templates.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Tracking\Page_Groups;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Ready-made rules for six kinds of business. Applying one creates the page groups its rules
 * use (or reuses groups with the same name), replaces both models' rules and the thresholds,
 * and re-scores everyone. Everything stays editable afterwards.
 */
final class Templates {

	/**
	 * Every template, translated.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$groups = self::groups();
		$fit    = self::fit_rules();
		$any    = static fn( string $name, int $points, int $cap, string $period ) => self::eng( $name, 'page_view', '', $points, $cap, $period );
		$page   = static fn( string $group, string $name, int $points, int $cap, string $period ) => self::eng( $name, 'page_view', '@' . $group, $points, $cap, $period );
		$common = array(
			'return'      => self::eng( __( 'Came back on another day', 'stedica-crm' ), 'return_visit', '', 5, 15, 'week' ),
			'form'        => self::eng( __( 'Sent a form', 'stedica-crm' ), 'form_submitted', '', 20, 0, '' ),
			'search'      => self::eng( __( 'Searched the site', 'stedica-crm' ), 'site_search', '', 3, 9, 'day' ),
			'email'       => self::eng( __( 'Clicked a link in an email', 'stedica-crm' ), 'email_clicked', '', 5, 15, 'week' ),
			'unsubscribe' => self::eng( __( 'Unsubscribed from a list', 'stedica-crm' ), 'list_unsubscribed', '', -15, 0, '' ),
			'subscribe'   => self::eng( __( 'Subscribed to a list', 'stedica-crm' ), 'list_subscribed', '', 10, 10, 'ever' ),
			'meeting'     => self::eng( __( 'Had a meeting', 'stedica-crm' ), 'activity_logged', 'meeting', 15, 0, '' ),
			'call'        => self::eng( __( 'Had a call', 'stedica-crm' ), 'activity_logged', 'call', 10, 0, '' ),
			'careers'     => self::eng( __( 'Looked at job openings', 'stedica-crm' ), 'page_view', '@careers', -10, 20, 'month' ),
			'browse'      => $any( __( 'Viewed any page', 'stedica-crm' ), 1, 5, 'day' ),
		);
		$mql    = static fn( string $grade, int $engagement, array $from = array( 'subscriber', 'lead' ), string $to = 'mql', bool $notify = true ) => array(
			'name'           => __( 'Marketing qualified', 'stedica-crm' ),
			'min_grade'      => $grade,
			'min_engagement' => $engagement,
			'from_stages'    => $from,
			'to_stage'       => $to,
			'notify'         => $notify,
		);

		$templates = array(
			'b2b'       => array(
				'name'           => __( 'B2B services', 'stedica-crm' ),
				'description'    => __( 'Consultancies, firms and service companies selling to other businesses.', 'stedica-crm' ),
				'half_life_days' => 30,
				'page_groups'    => array( 'pricing', 'services', 'cases', 'contact', 'careers' ),
				'fit'            => array( $fit['title'], $fit['business'], $fit['company'], $fit['phone'], $fit['free'], $fit['disposable'], $fit['role'], $fit['student'] ),
				'engagement'     => array(
					$page( 'pricing', __( 'Viewed pricing', 'stedica-crm' ), 10, 20, 'week' ),
					$page( 'services', __( 'Viewed services', 'stedica-crm' ), 3, 9, 'day' ),
					$page( 'cases', __( 'Read a case study', 'stedica-crm' ), 5, 15, 'week' ),
					$page( 'contact', __( 'Viewed the contact page', 'stedica-crm' ), 5, 10, 'week' ),
					$common['browse'],
					$common['return'],
					$common['form'],
					$common['search'],
					$common['meeting'],
					$common['call'],
					$common['careers'],
					$common['email'],
					$common['unsubscribe'],
				),
				'thresholds'     => array( $mql( 'B', 40 ) ),
			),
			'saas'      => array(
				'name'           => __( 'Software (SaaS)', 'stedica-crm' ),
				'description'    => __( 'Subscription software with a pricing page, demos and documentation.', 'stedica-crm' ),
				'half_life_days' => 21,
				'page_groups'    => array( 'pricing', 'demo', 'docs', 'cases', 'careers' ),
				'fit'            => array( $fit['business'], $fit['title'], $fit['company'], $fit['free'], $fit['disposable'], $fit['student'] ),
				'engagement'     => array(
					$page( 'pricing', __( 'Viewed pricing', 'stedica-crm' ), 10, 20, 'week' ),
					$page( 'demo', __( 'Looked at a demo', 'stedica-crm' ), 20, 20, 'week' ),
					$page( 'docs', __( 'Read the documentation', 'stedica-crm' ), 2, 10, 'week' ),
					$page( 'cases', __( 'Read a case study', 'stedica-crm' ), 5, 15, 'week' ),
					$common['browse'],
					$common['return'],
					$common['form'],
					$common['search'],
					$common['meeting'],
					$common['careers'],
					$common['email'],
					$common['unsubscribe'],
				),
				'thresholds'     => array( $mql( 'B', 50 ) ),
			),
			'ecommerce' => array(
				'name'           => __( 'Online store', 'stedica-crm' ),
				'description'    => __( 'Shops selling to consumers: interest in products, orders, abandoned carts, return visits and sign-ups.', 'stedica-crm' ),
				'half_life_days' => 14,
				'page_groups'    => array( 'products', 'contact' ),
				'fit'            => array( $fit['has_email'], $fit['phone'], $fit['consent'], $fit['disposable'] ),
				'engagement'     => array(
					$page( 'products', __( 'Viewed products', 'stedica-crm' ), 2, 10, 'day' ),
					$common['browse'],
					$common['return'],
					$common['search'],
					self::eng( __( 'Sent a form', 'stedica-crm' ), 'form_submitted', '', 10, 0, '' ),
					self::eng( __( 'Placed an order', 'stedica-crm' ), 'order_placed', '', 15, 30, 'month' ),
					self::eng( __( 'Left a cart at checkout', 'stedica-crm' ), 'cart_abandoned', '', 8, 8, 'week' ),
					$common['subscribe'],
					$common['email'],
					$common['unsubscribe'],
				),
				'thresholds'     => array( $mql( 'C', 50, array( 'subscriber' ), 'lead', false ) ),
			),
			'courses'   => array(
				'name'           => __( 'Course creator', 'stedica-crm' ),
				'description'    => __( 'Online courses and memberships: course pages, pricing and newsletter sign-ups.', 'stedica-crm' ),
				'half_life_days' => 30,
				'page_groups'    => array( 'courses', 'pricing', 'blog' ),
				'fit'            => array( $fit['has_email'], $fit['consent'], $fit['phone'], $fit['disposable'] ),
				'engagement'     => array(
					$page( 'courses', __( 'Viewed a course', 'stedica-crm' ), 5, 15, 'week' ),
					$page( 'pricing', __( 'Viewed pricing', 'stedica-crm' ), 10, 20, 'week' ),
					$page( 'blog', __( 'Read the blog', 'stedica-crm' ), 1, 5, 'day' ),
					$common['return'],
					self::eng( __( 'Sent a form', 'stedica-crm' ), 'form_submitted', '', 15, 0, '' ),
					$common['subscribe'],
					$common['search'],
					$common['email'],
					$common['unsubscribe'],
				),
				'thresholds'     => array( $mql( 'C', 50 ) ),
			),
			'agency'    => array(
				'name'           => __( 'Agency', 'stedica-crm' ),
				'description'    => __( 'Marketing, design and development agencies: services, portfolio and case studies.', 'stedica-crm' ),
				'half_life_days' => 30,
				'page_groups'    => array( 'services', 'portfolio', 'cases', 'contact', 'pricing', 'careers' ),
				'fit'            => array( $fit['business'], $fit['title'], $fit['company'], $fit['phone'], $fit['free'], $fit['disposable'], $fit['student'] ),
				'engagement'     => array(
					$page( 'services', __( 'Viewed services', 'stedica-crm' ), 5, 15, 'week' ),
					$page( 'portfolio', __( 'Viewed the portfolio', 'stedica-crm' ), 3, 9, 'week' ),
					$page( 'cases', __( 'Read a case study', 'stedica-crm' ), 8, 16, 'week' ),
					$page( 'contact', __( 'Viewed the contact page', 'stedica-crm' ), 10, 10, 'week' ),
					$page( 'pricing', __( 'Viewed pricing', 'stedica-crm' ), 10, 20, 'week' ),
					$common['return'],
					$common['form'],
					$common['meeting'],
					self::eng( __( 'Looked at job openings', 'stedica-crm' ), 'page_view', '@careers', -15, 30, 'month' ),
					$common['email'],
					$common['unsubscribe'],
				),
				'thresholds'     => array( $mql( 'B', 40 ) ),
			),
			'nonprofit' => array(
				'name'           => __( 'Nonprofit', 'stedica-crm' ),
				'description'    => __( 'Charities and associations: donations, events and newsletter supporters.', 'stedica-crm' ),
				'half_life_days' => 45,
				'page_groups'    => array( 'donate', 'events', 'blog' ),
				'fit'            => array( $fit['has_email'], $fit['consent'], $fit['phone'], $fit['disposable'] ),
				'engagement'     => array(
					$page( 'donate', __( 'Viewed the donation page', 'stedica-crm' ), 15, 30, 'week' ),
					$page( 'events', __( 'Viewed events', 'stedica-crm' ), 5, 15, 'week' ),
					$page( 'blog', __( 'Read the blog', 'stedica-crm' ), 1, 5, 'day' ),
					$common['return'],
					self::eng( __( 'Sent a form', 'stedica-crm' ), 'form_submitted', '', 10, 0, '' ),
					$common['subscribe'],
					$common['email'],
					$common['unsubscribe'],
				),
				'thresholds'     => array(
					array(
						'name'           => __( 'Engaged supporter', 'stedica-crm' ),
						'min_grade'      => 'C',
						'min_engagement' => 40,
						'from_stages'    => array( 'subscriber' ),
						'to_stage'       => 'lead',
						'notify'         => true,
					),
				),
			),
		);
		foreach ( $templates as $key => $template ) {
			$templates[ $key ]['engagement'] = array_merge( $template['engagement'], self::extra( $key ) );
		}
		return $templates + array( '_groups' => $groups );
	}

	/**
	 * Engagement rules extensions add to a template, for signals they provide.
	 *
	 * @param string $key Template key.
	 * @return list<array<string, mixed>>
	 */
	private static function extra( string $key ): array {
		/**
		 * Filters the engagement rules extensions add to a scoring template. Each rule is
		 * `{name, signal, value?, points, cap?, period?}`: `signal` must be a registered scoring
		 * signal, `points` a whole number from -100 to 100 other than 0, and `period` one of day, week, month or
		 * ever when `cap` is set. Built-in rules cannot be changed or removed here.
		 *
		 * @since 1.17.0
		 *
		 * @param array<int, mixed> $rules Rules to add; empty by default.
		 * @param string            $key   Template key: b2b, saas, ecommerce, courses, agency or nonprofit.
		 */
		$rules   = (array) apply_filters( 'stedica_crm_scoring_template_rules', array(), $key );
		$signals = Signals::all();
		$out     = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$name   = sanitize_text_field( (string) ( $rule['name'] ?? '' ) );
			$signal = (string) ( $rule['signal'] ?? '' );
			$points = $rule['points'] ?? null;
			$cap    = max( 0, (int) ( $rule['cap'] ?? 0 ) );
			$period = (string) ( $rule['period'] ?? '' );
			if ( '' === $name || ! isset( $signals[ $signal ] ) || ! is_int( $points ) || 0 === $points || abs( $points ) > 100 || ( $cap > 0 && ! in_array( $period, Rules::CAP_PERIODS, true ) ) ) {
				continue;
			}
			$out[] = self::eng( $name, $signal, sanitize_text_field( (string) ( $rule['value'] ?? '' ) ), $points, $cap, $period );
		}
		return $out;
	}

	/**
	 * Templates for the screen: rules ready to simulate, with page groups that already exist
	 * filled in, and the groups that applying would create.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function previews(): array {
		$all  = self::all();
		$keys = self::existing_keys();
		$out  = array();
		foreach ( $all as $key => $template ) {
			if ( '_groups' === $key ) {
				continue;
			}
			$new = array();
			foreach ( $template['page_groups'] as $group ) {
				$name = (string) $all['_groups'][ $group ]['name'];
				if ( ! isset( $keys[ strtolower( $name ) ] ) ) {
					$new[] = $name;
				}
			}
			$out[] = array(
				'key'            => $key,
				'name'           => $template['name'],
				'description'    => $template['description'],
				'half_life_days' => $template['half_life_days'],
				'new_groups'     => $new,
				'fit'            => $template['fit'],
				'engagement'     => self::resolve( $template['engagement'], $all['_groups'], $keys, false ),
				'thresholds'     => $template['thresholds'],
			);
		}
		return $out;
	}

	/**
	 * Applies a template.
	 *
	 * @param string $key Template key.
	 * @return true|WP_Error
	 */
	public static function apply( string $key ) {
		$all = self::all();
		if ( '_groups' === $key || ! isset( $all[ $key ] ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That template does not exist.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$template = $all[ $key ];
		$groups   = Page_Groups::all();
		$keys     = self::existing_keys();
		foreach ( $template['page_groups'] as $group ) {
			$definition = $all['_groups'][ $group ];
			if ( ! isset( $keys[ strtolower( (string) $definition['name'] ) ] ) && count( $groups ) < 50 ) {
				$groups[] = $definition;
			}
		}
		$saved = Page_Groups::save( $groups );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$keys = self::existing_keys();
		foreach ( array(
			'fit'        => $template['fit'],
			'engagement' => self::resolve( $template['engagement'], $all['_groups'], $keys, true ),
		) as $kind => $rules ) {
			$result = Rules::save( $kind, $rules );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		// Stages are editable: a threshold whose stages are gone only notifies.
		$stages     = Lifecycle::keys();
		$thresholds = array();
		foreach ( $template['thresholds'] as $threshold ) {
			$threshold['from_stages'] = array_values( array_intersect( $threshold['from_stages'], $stages ) );
			if ( ! in_array( $threshold['to_stage'], $stages, true ) || ! $threshold['from_stages'] ) {
				$threshold['to_stage']    = '';
				$threshold['from_stages'] = array();
			}
			$thresholds[] = $threshold;
		}
		$result = Rules::save_settings( (int) $template['half_life_days'], $thresholds );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		Jobs::start( 'template' );
		return true;
	}

	/**
	 * Page groups the templates use.
	 *
	 * @return array<string, array{name: string, patterns: list<string>}>
	 */
	private static function groups(): array {
		$group = static fn( string $name, array $patterns ) => array(
			'name'     => $name,
			'patterns' => $patterns,
		);
		return array(
			'pricing'   => $group( __( 'Pricing', 'stedica-crm' ), array( '/pricing*', '/precios*', '/plans*', '/planes*' ) ),
			'demo'      => $group( __( 'Demo', 'stedica-crm' ), array( '/demo*', '/book*', '/agenda*' ) ),
			'contact'   => $group( __( 'Contact', 'stedica-crm' ), array( '/contact*', '/contacto*' ) ),
			'careers'   => $group( __( 'Careers', 'stedica-crm' ), array( '/careers*', '/jobs*', '/empleos*', '/vacantes*', '/trabaja*' ) ),
			'docs'      => $group( __( 'Documentation', 'stedica-crm' ), array( '/docs*', '/help*', '/ayuda*', '/documentacion*' ) ),
			'cases'     => $group( __( 'Case studies', 'stedica-crm' ), array( '/case-stud*', '/customers*', '/casos*', '/clientes*' ) ),
			'services'  => $group( __( 'Services', 'stedica-crm' ), array( '/services*', '/servicios*' ) ),
			'portfolio' => $group( __( 'Portfolio', 'stedica-crm' ), array( '/portfolio*', '/work*', '/portafolio*', '/proyectos*' ) ),
			'blog'      => $group( __( 'Blog', 'stedica-crm' ), array( '/blog*' ) ),
			'products'  => $group( __( 'Products', 'stedica-crm' ), array( '/product*', '/shop*', '/tienda*', '/producto*' ) ),
			'courses'   => $group( __( 'Courses', 'stedica-crm' ), array( '/course*', '/curso*', '/lesson*', '/leccion*' ) ),
			'donate'    => $group( __( 'Donate', 'stedica-crm' ), array( '/donate*', '/donar*', '/donativo*', '/give*' ) ),
			'events'    => $group( __( 'Events', 'stedica-crm' ), array( '/event*', '/evento*' ) ),
		);
	}

	/**
	 * Fit rules the templates share.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function fit_rules(): array {
		$rule  = static fn( string $name, int $points, array $conditions, string $combine = 'all' ) => array(
			'name'    => $name,
			'points'  => $points,
			'enabled' => true,
			'params'  => array(
				'definition' => array(
					'match'      => $combine,
					'conditions' => $conditions,
				),
			),
		);
		$title = static fn( array $words ) => array_map(
			static fn( $word ) => array(
				'field' => 'job_title',
				'op'    => 'contains',
				'value' => $word,
			),
			$words
		);
		$email = static fn( string $type ) => array(
			array(
				'field' => 'email_type',
				'op'    => 'in',
				'value' => array( $type ),
			),
		);
		return array(
			'title'      => $rule( __( 'Decision-maker job title', 'stedica-crm' ), 25, $title( array( 'director', 'manager', 'head', 'owner', 'founder', 'ceo', 'president', 'vp', 'partner', 'gerente', 'dueño', 'socio', 'jefe' ) ), 'any' ),
			'student'    => $rule( __( 'Student or intern', 'stedica-crm' ), -20, $title( array( 'student', 'intern', 'estudiante', 'becario', 'practicante' ) ), 'any' ),
			'business'   => $rule( __( 'Business email address', 'stedica-crm' ), 20, $email( 'business' ) ),
			'free'       => $rule( __( 'Free email address', 'stedica-crm' ), -10, $email( 'free' ) ),
			'role'       => $rule( __( 'Shared mailbox (info@, sales@)', 'stedica-crm' ), -5, $email( 'role' ) ),
			'disposable' => $rule( __( 'Disposable email address', 'stedica-crm' ), -40, $email( 'disposable' ) ),
			'company'    => $rule(
				__( 'Has a company', 'stedica-crm' ),
				15,
				array(
					array(
						'field' => 'company_name',
						'op'    => 'is_not_empty',
					),
				)
			),
			'phone'      => $rule(
				__( 'Has a phone number', 'stedica-crm' ),
				10,
				array(
					array(
						'field' => 'phone',
						'op'    => 'is_not_empty',
					),
				)
			),
			'has_email'  => $rule(
				__( 'Has an email address', 'stedica-crm' ),
				40,
				array(
					array(
						'field' => 'email',
						'op'    => 'is_not_empty',
					),
				)
			),
			'consent'    => $rule(
				__( 'Agreed to email marketing', 'stedica-crm' ),
				30,
				array(
					array(
						'field' => 'consent',
						'op'    => 'granted',
						'value' => 'email',
					),
				)
			),
		);
	}

	/**
	 * An engagement rule.
	 *
	 * @param string $name   Name.
	 * @param string $signal Signal.
	 * @param string $value  What it is narrowed to; "@group" is a template page group.
	 * @param int    $points Points.
	 * @param int    $cap    Limit, or 0.
	 * @param string $period Limit period.
	 * @return array<string, mixed>
	 */
	private static function eng( string $name, string $signal, string $value, int $points, int $cap, string $period ): array {
		return array(
			'name'       => $name,
			'signal'     => $signal,
			'params'     => '' === $value ? array() : array( 'value' => $value ),
			'points'     => $points,
			'cap_points' => $cap > 0 ? $cap : null,
			'cap_period' => $cap > 0 ? $period : '',
			'enabled'    => true,
		);
	}

	/**
	 * Replaces "@group" references with page group keys.
	 *
	 * @param list<array<string, mixed>>         $rules  Rules.
	 * @param array<string, array<string, mixed>> $groups Template groups.
	 * @param array<string, string>              $keys   Existing keys by lower-case name.
	 * @param bool                               $drop   Drop rules whose group does not exist.
	 * @return list<array<string, mixed>>
	 */
	private static function resolve( array $rules, array $groups, array $keys, bool $drop ): array {
		$out = array();
		foreach ( $rules as $rule ) {
			$value = (string) ( $rule['params']['value'] ?? '' );
			if ( str_starts_with( $value, '@' ) ) {
				$name = strtolower( (string) ( $groups[ substr( $value, 1 ) ]['name'] ?? '' ) );
				if ( isset( $keys[ $name ] ) ) {
					$rule['params']['value'] = $keys[ $name ];
				} elseif ( $drop ) {
					continue;
				} else {
					// Not created yet: in a simulation it matches nothing.
					$rule['params']['value'] = 'new:' . substr( $value, 1 );
				}
			}
			$out[] = $rule;
		}
		return $out;
	}

	/**
	 * Page group keys by lower-case name.
	 *
	 * @return array<string, string>
	 */
	private static function existing_keys(): array {
		$keys = array();
		foreach ( Page_Groups::all() as $group ) {
			$keys[ strtolower( (string) $group['name'] ) ] = (string) $group['key'];
		}
		return $keys;
	}
}
