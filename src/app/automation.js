/**
 * Automations: what the builder, the list and the contact card share. A definition is
 * { trigger: { key, settings }, entry, steps }; a step is { id, type, settings } and a
 * branching step (if/else, wait for something) also has `yes` and `no` lists, or, for a step
 * type with paths, `paths: [ { id, label, settings, steps } ]`. A branching step is always the
 * last of its list: its branches carry on and never join again.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import { request } from './api';

let metaPromise = null;
let metaValue = null;

/**
 * Triggers, steps, recipes and reasons from the server, loaded once per page.
 *
 * @return {Object|null|false} Meta, null while loading, false on error.
 */
export function useAutomationMeta() {
	const [ meta, setMeta ] = useState( metaValue );
	useEffect( () => {
		if ( metaValue ) {
			return undefined;
		}
		let live = true;
		metaPromise =
			metaPromise ||
			request( '/automations/meta' ).then( ( found ) => {
				metaValue = found;
				return found;
			} );
		metaPromise
			.then( ( found ) => live && setMeta( found ) )
			.catch( () => {
				metaPromise = null;
				if ( live ) {
					setMeta( false );
				}
			} );
		return () => {
			live = false;
		};
	}, [] );
	return meta;
}

/**
 * Automation statuses.
 *
 * @return {Object<string, string>} Labels by status.
 */
export function automationStatuses() {
	return {
		draft: __( 'Draft', 'stedica-crm' ),
		active: _x( 'On', 'automation status', 'stedica-crm' ),
		paused: __( 'Paused', 'stedica-crm' ),
	};
}

/**
 * How often one contact can go through an automation.
 *
 * @return {Array<{value: string, label: string, help: string}>} Choices.
 */
export function entryRules() {
	return [
		{ value: 'once', label: __( 'Only once', 'stedica-crm' ), help: __( 'A contact who has been through it never starts it again.', 'stedica-crm' ) },
		{ value: 'after', label: __( 'Again after finishing', 'stedica-crm' ), help: __( 'A contact can start it again once they are out of it.', 'stedica-crm' ) },
		{ value: 'every', label: __( 'Every time', 'stedica-crm' ), help: __( 'Each time it happens, even while the contact is still in it.', 'stedica-crm' ) },
	];
}

/**
 * A new step id, 8 letters and digits, not all digits, not taken.
 *
 * @param {Set<string>} taken Ids in use.
 * @return {string} Id.
 */
export function newStepId( taken = new Set() ) {
	for ( ;; ) {
		const bytes = new Uint8Array( 4 );
		window.crypto.getRandomValues( bytes );
		const id = Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		if ( ! taken.has( id ) && ! /^\d+$/.test( id ) ) {
			return id;
		}
	}
}

/**
 * A new path id, 6 letters and digits, not all digits, not "else", not taken on the step.
 *
 * @param {Set<string>} taken Path ids in use.
 * @return {string} Id.
 */
export function newPathId( taken = new Set() ) {
	for ( ;; ) {
		const id = newStepId().slice( 0, 6 );
		if ( ! taken.has( id ) && ! /^\d+$/.test( id ) && id !== 'else' ) {
			return id;
		}
	}
}

/**
 * The lists under a step: `yes` and `no`, or one per path.
 *
 * @param {Object} step Step.
 * @return {Array<{branch: string, list: Array<Object>}>} Lists, in order.
 */
export function children( step ) {
	if ( Array.isArray( step?.paths ) ) {
		return step.paths.map( ( path ) => ( { branch: path.id, list: path.steps || [] } ) );
	}
	if ( step?.yes || step?.no ) {
		return [
			{ branch: 'yes', list: step.yes || [] },
			{ branch: 'no', list: step.no || [] },
		];
	}
	return [];
}

/**
 * A step with each list under it changed.
 *
 * @param {Object}   step Step.
 * @param {Function} fn   ( list, branch ) → new list.
 * @return {Object} New step.
 */
export function withChildren( step, fn ) {
	if ( Array.isArray( step.paths ) ) {
		return { ...step, paths: step.paths.map( ( path ) => ( { ...path, steps: fn( path.steps || [], path.id ) } ) ) };
	}
	if ( step.yes || step.no ) {
		return { ...step, yes: fn( step.yes || [], 'yes' ), no: fn( step.no || [], 'no' ) };
	}
	return step;
}

/**
 * Every step, depth first, branches and paths included.
 *
 * @param {Array<Object>} steps Steps.
 * @return {Array<Object>} Steps.
 */
export function allSteps( steps ) {
	const out = [];
	( steps || [] ).forEach( ( step ) => {
		out.push( step );
		children( step ).forEach( ( { list } ) => out.push( ...allSteps( list ) ) );
	} );
	return out;
}

