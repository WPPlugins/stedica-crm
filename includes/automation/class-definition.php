<?php
/**
 * An automation's definition: its trigger, who may enter, and its steps.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

defined( 'ABSPATH' ) || exit;

/**
 * A definition is:
 *
 *     {
 *       "trigger": { "key": "tag_added", "settings": { ... } },
 *       "entry": "once" | "after" | "every",
 *       "steps": [
 *         { "id": "k3f9a2", "type": "send_email", "settings": { ... } },
 *         { "id": "p0x7c1", "type": "if_else", "settings": { ... }, "yes": [ ... ], "no": [ ... ] },
 *         { "id": "m2c8d0", "type": "a_split", "settings": { ... },
 *           "paths": [ { "id": "a", "label": "A", "settings": { ... }, "steps": [ ... ] }, ... ] }
 *       ]
 *     }
 *
 * Steps run top to bottom. A step that branches (if/else, wait for an event, a step with
 * paths) is the last of its list: its branches carry on, and they never join again. Step ids are kept when the
 * definition changes, so figures add up per step across versions.
 */
final class Definition {

	/**
	 * Most steps in one automation.
	 */
	public const MAX_STEPS = 200;

	/**
	 * Deepest nesting of branches.
	 */
	public const MAX_DEPTH = 12;

	/**
	 * Most paths on one step, "otherwise" included.
	 */
	public const MAX_PATHS = 6;

	/**
	 * Who may enter: once ever, again after finishing, or every time.
	 */
	public const ENTRY = array( 'once', 'after', 'every' );

	/**
	 * A definition in its stored shape. Unknown step types are kept out; broken structure is
	 * repaired (a step after a branching step is dropped, missing ids are added).
	 *
	 * @param mixed $definition Submitted definition.
	 * @return array{trigger: array{key: string, settings: array<string, mixed>}, entry: string, steps: list<array<string, mixed>>}
	 */
	public static function clean( $definition ): array {
		$definition = is_array( $definition ) ? $definition : array();
		$trigger    = is_array( $definition['trigger'] ?? null ) ? $definition['trigger'] : array();
		$key        = is_scalar( $trigger['key'] ?? null ) ? (string) $trigger['key'] : '';
		$key        = isset( Triggers::all()[ $key ] ) ? $key : '';
		$entry      = in_array( $definition['entry'] ?? '', self::ENTRY, true ) ? (string) $definition['entry'] : 'after';
		$seen       = array();
		$count      = 0;
		return array(
			'trigger' => array(
				'key'      => $key,
				'settings' => '' === $key ? array() : Triggers::clean_settings( $key, (array) ( $trigger['settings'] ?? array() ) ),
			),
			'entry'   => $entry,
			'steps'   => self::clean_list( is_array( $definition['steps'] ?? null ) ? $definition['steps'] : array(), 0, $seen, $count ),
		);
	}

