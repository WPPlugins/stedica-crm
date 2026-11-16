<?php
/**
 * Copying automations, and moving them between sites as JSON.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Name lookups on the plugin's own tables, once per import.

/**
 * An export is the definition as it is, plus the name of everything it points at (tags,
 * lists, segments, forms, campaigns, other automations, users, pipelines and stages,
 * products) and a copy of each of its emails. Importing finds each thing by name on this
 * site; tags and lists that do not exist yet are created, anything else that cannot be
 * found is left empty for the person to choose. An import is always a draft. Webhook
 * secrets are never exported.
 *
 * Conditions (in "If / else", "Wait until" and goals) are copied as they are: on another
 * site they may point at different tags or lists, so the builder asks to check them.
 */
final class Transfer {

	public const FORMAT = 'stedica-crm-automation';

	/**
	 * Field kinds that hold a list of ids.
	 */
	private const ID_LISTS = array( 'tags', 'lists', 'forms', 'campaigns', 'users', 'products', 'categories', 'deal_stages' );

	/**
	 * Field kinds that hold one id.
	 */
	private const IDS = array( 'tag', 'list', 'user', 'segment', 'automation', 'email', 'deal_stage', 'pipeline', 'assignee' );

	/**
	 * An automation as a portable array.
	 *
	 * @param array<string, mixed> $automation Automation.
	 * @return array<string, mixed>
	 */
	public static function export( array $automation ): array {
		$refs       = array();
		$definition = self::map(
			(array) $automation['definition'],
			static function ( string $kind, int $id ) use ( &$refs ): int {
				$refs[ $kind . ':' . $id ] = self::name_of( $kind, $id );
				return $id;
			}
		);
		$definition = self::without_secrets( $definition );
		$emails     = array();
		foreach ( Definition::email_ids( $definition ) as $email_id ) {
			$email = Repo_Campaigns::find( $email_id, Scope::everything() );
			if ( null !== $email ) {
				$emails[ (string) $email_id ] = array(
					'name'       => (string) $email['name'],
					'subject'    => (string) $email['subject'],
					'preheader'  => (string) $email['preheader'],
					'from_name'  => (string) $email['from_name'],
					'from_email' => (string) $email['from_email'],
					'reply_to'   => (string) $email['reply_to'],
					'content'    => (string) $email['content'],
					'design'     => $email['design'],
				);
			}
		}
		return array(
			'format'      => self::FORMAT,
			'version'     => 1,
			'plugin'      => STEDICA_CRM_VERSION,
			'name'        => (string) $automation['name'],
			'description' => (string) $automation['description'],
			'definition'  => $definition,
			'refs'        => array_filter( $refs, static fn( $name ) => '' !== $name ),
			'emails'      => (object) $emails,
		);
	}

