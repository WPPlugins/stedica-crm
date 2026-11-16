<?php
/**
 * The migration sources.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

use Stedica\CRM\Import\Sources\FluentCRM;
use Stedica\CRM\Import\Sources\FunnelKit;
use Stedica\CRM\Import\Sources\Groundhogg;
use Stedica\CRM\Import\Sources\HubSpot;
use Stedica\CRM\Import\Sources\Jetpack_CRM;
use Stedica\CRM\Import\Sources\Mailchimp;
use Stedica\CRM\Import\Sources\MailPoet;
use Stedica\CRM\Import\Sources\WP_CRM_System;
use Stedica\CRM\Import\Sources\WP_ERP;
use Stedica\CRM\Import\Sources\WP_Users;

defined( 'ABSPATH' ) || exit;

/**
 * Every place contacts can be imported from, apart from a CSV file. Extensions add their
 * own with the `stedica_crm_importers` filter.
 */
final class Importers {

	/**
	 * Every source, keyed by key.
	 *
	 * @return array<string, Source>
	 */
	public static function all(): array {
		$sources = array();
		foreach ( array( new FluentCRM(), new Jetpack_CRM(), new WP_ERP(), new WP_CRM_System(), new Groundhogg(), new MailPoet(), new FunnelKit(), new HubSpot(), new Mailchimp(), new WP_Users() ) as $source ) {
			$sources[ $source->key() ] = $source;
		}

		/**
		 * Filters the migration sources. Add an instance of a class that extends
		 * Stedica\CRM\Import\Source, keyed by its key(). Each says whether it is available on
		 * this site, previews what it would bring, and yields normalised records in batches;
		 * the CRM's importer does the writing.
		 *
		 * @param array<mixed> $sources Sources by key. Anything that is not a Source, or whose key is
		 *                            not lowercase letters, digits and underscores, is dropped.
		 */
		$filtered = (array) apply_filters( 'stedica_crm_importers', $sources );
		$clean    = array();
		foreach ( $filtered as $source ) {
			if ( $source instanceof Source && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $source->key() ) ) {
				$clean[ $source->key() ] = $source;
			}
		}
		return $clean;
	}

	/**
	 * One source, or null.
	 *
	 * @param string $key Source key.
	 */
	public static function get( string $key ): ?Source {
		return self::all()[ $key ] ?? null;
	}
}