	/**
	 * One list of steps.
	 *
	 * @param array<mixed>        $steps Submitted steps.
	 * @param int                 $depth Nesting depth.
	 * @param array<string, bool> $seen  Ids used so far.
	 * @param int                 $count Steps so far.
	 * @return list<array<string, mixed>>
	 */
	private static function clean_list( array $steps, int $depth, array &$seen, int &$count ): array {
		$out = array();
		if ( $depth > self::MAX_DEPTH ) {
			return $out;
		}
		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) || $count >= self::MAX_STEPS ) {
				continue;
			}
			$type = is_scalar( $step['type'] ?? null ) ? (string) $step['type'] : '';
			$spec = Steps::all()[ $type ] ?? null;
			if ( null === $spec ) {
				continue;
			}
			$id = is_scalar( $step['id'] ?? null ) ? strtolower( (string) $step['id'] ) : '';
			if ( 1 !== preg_match( '/^[a-z0-9]{4,20}$/', $id ) || isset( $seen[ $id ] ) ) {
				$id = self::new_id( $seen );
			}
			$seen[ $id ] = true;
			++$count;
			$clean = array(
				'id'       => $id,
				'type'     => $type,
				'settings' => Fields::clean( $spec['fields'], (array) ( $step['settings'] ?? array() ) ),
			);
			if ( null !== $spec['paths'] ) {
				$clean['paths'] = self::clean_paths( $spec['paths'], is_array( $step['paths'] ?? null ) ? $step['paths'] : array(), $depth, $seen, $count );
				$out[]          = $clean;
				break;
			}
			if ( ! empty( $spec['branches'] ) ) {
				$clean['yes'] = self::clean_list( is_array( $step['yes'] ?? null ) ? $step['yes'] : array(), $depth + 1, $seen, $count );
				$clean['no']  = self::clean_list( is_array( $step['no'] ?? null ) ? $step['no'] : array(), $depth + 1, $seen, $count );
				$out[]        = $clean;
				// Branches never join again: nothing can follow a branching step.
				break;
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * A step's paths: each with an id (up to 10 letters and digits, unique on the step), a
	 * label, its own settings and its steps. Paths past the most allowed are dropped; with an
	 * "otherwise" path, it is always last, with the id "else" and no label of its own.
	 *
	 * @param array{min: int, max: int, fields: list<array<string, mixed>>, otherwise: string} $spec  The step type's paths.
	 * @param array<mixed>                                                                      $paths Submitted paths.
	 * @param int                                                                               $depth Depth of the step.
	 * @param array<string, bool>                                                               $seen  Step ids used so far.
	 * @param int                                                                               $count Steps so far.
	 * @return list<array{id: string, label: string, settings: array<string, mixed>, steps: list<array<string, mixed>>}>
	 */
	private static function clean_paths( array $spec, array $paths, int $depth, array &$seen, int &$count ): array {
		$out   = array();
		$ids   = array( 'else' => true );
		$else  = null;
		$named = 0;
		foreach ( $paths as $path ) {
			if ( ! is_array( $path ) ) {
				continue;
			}
			$id = is_scalar( $path['id'] ?? null ) ? strtolower( (string) $path['id'] ) : '';
			if ( 'else' === $id ) {
				$else = $path;
				continue;
			}
			if ( $named >= $spec['max'] ) {
				continue;
			}
			if ( 1 !== preg_match( '/^[a-z0-9]{1,10}$/', $id ) || isset( $ids[ $id ] ) ) {
				$id = self::new_path_id( $ids );
			}
			$ids[ $id ] = true;
			++$named;
			$out[] = self::clean_path( $id, $spec['fields'], $path, $depth, $seen, $count );
		}
		if ( '' !== $spec['otherwise'] ) {
			$out[] = self::clean_path( 'else', array(), (array) $else, $depth, $seen, $count );
		}
		return $out;
	}

	/**
	 * One path.
	 *
	 * @param string                     $id     Its id.
	 * @param list<array<string, mixed>> $fields Its settings' fields.
	 * @param array<mixed>               $path   Submitted path.
	 * @param int                        $depth  Depth of the step.
	 * @param array<string, bool>        $seen   Step ids used so far.
	 * @param int                        $count  Steps so far.
	 * @return array{id: string, label: string, settings: array<string, mixed>, steps: list<array<string, mixed>>}
	 */
	private static function clean_path( string $id, array $fields, array $path, int $depth, array &$seen, int &$count ): array {
		$label = 'else' === $id || ! is_scalar( $path['label'] ?? null ) ? '' : mb_substr( sanitize_text_field( (string) $path['label'] ), 0, 80 );
		return array(
			'id'       => $id,
			'label'    => $label,
			'settings' => Fields::clean( $fields, is_array( $path['settings'] ?? null ) ? $path['settings'] : array() ),
			'steps'    => self::clean_list( is_array( $path['steps'] ?? null ) ? $path['steps'] : array(), $depth + 1, $seen, $count ),
		);
	}

	/**
	 * A new path id that is not taken on the step.
	 *
	 * @param array<string, bool> $ids Path ids in use.
	 */
	private static function new_path_id( array $ids ): string {
		do {
			$id = substr( bin2hex( random_bytes( 3 ) ), 0, 6 );
		} while ( isset( $ids[ $id ] ) || ctype_digit( $id ) );
		return $id;
	}

	/**
	 * The lists of steps under a step, by branch: `yes` and `no`, or each path's id.
	 *
	 * @param array<string, mixed> $step A clean step.
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function children( array $step ): array {
		$out = array();
		if ( isset( $step['paths'] ) && is_array( $step['paths'] ) ) {
			foreach ( $step['paths'] as $path ) {
				if ( is_array( $path ) && isset( $path['id'] ) ) {
					$out[ (string) $path['id'] ] = is_array( $path['steps'] ?? null ) ? $path['steps'] : array();
				}
			}
			return $out;
		}
		foreach ( array( 'yes', 'no' ) as $branch ) {
			if ( isset( $step[ $branch ] ) && is_array( $step[ $branch ] ) ) {
				$out[ $branch ] = $step[ $branch ];
			}
		}
		return $out;
	}

	/**
	 * A step with each list under it passed through a function (yes and no, or each path's
	 * steps). The step need not be clean: what is not a list is left alone.
	 *
	 * @param array<string, mixed>                 $step     A step.
	 * @param callable(array<mixed>): array<mixed> $callback Gets a list, returns it changed.
	 * @return array<string, mixed>
	 */
	public static function map_children( array $step, callable $callback ): array {
		if ( isset( $step['paths'] ) && is_array( $step['paths'] ) ) {
			foreach ( $step['paths'] as $i => $path ) {
				if ( is_array( $path ) && is_array( $path['steps'] ?? null ) ) {
					$step['paths'][ $i ]['steps'] = $callback( $path['steps'] );
				}
			}
		}
		foreach ( array( 'yes', 'no' ) as $branch ) {
			if ( isset( $step[ $branch ] ) && is_array( $step[ $branch ] ) ) {
				$step[ $branch ] = $callback( $step[ $branch ] );
			}
		}
		return $step;
	}

	/**
	 * The first step down a branch or path of a step, or "" when it is empty or unknown.
	 *
	 * @param array<string, mixed> $step   A clean step.
	 * @param string               $branch "yes", "no" or a path id.
	 */
	public static function first_in( array $step, string $branch ): string {
		$list = self::children( $step )[ $branch ] ?? array();
		return isset( $list[0]['id'] ) ? (string) $list[0]['id'] : '';
	}

	/**
	 * What a path is called: its label, the step type's "otherwise" label for "else", or its id.
	 *
	 * @param array<string, mixed> $step    A clean step.
	 * @param string               $path_id Path id.
	 */
	public static function path_label( array $step, string $path_id ): string {
		if ( 'else' === $path_id ) {
			$spec = Steps::all()[ (string) ( $step['type'] ?? '' ) ] ?? null;
			if ( null !== $spec && null !== $spec['paths'] && '' !== $spec['paths']['otherwise'] ) {
				return $spec['paths']['otherwise'];
			}
		}
		foreach ( (array) ( $step['paths'] ?? array() ) as $path ) {
			if ( is_array( $path ) && (string) ( $path['id'] ?? '' ) === $path_id ) {
				return '' === (string) ( $path['label'] ?? '' ) ? $path_id : (string) $path['label'];
			}
		}
		return $path_id;
	}

	/**
	 * A new step id that is not taken.
	 *
	 * @param array<string, bool> $seen Ids in use.
	 */
	public static function new_id( array $seen = array() ): string {
		do {
			$id = substr( bin2hex( random_bytes( 4 ) ), 0, 8 );
		} while ( isset( $seen[ $id ] ) || ctype_digit( $id ) );
		return $id;
	}

	/**
	 * Every step by id, with where each one leads.
	 *
	 * @param array<string, mixed> $definition Clean definition.
	 * @return array<string, array{step: array<string, mixed>, next: string, path: string}>
	 */
	public static function index( array $definition ): array {
		$index = array();
		self::index_list( (array) ( $definition['steps'] ?? array() ), '', $index );
		return $index;
	}

	/**
	 * Indexes one list.
	 *
	 * @param list<array<string, mixed>>                                                    $steps Steps.
	 * @param string                                                                        $path  Where the list sits ("" for the top, "k3f9a2:yes" for a branch).
	 * @param array<string, array{step: array<string, mixed>, next: string, path: string}> $index Index being built.
	 */
	private static function index_list( array $steps, string $path, array &$index ): void {
		foreach ( $steps as $i => $step ) {
			$index[ (string) $step['id'] ] = array(
				'step' => $step,
				'next' => isset( $steps[ $i + 1 ] ) ? (string) $steps[ $i + 1 ]['id'] : '',
				'path' => $path,
			);
			foreach ( self::children( $step ) as $branch => $list ) {
				self::index_list( $list, $step['id'] . ':' . $branch, $index );
			}
		}
	}

	/**
	 * The first step of a list, or "" when it is empty.
	 *
	 * @param array<string, mixed> $holder A definition or a branching step.
	 * @param string               $key    "steps", "yes" or "no".
	 */
	public static function first( array $holder, string $key = 'steps' ): string {
		$list = (array) ( $holder[ $key ] ?? array() );
		return isset( $list[0]['id'] ) ? (string) $list[0]['id'] : '';
	}

	/**
	 * Every step in order, flattened.
	 *
	 * @param array<string, mixed> $definition Clean definition.
	 * @return list<array<string, mixed>>
	 */
	public static function steps( array $definition ): array {
		return array_values( array_map( static fn( $entry ) => $entry['step'], self::index( $definition ) ) );
	}

	/**
	 * What must be fixed before the automation can run, each problem with its step.
	 *
	 * @param array<string, mixed> $definition Clean definition.
	 * @return list<array{step: string, message: string}>
	 */
	public static function problems( array $definition ): array {
		$problems = array();
		$key      = (string) $definition['trigger']['key'];
		if ( '' === $key ) {
			$problems[] = array(
				'step'    => '',
				'message' => __( 'Choose what starts the automation.', 'stedica-crm' ),
			);
		} else {
			foreach ( Fields::problems( Triggers::all()[ $key ]['fields'], (array) $definition['trigger']['settings'] ) as $message ) {
				$problems[] = array(
					'step'    => '',
					'message' => $message,
				);
			}
		}
		if ( ! $definition['steps'] ) {
			$problems[] = array(
				'step'    => '',
				'message' => __( 'Add at least one step.', 'stedica-crm' ),
			);
		}
		foreach ( self::steps( $definition ) as $step ) {
			$spec     = Steps::all()[ (string) $step['type'] ];
			$messages = Fields::problems( $spec['fields'], (array) $step['settings'] );
			if ( null !== $spec['paths'] ) {
				$messages = array_merge( $messages, self::path_problems( $spec['paths'], (array) ( $step['paths'] ?? array() ) ) );
			}
			if ( isset( $spec['check'] ) && is_callable( $spec['check'] ) ) {
				$messages = array_merge( $messages, (array) call_user_func( $spec['check'], (array) $step['settings'], $definition, $step ) );
			}
			foreach ( $messages as $message ) {
				$problems[] = array(
					'step'    => (string) $step['id'],
					'message' => (string) $message,
				);
			}
		}
		return $problems;
	}

	/**
	 * What is wrong with a step's paths: too few, a path without a name, or a path's settings.
	 *
	 * @param array{min: int, max: int, fields: list<array<string, mixed>>, otherwise: string} $spec  The step type's paths.
	 * @param array<mixed>                                                                      $paths Clean paths.
	 * @return list<string>
	 */
	private static function path_problems( array $spec, array $paths ): array {
		$messages = array();
		$named    = array_values( array_filter( $paths, static fn( $path ) => is_array( $path ) && 'else' !== ( $path['id'] ?? '' ) ) );
		if ( count( $named ) < $spec['min'] ) {
			/* translators: %d: the fewest paths allowed. */
			$messages[] = sprintf( _n( 'Add at least %d path.', 'Add at least %d paths.', $spec['min'], 'stedica-crm' ), $spec['min'] );
		}
		foreach ( $named as $path ) {
			$label = (string) ( $path['label'] ?? '' );
			if ( '' === $label ) {
				$messages[] = __( 'Give every path a name.', 'stedica-crm' );
				continue;
			}
			foreach ( Fields::problems( $spec['fields'], (array) ( $path['settings'] ?? array() ) ) as $message ) {
				/* translators: 1: a path's name, 2: what is wrong, a sentence. */
				$messages[] = sprintf( __( '%1$s: %2$s', 'stedica-crm' ), $label, $message );
			}
		}
		return array_values( array_unique( $messages ) );
	}

	/**
	 * Whether two definitions are the same (to know whether a save makes a new version).
	 *
	 * @param array<string, mixed> $a Clean definition.
	 * @param array<string, mixed> $b Clean definition.
	 */
	public static function same( array $a, array $b ): bool {
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/**
	 * Ids of the emails a definition sends.
	 *
	 * @param array<string, mixed> $definition Clean definition.
	 * @return list<int>
	 */
	public static function email_ids( array $definition ): array {
		$ids = array();
		foreach ( self::steps( $definition ) as $step ) {
			if ( 'send_email' === $step['type'] && ! empty( $step['settings']['email'] ) ) {
				$ids[] = (int) $step['settings']['email'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Whether a run at one step can still get to another: the same step, a step later in the
	 * same list, or one inside those. A branch never rejoins the list it came from, so a step
	 * in another branch or path, or one the run has passed, is out of reach.
	 *
	 * @param array<string, array{step: array<string, mixed>, next: string, path: string}> $index Definition index.
	 * @param string                                                                       $from  Where the run is.
	 * @param string                                                                       $to    The step to get to.
	 */
	public static function ahead( array $index, string $from, string $to ): bool {
		$line = array();
		for ( $id = $from; isset( $index[ $id ] ) && ! isset( $line[ $id ] ); $id = $index[ $id ]['next'] ) {
			$line[ $id ] = true;
		}
		$climbed = array();
		for ( $id = $to; isset( $index[ $id ] ) && ! isset( $climbed[ $id ] ); $id = (string) strtok( $index[ $id ]['path'], ':' ) ) {
			if ( isset( $line[ $id ] ) ) {
				return true;
			}
			$climbed[ $id ] = true;
		}
		return false;
	}

	/**
	 * Goal steps, by id.
	 *
	 * @param array<string, mixed> $definition Clean definition.
	 * @return array<string, array<string, mixed>>
	 */
	public static function goals( array $definition ): array {
		$goals = array();
		foreach ( self::steps( $definition ) as $step ) {
			if ( 'goal' === $step['type'] ) {
				$goals[ (string) $step['id'] ] = $step;
			}
		}
		return $goals;
	}
}