	/**
	 * Creates a draft from an export.
	 *
	 * @param mixed  $data Decoded export.
	 * @param string $name Name for the new automation, or "" to keep the exported one.
	 * @return array<string, mixed>|WP_Error The new automation.
	 */
	public static function import( $data, string $name = '' ) {
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) || ! is_array( $data['definition'] ?? null ) ) {
			return new WP_Error( 'stedica_crm_automation_import', __( 'This file is not a Stedica CRM automation.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$created = Repo_Automations::create(
			array(
				'name'        => '' !== $name ? $name : (string) ( $data['name'] ?? '' ),
				'description' => (string) ( $data['description'] ?? '' ),
				'definition'  => array(),
				'owner_id'    => get_current_user_id() > 0 ? get_current_user_id() : null,
			),
			Scope::everything()
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$id   = (int) $created['id'];
		$refs = is_array( $data['refs'] ?? null ) ? $data['refs'] : array();
		// An object when it comes from export() directly, an array when decoded from JSON.
		$emails = is_array( $data['emails'] ?? null ) || is_object( $data['emails'] ?? null ) ? (array) $data['emails'] : array();
		$copies = array();
		foreach ( $emails as $old_id => $email ) {
			if ( ! is_array( $email ) ) {
				continue;
			}
			$copy = Repo_Campaigns::create(
				array(
					'type'       => 'automation',
					'name'       => (string) ( $email['name'] ?? '' ),
					'subject'    => (string) ( $email['subject'] ?? '' ),
					'preheader'  => (string) ( $email['preheader'] ?? '' ),
					'from_name'  => (string) ( $email['from_name'] ?? '' ),
					'from_email' => is_email( (string) ( $email['from_email'] ?? '' ) ) ? (string) $email['from_email'] : '',
					'reply_to'   => is_email( (string) ( $email['reply_to'] ?? '' ) ) ? (string) $email['reply_to'] : '',
					'content'    => (string) ( $email['content'] ?? '' ),
					'design'     => is_array( $email['design'] ?? null ) ? $email['design'] : array(),
					'settings'   => array( 'automation_id' => $id ),
					'owner_id'   => get_current_user_id() > 0 ? get_current_user_id() : null,
				),
				Scope::everything()
			);
			if ( ! is_wp_error( $copy ) ) {
				$copies[ (int) $old_id ] = (int) $copy['id'];
			}
		}
		$definition = self::map(
			Definition::clean( $data['definition'] ),
			static function ( string $kind, int $old ) use ( $refs, $copies ): int {
				if ( 'email' === $kind ) {
					return $copies[ $old ] ?? 0;
				}
				$ref = $refs[ $kind . ':' . $old ] ?? null;
				return is_string( $ref ) ? self::find_by_name( $kind, $ref ) : 0;
			}
		);
		$saved      = Repo_Automations::update( $id, array( 'definition' => $definition ), (int) $created['version'], Scope::everything() );
		return $saved;
	}

	/**
	 * Copies an automation, with its emails, as a draft.
	 *
	 * @param array<string, mixed> $automation Automation.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function duplicate( array $automation ) {
		/* translators: %s: automation name. */
		return self::import( self::export( $automation ), mb_substr( sprintf( __( 'Copy of %s', 'stedica-crm' ), (string) $automation['name'] ), 0, 190 ) );
	}

	/**
	 * The definition with every reference passed through a function.
	 *
	 * @param array<string, mixed>       $definition Definition.
	 * @param callable(string, int): int $mapper         Maps a kind and an id to an id (0 drops it).
	 * @return array<string, mixed>
	 */
	public static function map( array $definition, callable $mapper ): array {
		$trigger = Triggers::all()[ (string) ( $definition['trigger']['key'] ?? '' ) ] ?? null;
		if ( null !== $trigger && is_array( $definition['trigger']['settings'] ?? null ) ) {
			$definition['trigger']['settings'] = self::map_fields( $trigger['fields'], $definition['trigger']['settings'], $mapper );
		}
		$definition['steps'] = self::map_steps( (array) ( $definition['steps'] ?? array() ), $mapper );
		return $definition;
	}

	/**
	 * Steps with their references mapped, branches included.
	 *
	 * @param array<mixed>               $steps Steps.
	 * @param callable(string, int): int $mapper    Mapper.
	 * @return list<array<string, mixed>>
	 */
	private static function map_steps( array $steps, callable $mapper ): array {
		$specs = Steps::all();
		$out   = array();
		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$spec = $specs[ (string) ( $step['type'] ?? '' ) ] ?? null;
			if ( null !== $spec && is_array( $step['settings'] ?? null ) ) {
				$step['settings'] = self::map_fields( $spec['fields'], $step['settings'], $mapper );
			}
			if ( null !== $spec && null !== $spec['paths'] && is_array( $step['paths'] ?? null ) ) {
				foreach ( $step['paths'] as $i => $path ) {
					if ( is_array( $path ) && is_array( $path['settings'] ?? null ) ) {
						$step['paths'][ $i ]['settings'] = self::map_fields( $spec['paths']['fields'], $path['settings'], $mapper );
					}
				}
			}
			$step  = Definition::map_children( $step, static fn( array $inner ): array => self::map_steps( $inner, $mapper ) );
			$out[] = $step;
		}
		return $out;
	}

	/**
	 * Settings with their references mapped.
	 *
	 * @param array<mixed>               $fields Field specs.
	 * @param array<mixed>               $values Values.
	 * @param callable(string, int): int $mapper     Mapper.
	 * @return array<mixed>
	 */
	private static function map_fields( array $fields, array $values, callable $mapper ): array {
		foreach ( $fields as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			if ( '' === $key || ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$kind = (string) ( $field['kind'] ?? '' );
			if ( 'event' === $kind && is_array( $values[ $key ] ) ) {
				$trigger = Triggers::all()[ (string) ( $values[ $key ]['key'] ?? '' ) ] ?? null;
				if ( null !== $trigger && is_array( $values[ $key ]['settings'] ?? null ) ) {
					$values[ $key ]['settings'] = self::map_fields( $trigger['fields'], $values[ $key ]['settings'], $mapper );
				}
			} elseif ( in_array( $kind, self::ID_LISTS, true ) && is_array( $values[ $key ] ) ) {
				$values[ $key ] = array_values( array_filter( array_map( static fn( $id ) => $mapper( $kind, (int) $id ), $values[ $key ] ) ) );
			} elseif ( 'assignee' === $kind ) {
				// "owner", or a user's id as a string.
				if ( ctype_digit( (string) $values[ $key ] ) ) {
					$user           = $mapper( 'user', (int) $values[ $key ] );
					$values[ $key ] = $user > 0 ? (string) $user : 'owner';
				}
			} elseif ( in_array( $kind, self::IDS, true ) && is_numeric( $values[ $key ] ) && (int) $values[ $key ] > 0 ) {
				$values[ $key ] = $mapper( $kind, (int) $values[ $key ] );
			}
		}
		return $values;
	}

	/**
	 * The definition without webhook secrets.
	 *
	 * @param array<string, mixed> $definition Definition.
	 * @return array<string, mixed>
	 */
	private static function without_secrets( array $definition ): array {
		$strip               = static function ( array $steps ) use ( &$strip ): array {
			foreach ( $steps as &$step ) {
				if ( 'webhook' === ( $step['type'] ?? '' ) ) {
					$step['settings']['secret'] = '';
				}
				$step = Definition::map_children( $step, $strip );
			}
			return $steps;
		};
		$definition['steps'] = $strip( (array) $definition['steps'] );
		return $definition;
	}

	/**
	 * What a reference is called on this site, or "".
	 *
	 * @param string $kind Field kind.
	 * @param int    $id   Id.
	 */
	private static function name_of( string $kind, int $id ): string {
		global $wpdb;
		switch ( $kind ) {
			case 'tags':
			case 'tag':
				return Repo_Tags::name( $id );
			case 'lists':
			case 'list':
				return Repo_Lists::name( $id );
			case 'segment':
				return (string) ( Repo_Segments::find( $id )['name'] ?? '' );
			case 'forms':
				return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', Schema::table( 'forms' ), $id ) );
			case 'campaigns':
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM %i WHERE id = %d AND type = 'campaign'", Schema::table( 'campaigns' ), $id ) );
			case 'automation':
				return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', Schema::table( 'automations' ), $id ) );
			case 'users':
			case 'user':
				$user = get_userdata( $id );
				return false === $user ? '' : (string) $user->user_login;
			case 'products':
				return 'product' === get_post_type( $id ) ? get_the_title( $id ) : '';
			case 'categories':
				$term = get_term( $id, 'product_cat' );
				return $term instanceof \WP_Term ? $term->name : '';
			case 'pipeline':
				return (string) ( Pipelines::find( $id )['name'] ?? '' );
			case 'deal_stages':
			case 'deal_stage':
				$stage = Pipelines::stage( $id );
				return null === $stage ? '' : (string) wp_json_encode( array( (string) ( Pipelines::find( (int) $stage['pipeline_id'] )['name'] ?? '' ), (string) $stage['name'] ) );
		}
		return '';
	}

	/**
	 * The id of what is called this on this site, or 0. Tags and lists are created.
	 *
	 * @param string $kind Field kind.
	 * @param string $name Name.
	 */
	private static function find_by_name( string $kind, string $name ): int {
		global $wpdb;
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return 0;
		}
		switch ( $kind ) {
			case 'tags':
			case 'tag':
				return (int) ( Repo_Tags::ensure( array( $name ) )[0] ?? 0 );
			case 'lists':
			case 'list':
				foreach ( Repo_Lists::all() as $list ) {
					if ( $list['name'] === $name ) {
						return (int) $list['id'];
					}
				}
				$created = Repo_Lists::create( $name );
				return is_wp_error( $created ) ? 0 : (int) $created['id'];
			case 'segment':
				foreach ( Repo_Segments::all() as $segment ) {
					if ( $segment['name'] === $name ) {
						return (int) $segment['id'];
					}
				}
				return 0;
			case 'forms':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s ORDER BY id ASC LIMIT 1', Schema::table( 'forms' ), $name ) );
			case 'campaigns':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE name = %s AND type = 'campaign' ORDER BY id ASC LIMIT 1", Schema::table( 'campaigns' ), $name ) );
			case 'automation':
				return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s ORDER BY id ASC LIMIT 1', Schema::table( 'automations' ), $name ) );
			case 'users':
			case 'user':
				$user = get_user_by( 'login', $name );
				return false === $user ? 0 : (int) $user->ID;
			case 'products':
				$ids = get_posts(
					array(
						'post_type'      => 'product',
						'title'          => $name,
						'posts_per_page' => 1,
						'fields'         => 'ids',
					)
				);
				return (int) ( $ids[0] ?? 0 );
			case 'categories':
				$term = get_term_by( 'name', $name, 'product_cat' );
				return $term instanceof \WP_Term ? (int) $term->term_id : 0;
			case 'pipeline':
				foreach ( Pipelines::all() as $pipeline ) {
					if ( $pipeline['name'] === $name ) {
						return (int) $pipeline['id'];
					}
				}
				return 0;
			case 'deal_stages':
			case 'deal_stage':
				$pair = json_decode( $name, true );
				if ( ! is_array( $pair ) || 2 !== count( $pair ) ) {
					return 0;
				}
				foreach ( Pipelines::all() as $pipeline ) {
					foreach ( $pipeline['stages'] as $stage ) {
						if ( $pipeline['name'] === $pair[0] && $stage['name'] === $pair[1] ) {
							return (int) $stage['id'];
						}
					}
				}
				return 0;
		}
		return 0;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