/**
 * Applies a change to one list: the main list (`where.parent` empty) or a branch.
 *
 * @param {Array<Object>} steps Steps.
 * @param {Object}        where { parent: step id or null, branch: 'yes', 'no' or a path id }.
 * @param {Function}      fn    List → new list.
 * @return {Array<Object>} New steps.
 */
export function editList( steps, where, fn ) {
	if ( ! where?.parent ) {
		return fn( steps || [] );
	}
	return ( steps || [] ).map( ( step ) => {
		if ( step.id === where.parent ) {
			return withChildren( step, ( list, branch ) => ( branch === where.branch ? fn( list ) : list ) );
		}
		return withChildren( step, ( list ) => editList( list, where, fn ) );
	} );
}

/**
 * Where a step sits: its list and index.
 *
 * @param {Array<Object>} steps Steps.
 * @param {string}        id    Step id.
 * @param {Object}        where The list being searched.
 * @return {{where: Object, index: number, list: Array<Object>}|null} Place.
 */
export function placeOf( steps, id, where = { parent: null } ) {
	const list = steps || [];
	const index = list.findIndex( ( step ) => step.id === id );
	if ( index >= 0 ) {
		return { where, index, list };
	}
	for ( const step of list ) {
		for ( const { branch, list: inner } of children( step ) ) {
			const found = placeOf( inner, id, { parent: step.id, branch } );
			if ( found ) {
				return found;
			}
		}
	}
	return null;
}

/**
 * Adds a step. A branching step takes the steps after it into its first branch or path,
 * since nothing can follow it in its own list.
 *
 * @param {Array<Object>} steps     Steps.
 * @param {Object}        where     List.
 * @param {number}        index     Position.
 * @param {Object}        step      New step.
 * @param {boolean}       branching Whether it branches.
 * @return {Array<Object>} New steps.
 */
export function insertStep( steps, where, index, step, branching ) {
	return editList( steps, where, ( list ) => {
		const before = list.slice( 0, index );
		const after = list.slice( index );
		if ( ! branching ) {
			return [ ...before, step, ...after ];
		}
		if ( Array.isArray( step.paths ) && step.paths.length ) {
			return [ ...before, { ...step, paths: step.paths.map( ( path, i ) => ( { ...path, steps: i === 0 ? after : path.steps || [] } ) ) } ];
		}
		return [ ...before, { ...step, yes: after, no: [] } ];
	} );
}

/**
 * Removes a step, and the steps in its branches.
 *
 * @param {Array<Object>} steps Steps.
 * @param {string}        id    Step id.
 * @return {Array<Object>} New steps.
 */
export function removeStep( steps, id ) {
	const place = placeOf( steps, id );
	return place ? editList( steps, place.where, ( list ) => list.filter( ( step ) => step.id !== id ) ) : steps;
}

/**
 * Changes one step.
 *
 * @param {Array<Object>} steps Steps.
 * @param {string}        id    Step id.
 * @param {Object}        patch Changes.
 * @return {Array<Object>} New steps.
 */
export function updateStep( steps, id, patch ) {
	return ( steps || [] ).map( ( step ) => {
		if ( step.id === id ) {
			return { ...step, ...patch };
		}
		return withChildren( step, ( list ) => updateStep( list, id, patch ) );
	} );
}

/**
 * Whether a step can move up or down in its list. A branching step stays last, so it
 * never moves, and nothing moves below it.
 *
 * @param {Array<Object>} steps     Steps.
 * @param {string}        id        Step id.
 * @param {number}        delta     -1 up, 1 down.
 * @param {Function}      branching Type → whether it branches.
 * @return {boolean} Whether it can.
 */
export function canMove( steps, id, delta, branching ) {
	const place = placeOf( steps, id );
	if ( ! place ) {
		return false;
	}
	const other = place.list[ place.index + delta ];
	return !! other && ! branching( place.list[ place.index ].type ) && ! branching( other.type );
}

/**
 * Moves a step up or down in its list.
 *
 * @param {Array<Object>} steps Steps.
 * @param {string}        id    Step id.
 * @param {number}        delta -1 up, 1 down.
 * @return {Array<Object>} New steps.
 */
export function moveStep( steps, id, delta ) {
	const place = placeOf( steps, id );
	if ( ! place ) {
		return steps;
	}
	return editList( steps, place.where, ( list ) => {
		const next = [ ...list ];
		const [ step ] = next.splice( place.index, 1 );
		next.splice( place.index + delta, 0, step );
		return next;
	} );
}

/**
 * The paths a new step of a type with paths starts with: as few as it allows, named by
 * letter ("Path A", "Path B"), and its "otherwise" path last.
 *
 * @param {Object} spec Step spec, with `paths`.
 * @return {Array<Object>} Paths.
 */
export function startingPaths( spec ) {
	const taken = new Set();
	const named = Array.from( { length: spec.paths.min }, ( _, i ) => {
		const id = newPathId( taken );
		taken.add( id );
		return { id, label: pathName( i ), settings: withDefaults( spec.paths.fields, {} ), steps: [] };
	} );
	return spec.paths.otherwise ? [ ...named, { id: 'else', label: '', settings: {}, steps: [] } ] : named;
}

