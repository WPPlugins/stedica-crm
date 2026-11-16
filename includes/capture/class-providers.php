<?php
/**
 * The connected form plugins.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture;

use Stedica\CRM\Capture\Providers\Contact_Form_7;
use Stedica\CRM\Capture\Providers\Elementor_Forms;
use Stedica\CRM\Capture\Providers\Fluent_Forms;
use Stedica\CRM\Capture\Providers\Formidable;
use Stedica\CRM\Capture\Providers\Gravity_Forms;
use Stedica\CRM\Capture\Providers\Ninja_Forms;
use Stedica\CRM\Capture\Providers\Stedica_Surveys;
use Stedica\CRM\Capture\Providers\WPForms;

defined( 'ABSPATH' ) || exit;

/**
 * The form plugins the free plugin connects to, and Stedica Surveys' lead forms. Their hooks
 * are added whether or not the plugin is active; a hook that never fires costs nothing.
 */
final class Providers {

	/**
	 * Provider classes by key.
	 *
	 * @return array<string, class-string<Provider>>
	 */
	public static function all(): array {
		$providers = array();
		foreach ( array( WPForms::class, Gravity_Forms::class, Fluent_Forms::class, Contact_Form_7::class, Formidable::class, Ninja_Forms::class, Elementor_Forms::class, Stedica_Surveys::class ) as $class_name ) {
			$providers[ $class_name::key() ] = $class_name;
		}
		return $providers;
	}

	/**
	 * Hooks every provider's submission action.
	 */
	public static function register(): void {
		foreach ( self::all() as $class_name ) {
			$class_name::hook();
		}
	}

	/**
	 * One provider class, or null.
	 *
	 * @param string $key Provider key.
	 * @return class-string<Provider>|null
	 */
	public static function get( string $key ): ?string {
		return self::all()[ $key ] ?? null;
	}
}
