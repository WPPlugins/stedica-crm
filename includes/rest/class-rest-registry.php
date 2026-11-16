<?php
/**
 * REST controller registry.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use WP_REST_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * The list of controllers to register. Extensions add theirs through the filter.
 */
final class Rest_Registry {

	/**
	 * Hooks registration.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Controller classes, after extensions have added theirs.
	 *
	 * @return list<class-string<WP_REST_Controller>>
	 */
	public static function controllers(): array {
		/**
		 * Filters the REST controllers Stedica CRM registers.
		 *
		 * @param array<mixed> $controllers Controller class names. Anything that is not a
		 *                            WP_REST_Controller subclass is dropped.
		 */
		$controllers = apply_filters(
			'stedica_crm_rest_controllers',
			array(
				Rest_Contacts::class,
				Rest_Companies::class,
				Rest_Deals::class,
				Rest_Documents::class,
				Rest_Portal::class,
				Rest_Pipelines::class,
				Rest_Products::class,
				Rest_Reports::class,
				Rest_Forms::class,
				Rest_Tracking::class,
				Rest_Consents::class,
				Rest_Scoring::class,
				Rest_Store::class,
				Rest_Campaigns::class,
				Rest_Automations::class,
				Rest_Email_Templates::class,
				Rest_Email::class,
				Rest_Tasks::class,
				Rest_Activities::class,
				Rest_Segments::class,
				Rest_Taxonomy::class,
				Rest_Imports::class,
				Rest_App::class,
				Rest_Audit::class,
				Rest_Settings::class,
				Rest_Integrations::class,
				Rest_Mailboxes::class,
				Rest_Push::class,
				Rest_Registries::class,
				Rest_Quality::class,
				Rest_Setup::class,
			)
		);
		return array_values( array_filter( (array) $controllers, static fn( $class_name ) => is_string( $class_name ) && is_subclass_of( $class_name, WP_REST_Controller::class ) ) );
	}

	/**
	 * Registers every controller's routes.
	 */
	public static function register_routes(): void {
		foreach ( self::controllers() as $class_name ) {
			( new $class_name() )->register_routes();
		}
	}
}