/**
 * A new path's name by its place: "Path A", "Path B" and so on.
 *
 * @param {number} index Place, from 0.
 * @return {string} Name.
 */
export function pathName( index ) {
	/* translators: %s: a capital letter, A for the first path, B for the second. */
	return sprintf( __( 'Path %s', 'stedica-crm' ), String.fromCharCode( 65 + index ) );
}

/**
 * A setting's default when it has none.
 *
 * @param {Object} field Field spec.
 * @return {*} Value.
 */
export function fieldDefault( field ) {
	if ( field.default !== undefined ) {
		return field.default;
	}
	if ( field.kind === 'select' ) {
		return field.options?.[ 0 ]?.value ?? '';
	}
	return undefined;
}

/**
 * Settings with every default filled in.
 *
 * @param {Array<Object>} fields   Field specs.
 * @param {Object}        settings Settings.
 * @return {Object} Settings.
 */
export function withDefaults( fields, settings = {} ) {
	const out = { ...settings };
	( fields || [] ).forEach( ( field ) => {
		if ( out[ field.key ] === undefined && fieldDefault( field ) !== undefined ) {
			out[ field.key ] = fieldDefault( field );
		}
	} );
	return out;
}

/**
 * Whether a field applies, given the other settings (its `show` rule).
 *
 * @param {Object}        field    Field spec.
 * @param {Object}        settings Settings.
 * @param {Array<Object>} fields   All the field specs, for defaults.
 * @return {boolean} Whether it shows.
 */
export function fieldApplies( field, settings, fields ) {
	return Object.entries( field.show || {} ).every( ( [ other, allowed ] ) => {
		const spec = fields.find( ( f ) => f.key === other );
		const value = settings[ other ] ?? ( spec ? fieldDefault( spec ) : undefined );
		return allowed.includes( value );
	} );
}

/**
 * The definition as it is saved: condition rows that are not finished are left out.
 *
 * @param {Object} definition Definition.
 * @param {Object} meta       Builder meta.
 * @return {Object} Definition.
 */
export function cleanDefinition( definition, meta ) {
	const specs = Object.fromEntries( ( meta?.steps || [] ).map( ( spec ) => [ spec.key, spec ] ) );
	const finish = ( fields, settings ) => {
		const out = { ...settings };
		( fields || [] ).forEach( ( field ) => {
			if ( field.kind === 'conditions' && out[ field.key ] ) {
				out[ field.key ] = {
					match: out[ field.key ].match === 'any' ? 'any' : 'all',
					conditions: ( out[ field.key ].conditions || [] ).filter( ( c ) => c.field && c.op ),
				};
			}
		} );
		return out;
	};
	const walk = ( steps ) =>
		( steps || [] ).map( ( step ) => {
			let next = { ...step, settings: finish( specs[ step.type ]?.fields, step.settings || {} ) };
			if ( Array.isArray( step.paths ) ) {
				const pathFields = specs[ step.type ]?.paths?.fields;
				next = { ...next, paths: step.paths.map( ( path ) => ( { ...path, settings: finish( pathFields, path.settings || {} ) } ) ) };
			}
			return withChildren( next, walk );
		} );
	return { ...definition, steps: walk( definition.steps ) };
}

/**
 * An amount of time in words.
 *
 * @param {number} amount Amount.
 * @param {string} unit   minutes, hours, days or weeks.
 * @return {string} Text.
 */
export function duration( amount, unit ) {
	const n = Number( amount ) || 0;
	switch ( unit ) {
		case 'minutes':
			/* translators: %d: number of minutes. */
			return sprintf( _n( '%d minute', '%d minutes', n, 'stedica-crm' ), n );
		case 'hours':
			/* translators: %d: number of hours. */
			return sprintf( _n( '%d hour', '%d hours', n, 'stedica-crm' ), n );
		case 'weeks':
			/* translators: %d: number of weeks. */
			return sprintf( _n( '%d week', '%d weeks', n, 'stedica-crm' ), n );
		default:
			/* translators: %d: number of days. */
			return sprintf( _n( '%d day', '%d days', n, 'stedica-crm' ), n );
	}
}

/**
 * Run statuses.
 *
 * @return {Object<string, string>} Labels.
 */
export function runStatuses() {
	return {
		active: _x( 'Running', 'automation run status', 'stedica-crm' ),
		waiting: _x( 'Waiting', 'automation run status', 'stedica-crm' ),
		completed: _x( 'Finished', 'automation run status', 'stedica-crm' ),
		cancelled: _x( 'Stopped', 'automation run status', 'stedica-crm' ),
		failed: _x( 'Failed', 'automation run status', 'stedica-crm' ),
	};
}
