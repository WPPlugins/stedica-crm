/**
 * One automation. The flow reads top to bottom: what starts it, then each step, with
 * if/else and "wait for something" splitting into two columns that never join again, and a
 * step with paths (from an extension) into one column per path.
 * Choosing a step opens its settings beside the flow; every control is a button or a
 * field, so the whole builder works from the keyboard. Moving a step is "Move up" and
 * "Move down" in its menu. On a phone the flow can be read, turned on and paused, but is
 * edited on a larger screen.
 */
import { Button, DropdownMenu, MenuGroup, MenuItem, Modal, Notice, SelectControl, Spinner, TabPanel, TextareaControl, TextControl } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp, caution, copy, Icon, moreVertical, plus, trash } from '@wordpress/icons';

import { get, list, normalizeError, post, remove, request, update } from '../api';
import {
	allSteps,
	automationStatuses,
	canMove,
	children,
	cleanDefinition,
	entryRules,
	insertStep,
	moveStep,
	newPathId,
	newStepId,
	pathName,
	placeOf,
	removeStep,
	runStatuses,
	startingPaths,
	updateStep,
	useAutomationMeta,
	withDefaults,
} from '../automation';
import { SettingsFields, summarize, TriggerSelect, useLookups } from '../components/automation-fields';
import { RunList } from '../components/automation-runs';
import { ContactPicker } from '../components/pickers';
import { automationInputs, ReportSections } from '../extensions';
import { useIsPhone } from '../hooks';
import { timeAgo } from '../i18n';
import { notify } from '../notices';
import { automationsResource } from '../resources';
import { navigate } from '../router';

const EMPTY_DEFINITION = { trigger: { key: '', settings: {} }, entry: 'after', steps: [] };

/**
 * The saved parts of an automation, to compare with what is on screen.
 *
 * @param {Object} record Automation.
 * @return {Object} Draft.
 */
function draftOf( record ) {
	return {
		name: record.name,
		description: record.description || '',
		definition: { ...EMPTY_DEFINITION, ...( record.definition || {} ) },
	};
}

/**
 * A step's figures, in words.
 *
 * @param {Object} stats Counts by status and branch.
 * @param {Object} spec  Step spec.
 * @return {string} Text, or ''.
 */
function statsText( stats, spec ) {
	if ( ! stats ) {
		return '';
	}
	const parts = [];
	if ( spec?.branches ) {
		const yes = stats.yes || 0;
		const no = stats.no || 0;
		/* translators: 1: number of contacts who went down Yes, 2: number who went down No. */
		parts.push( sprintf( __( '%1$d Yes, %2$d No', 'stedica-crm' ), yes, no ) );
	} else if ( stats.done ) {
		/* translators: %d: number of contacts. */
		parts.push( sprintf( _n( '%d done', '%d done', stats.done, 'stedica-crm' ), stats.done ) );
	}
	if ( stats.here ) {
		/* translators: %d: number of contacts. */
		parts.push( sprintf( _n( '%d here now', '%d here now', stats.here, 'stedica-crm' ), stats.here ) );
	}
	if ( stats.skipped ) {
		/* translators: %d: number of contacts. */
		parts.push( sprintf( _n( '%d skipped', '%d skipped', stats.skipped, 'stedica-crm' ), stats.skipped ) );
	}
	if ( stats.failed ) {
		/* translators: %d: number of contacts. */
		parts.push( sprintf( _n( '%d failed', '%d failed', stats.failed, 'stedica-crm' ), stats.failed ) );
	}
	return parts.join( ' · ' );
}

/**
 * Branch headings: if/else says Yes and No; a wait says what happened.
 *
 * @param {string} type Step type.
 * @return {{yes: string, no: string}} Labels.
 */
function branchLabels( type ) {
	return type === 'wait_event'
		? { yes: __( 'It happened', 'stedica-crm' ), no: __( 'Time ran out', 'stedica-crm' ) }
		: { yes: __( 'Yes', 'stedica-crm' ), no: __( 'No', 'stedica-crm' ) };
}

/**
 * What a path is called: its name, or the step type's "otherwise" name for the last path.
 *
 * @param {Object} path Path.
 * @param {Object} spec Step spec.
 * @return {string} Name.
 */
export function pathLabel( path, spec ) {
	if ( path.id === 'else' && spec?.paths?.otherwise ) {
		return spec.paths.otherwise;
	}
	return path.label || path.id;
}

/**
 * The heading of each list under a branching step.
 *
 * @param {Object} step Step.
 * @param {Object} spec Step spec.
 * @return {Object<string, string>} Labels by branch or path id.
 */
function headings( step, spec ) {
	if ( Array.isArray( step.paths ) ) {
		return Object.fromEntries( step.paths.map( ( path ) => [ path.id, pathLabel( path, spec ) ] ) );
	}
	return branchLabels( step.type );
}

/**
 * The "+" between steps.
 *
 * @param {Object}   props
 * @param {Function} props.onClick Opens the step chooser.
 */
function AddHere( { onClick } ) {
	return (
		<li className="scrm-flow__add">
			<Button icon={ plus } label={ __( 'Add a step here', 'stedica-crm' ) } showTooltip onClick={ onClick } size="small" variant="secondary" />
		</li>
	);
}

/**
 * One step in the flow.
 *
 * @param {Object} props
 * @param {Object} props.step  Step.
 * @param {Object} props.flow  Shared flow state and actions.
 */
function StepNode( { step, flow } ) {
	const spec = flow.specs[ step.type ];
	automationInputs.useRevision();
	const summary = summarize( spec, step.settings || {}, flow.lookups, flow.context );
	const problems = flow.problems.filter( ( p ) => p.step === step.id );
	const stats = statsText( flow.stats?.[ step.id ], spec );
	const selected = flow.selected === step.id;
	const branching = flow.branching( step.type );
	return (
		<li className={ `scrm-flow__step scrm-flow__step--${ spec?.flow || 'action' }` }>
			<div className={ `scrm-flow__node${ selected ? ' is-selected' : '' }${ problems.length ? ' has-problems' : '' }` }>
				<button type="button" className="scrm-flow__main" onClick={ () => flow.select( step.id ) } aria-current={ selected ? 'step' : undefined }>
					<span className="scrm-flow__label">{ spec?.label || step.type }</span>
					{ summary && <span className="scrm-flow__summary">{ summary }</span> }
					{ problems.length > 0 && (
						<span className="scrm-flow__problem">
							<Icon icon={ caution } size={ 16 } />
							{ /* translators: %d: number of problems. */ sprintf( _n( '%d thing to finish', '%d things to finish', problems.length, 'stedica-crm' ), problems.length ) }
						</span>
					) }
					{ stats && <span className="scrm-flow__stats">{ stats }</span> }
				</button>
				{ ! flow.readOnly && (
					<DropdownMenu icon={ moreVertical } label={ __( 'Step actions', 'stedica-crm' ) } className="scrm-flow__menu">
						{ ( { onClose } ) => (
							<MenuGroup>
								<MenuItem icon={ arrowUp } disabled={ ! flow.canMove( step.id, -1 ) } onClick={ () => ( flow.move( step.id, -1 ), onClose() ) }>
									{ __( 'Move up', 'stedica-crm' ) }
								</MenuItem>
								<MenuItem icon={ arrowDown } disabled={ ! flow.canMove( step.id, 1 ) } onClick={ () => ( flow.move( step.id, 1 ), onClose() ) }>
									{ __( 'Move down', 'stedica-crm' ) }
								</MenuItem>
								{ ! branching && (
									<MenuItem icon={ copy } onClick={ () => ( flow.duplicate( step ), onClose() ) }>
										{ __( 'Duplicate', 'stedica-crm' ) }
									</MenuItem>
								) }
								<MenuItem icon={ trash } isDestructive onClick={ () => ( flow.remove( step ), onClose() ) }>
									{ __( 'Delete', 'stedica-crm' ) }
								</MenuItem>
							</MenuGroup>
						) }
					</DropdownMenu>
				) }
			</div>
			{ branching && <Branches step={ step } spec={ spec } flow={ flow } /> }
		</li>
	);
}

/**
 * The columns under a branching step: Yes and No, or one per path.
 *
 * @param {Object} props
 * @param {Object} props.step Step.
 * @param {Object} props.spec Step spec.
 * @param {Object} props.flow Shared flow state and actions.
 */
function Branches( { step, spec, flow } ) {
	const isPaths = Array.isArray( step.paths );
	const lists = isPaths ? children( step ) : [ 'yes', 'no' ].map( ( branch ) => ( { branch, list: step[ branch ] || [] } ) );
	const labels = headings( step, spec );
	const counts = flow.stats?.[ step.id ]?.paths || {};
	return (
		<div className={ `scrm-flow__branches${ isPaths ? ' scrm-flow__branches--paths' : '' }` } style={ isPaths ? { '--scrm-paths': lists.length } : undefined }>
			{ lists.map( ( { branch, list: steps } ) => (
				<div className={ `scrm-flow__branch scrm-flow__branch--${ isPaths ? 'path' : branch }` } key={ branch }>
					<p className="scrm-flow__branch-label">{ labels[ branch ] }</p>
					{ isPaths && counts[ branch ] > 0 && (
						<span className="scrm-flow__branch-count">
							{ /* translators: %d: number of contacts who went down this path. */ sprintf( _n( '%d contact', '%d contacts', counts[ branch ], 'stedica-crm' ), counts[ branch ] ) }
						</span>
					) }
					<StepList steps={ steps } where={ { parent: step.id, branch } } flow={ flow } />
				</div>
			) ) }
		</div>
	);
}

/**
 * A step's paths, to name, add, reorder and delete. The "otherwise" path stays last.
 *
 * @param {Object} props
 * @param {Object} props.step Step.
 * @param {Object} props.spec Step spec.
 * @param {Object} props.flow Shared flow state and actions.
 */
function PathsEditor( { step, spec, flow } ) {
	const paths = step.paths || [];
	const named = paths.filter( ( path ) => path.id !== 'else' );
	const otherwise = paths.find( ( path ) => path.id === 'else' );
	const setNamed = ( next ) => flow.setStep( step.id, { paths: otherwise ? [ ...next, otherwise ] : next } );
	const change = ( id, patch ) => setNamed( named.map( ( path ) => ( path.id === id ? { ...path, ...patch } : path ) ) );
	const move = ( index, delta ) => {
		const next = [ ...named ];
		const [ path ] = next.splice( index, 1 );
		next.splice( index + delta, 0, path );
		setNamed( next );
	};
	const add = () => {
		const id = newPathId( new Set( paths.map( ( path ) => path.id ) ) );
		setNamed( [ ...named, { id, label: pathName( named.length ), settings: withDefaults( spec.paths.fields, {} ), steps: [] } ] );
	};
	const removePath = ( path ) => {
		const inside = allSteps( path.steps ).length;
		if (
			inside &&
			// eslint-disable-next-line no-alert
			! window.confirm(
				/* translators: %d: number of steps in the path. */
				sprintf( _n( 'Delete this path and the %d step in it?', 'Delete this path and the %d steps in it?', inside, 'stedica-crm' ), inside )
			)
		) {
			return;
		}
		setNamed( named.filter( ( other ) => other.id !== path.id ) );
	};
	return (
		<section aria-label={ __( 'Paths', 'stedica-crm' ) }>
			<h3>{ __( 'Paths', 'stedica-crm' ) }</h3>
			<ol className="scrm-auto-paths">
				{ named.map( ( path, index ) => (
					<li key={ path.id }>
						<div className="scrm-auto-paths__head">
							<TextControl
								label={ __( 'Name', 'stedica-crm' ) }
								value={ path.label }
								maxLength={ 80 }
								onChange={ ( label ) => change( path.id, { label } ) }
								disabled={ flow.readOnly }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
							{ ! flow.readOnly && (
								<>
									<Button icon={ arrowUp } label={ __( 'Move up', 'stedica-crm' ) } disabled={ index === 0 } onClick={ () => move( index, -1 ) } size="compact" />
									<Button icon={ arrowDown } label={ __( 'Move down', 'stedica-crm' ) } disabled={ index === named.length - 1 } onClick={ () => move( index, 1 ) } size="compact" />
									<Button icon={ trash } label={ __( 'Delete path', 'stedica-crm' ) } disabled={ named.length <= spec.paths.min } onClick={ () => removePath( path ) } size="compact" isDestructive />
								</>
							) }
						</div>
						{ spec.paths.fields.length > 0 && (
							<SettingsFields fields={ spec.paths.fields } settings={ path.settings || {} } onChange={ ( settings ) => change( path.id, { settings } ) } context={ flow.context } />
						) }
					</li>
				) ) }
				{ otherwise && (
					<li>
						<strong>{ pathLabel( otherwise, spec ) }</strong>
						<p className="scrm-hint">{ __( 'Everyone who does not go down another path. It is always last.', 'stedica-crm' ) }</p>
					</li>
				) }
			</ol>
			{ ! flow.readOnly && (
				<Button variant="secondary" icon={ plus } onClick={ add } disabled={ named.length >= spec.paths.max } __next40pxDefaultSize>
					{ __( 'Add a path', 'stedica-crm' ) }
				</Button>
			) }
		</section>
	);
}

/**
 * A list of steps with a "+" before each and after the last, unless the last branches.
 *
 * @param {Object} props
 * @param {Array}  props.steps Steps.
 * @param {Object} props.where Which list.
 * @param {Object} props.flow  Shared flow state and actions.
 */
function StepList( { steps, where, flow } ) {
	const last = steps[ steps.length - 1 ];
	const open = ! last || ! flow.branching( last.type );
	return (
		<ol className="scrm-flow__list">
			{ steps.map( ( step, index ) => (
				<StepFragment key={ step.id } step={ step } index={ index } where={ where } flow={ flow } />
			) ) }
			{ open && ! flow.readOnly && <AddHere onClick={ () => flow.add( where, steps.length ) } /> }
			{ open && (
				<li className="scrm-flow__end" aria-hidden={ steps.length === 0 && ! flow.readOnly }>
					{ __( 'End', 'stedica-crm' ) }
				</li>
			) }
		</ol>
	);
}

function StepFragment( { step, index, where, flow } ) {
	return (
		<>
			{ ! flow.readOnly && <AddHere onClick={ () => flow.add( where, index ) } /> }
			<StepNode step={ step } flow={ flow } />
		</>
	);
}

/**
 * Chooses the kind of step to add, by group.
 *
 * @param {Object}   props
 * @param {Object}   props.meta     Builder meta.
 * @param {boolean}  props.moves    Whether the steps below will move into the new step's first branch.
 * @param {Function} props.onChoose Receives a step type.
 * @param {Function} props.onClose  Close.
 */
function AddStepDialog( { meta, moves, onChoose, onClose } ) {
	return (
		<Modal title={ __( 'Add a step', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			{ moves && <p className="scrm-hint">{ __( 'If/else and “Wait for something to happen” split the flow in two: the steps below this point move into their first branch.', 'stedica-crm' ) }</p> }
			{ Object.entries( meta.step_groups ).map( ( [ group, label ] ) => {
				const inGroup = meta.steps.filter( ( s ) => s.group === group );
				return inGroup.length ? (
					<section key={ group } className="scrm-auto-choices">
						<h3>{ label }</h3>
						<ul>
							{ inGroup.map( ( spec ) => (
								<li key={ spec.key }>
									<Button variant="secondary" onClick={ () => onChoose( spec.key ) } className="scrm-auto-choice" __next40pxDefaultSize>
										<span>
											<strong>{ spec.label }</strong>
											{ spec.description && <span className="scrm-muted">{ spec.description }</span> }
										</span>
									</Button>
								</li>
							) ) }
						</ul>
					</section>
				) : null;
			} ) }
		</Modal>
	);
}

/**
 * The address a webhook automation listens on.
 *
 * @param {Object}   props
 * @param {Object}   props.automation Automation.
 * @param {Function} props.onChanged  Receives the updated automation.
 * @param {boolean}  props.readOnly   No new address.
 */
function HookAddress( { automation, onChanged, readOnly } ) {
	if ( ! automation.hook_url ) {
		return <p className="scrm-hint">{ __( 'The address to post to appears here once the automation is turned on.', 'stedica-crm' ) }</p>;
	}
	async function renew() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Make a new address? The old one stops working at once, so update every service that posts to it.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			onChanged( await post( `/automations/${ automation.id }/hook-key` ) );
			notify( __( 'New address made.', 'stedica-crm' ) );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}
	return (
		<div className="scrm-auto-hook">
			<TextControl label={ __( 'Post JSON to this address', 'stedica-crm' ) } value={ automation.hook_url } readOnly onFocus={ ( event ) => event.target.select() } __next40pxDefaultSize __nextHasNoMarginBottom />
			<p className="scrm-hint">{ __( 'Anyone with the address can add contacts, so share it only with the service that posts to it. Each post needs an email; the trigger’s field list says which other values are saved.', 'stedica-crm' ) }</p>
			{ ! readOnly && (
				<Button variant="tertiary" onClick={ renew } __next40pxDefaultSize>
					{ __( 'Make a new address', 'stedica-crm' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * Settings of what is chosen in the flow: the trigger or a step.
 *
 * @param {Object} props
 * @param {Object} props.flow Shared flow state and actions.
 */
function NodeEditor( { flow } ) {
	const { draft, meta, selected } = flow;
	if ( selected === 'trigger' ) {
		const trigger = draft.definition.trigger;
		const spec = meta.triggers.find( ( t ) => t.key === trigger.key );
		const problems = flow.problems.filter( ( p ) => ! p.step );
		return (
			<section className="scrm-card scrm-auto-editor" aria-label={ __( 'What starts it', 'stedica-crm' ) }>
				<h2 className="scrm-card__title">{ __( 'What starts it', 'stedica-crm' ) }</h2>
				<TriggerSelect
					label={ __( 'Trigger', 'stedica-crm' ) }
					value={ trigger.key }
					triggers={ meta.triggers }
					groups={ meta.trigger_groups }
					onChange={ ( key ) => flow.setTrigger( { key, settings: withDefaults( meta.triggers.find( ( t ) => t.key === key )?.fields, {} ) } ) }
					disabled={ flow.readOnly || flow.status === 'active' }
				/>
				{ flow.status === 'active' && <p className="scrm-hint">{ __( 'Pause the automation to choose a different trigger.', 'stedica-crm' ) }</p> }
				{ spec?.description && <p className="scrm-muted">{ spec.description }</p> }
				{ spec && ! spec.available && <Notice status="warning" isDismissible={ false }>{ spec.requires === 'tracking' ? __( 'This trigger needs page visit tracking, which is off in Settings.', 'stedica-crm' ) : __( 'This trigger is not available on this site.', 'stedica-crm' ) }</Notice> }
				{ spec && <SettingsFields fields={ spec.fields } settings={ trigger.settings || {} } onChange={ ( settings ) => flow.setTrigger( { ...trigger, settings } ) } context={ flow.context } /> }
				{ trigger.key === 'webhook' && <HookAddress automation={ flow.record } onChanged={ flow.replaceRecord } readOnly={ flow.readOnly } /> }
				{ trigger.key === 'manual' && <p className="scrm-hint">{ __( 'Add people from the People tab, or from a contact’s page.', 'stedica-crm' ) }</p> }
				<SelectControl
					label={ __( 'A contact can go through it', 'stedica-crm' ) }
					value={ draft.definition.entry }
					options={ entryRules().map( ( { value, label } ) => ( { value, label } ) ) }
					help={ entryRules().find( ( r ) => r.value === draft.definition.entry )?.help }
					onChange={ ( entry ) => flow.setDefinition( { ...draft.definition, entry } ) }
					disabled={ flow.readOnly }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ problems.length > 0 && (
					<ul className="scrm-auto-problems">
						{ problems.map( ( p, i ) => (
							<li key={ i }>{ p.message }</li>
						) ) }
					</ul>
				) }
			</section>
		);
	}
	const step = allSteps( draft.definition.steps ).find( ( s ) => s.id === selected );
	if ( ! step ) {
		return null;
	}
	const spec = flow.specs[ step.type ];
	const problems = flow.problems.filter( ( p ) => p.step === step.id );
	return (
		<section className="scrm-card scrm-auto-editor" aria-label={ spec?.label }>
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ spec?.label || step.type }</h2>
				<Button variant="tertiary" onClick={ () => flow.select( null ) } __next40pxDefaultSize>
					{ _x( 'Done', 'close the step panel', 'stedica-crm' ) }
				</Button>
			</div>
			{ spec?.description && <p className="scrm-muted">{ spec.description }</p> }
			{ spec && spec.fields.length === 0 && ! spec.paths && <p className="scrm-hint">{ __( 'This step has nothing to set.', 'stedica-crm' ) }</p> }
			{ spec && <SettingsFields fields={ spec.fields } settings={ step.settings || {} } onChange={ ( settings ) => flow.setStep( step.id, { settings } ) } context={ flow.context } /> }
			{ spec?.paths && <PathsEditor step={ step } spec={ spec } flow={ flow } /> }
			{ problems.length > 0 && (
				<ul className="scrm-auto-problems">
					{ problems.map( ( p, i ) => (
						<li key={ i }>{ p.message }</li>
					) ) }
				</ul>
			) }
		</section>
	);
}

/**
 * Who is in the automation or went through it, with what happened to each.
 *
 * @param {Object}   props
 * @param {Object}   props.automation Automation.
 * @param {boolean}  props.manual     Started by "Added by hand".
 * @param {Function} props.onChanged  After someone is added or taken out.
 */
function People( { automation, manual, onChanged } ) {
	const [ status, setStatus ] = useState( 'open' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ adding, setAdding ] = useState( null );
	const [ revision, setRevision ] = useState( 0 );
	const statuses = runStatuses();

	useEffect( () => {
		let live = true;
		list( `automations/${ automation.id }/runs`, { status, page, per_page: 25 } )
			.then( ( found ) => live && ( setResult( found ), setError( null ) ) )
			.catch( async ( rejection ) => live && setError( ( await normalizeError( rejection ) ).message ) );
		return () => {
			live = false;
		};
	}, [ automation.id, status, page, revision ] );

	async function takeOut( run ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Take this contact out of the automation? Its emails that have not gone yet will not go.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await post( `/automations/${ automation.id }/runs/${ run.id }/remove` );
			notify( __( 'Taken out.', 'stedica-crm' ) );
			setRevision( ( r ) => r + 1 );
			onChanged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function add() {
		try {
			const done = await post( `/automations/${ automation.id }/start`, { contact_ids: [ adding ] } );
			notify( done.started ? __( 'Added. The first step runs within a few minutes.', 'stedica-crm' ) : __( 'Not added: the contact is already in it, or has been through it and may not start again.', 'stedica-crm' ) );
			setAdding( null );
			if ( done.started ) {
				// A short automation can finish at once, so show everyone, not only who is in it.
				setStatus( '' );
				setPage( 1 );
			}
			setRevision( ( r ) => r + 1 );
			onChanged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<section className="scrm-card">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'People', 'stedica-crm' ) }</h2>
				<SelectControl
					label={ __( 'Show', 'stedica-crm' ) }
					hideLabelFromVision
					value={ status }
					options={ [
						{ value: 'open', label: __( 'In it now', 'stedica-crm' ) },
						{ value: '', label: _x( 'Everyone', 'people in an automation', 'stedica-crm' ) },
						{ value: 'completed', label: statuses.completed },
						{ value: 'cancelled', label: statuses.cancelled },
						{ value: 'failed', label: statuses.failed },
					] }
					onChange={ ( value ) => ( setStatus( value ), setPage( 1 ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>
			{ manual && automation.status === 'active' && (
				<div className="scrm-auto-add-people">
					<ContactPicker label={ __( 'Add a contact', 'stedica-crm' ) } value={ adding } onChange={ setAdding } />
					<Button variant="secondary" onClick={ add } disabled={ ! adding } __next40pxDefaultSize>
						{ __( 'Add', 'stedica-crm' ) }
					</Button>
				</div>
			) }
			{ error && <p role="alert">{ error }</p> }
			{ ! error && ! result && <Spinner /> }
			{ result && result.items.length === 0 && <p className="scrm-empty">{ status === 'open' ? __( 'Nobody is in this automation right now.', 'stedica-crm' ) : __( 'Nobody here yet.', 'stedica-crm' ) }</p> }
			{ result && result.items.length > 0 && <RunList runs={ result.items } onTakeOut={ takeOut } showContact /> }
			{ result && result.totalPages > 1 && (
				<div className="scrm-pager">
					<Button variant="tertiary" onClick={ () => setPage( page - 1 ) } disabled={ page <= 1 }>
						{ __( 'Newer', 'stedica-crm' ) }
					</Button>
					<span className="scrm-muted">{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'stedica-crm' ), page, result.totalPages ) }</span>
					<Button variant="tertiary" onClick={ () => setPage( page + 1 ) } disabled={ page >= result.totalPages }>
						{ __( 'Older', 'stedica-crm' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

/**
 * The versions of an automation and its totals.
 *
 * @param {Object}   props
 * @param {Object}   props.automation Automation.
 * @param {Object}   props.report     Report from the server.
 * @param {boolean}  props.dirty      Whether the flow has changes not saved yet.
 * @param {Function} props.onChanged  Reloads the automation and its report after a section changed it.
 */
function History( { automation, report, dirty, onChanged } ) {
	if ( ! report ) {
		return <Spinner />;
	}
	const statuses = runStatuses();
	const counts = report.counts || {};
	return (
		<>
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Totals', 'stedica-crm' ) }</h2>
				<dl className="scrm-auto-totals">
					<div>
						<dt>{ __( 'In it now', 'stedica-crm' ) }</dt>
						<dd>{ ( counts.active || 0 ) + ( counts.waiting || 0 ) }</dd>
					</div>
					{ [ 'completed', 'cancelled', 'failed' ].map( ( key ) => (
						<div key={ key }>
							<dt>{ statuses[ key ] }</dt>
							<dd>{ counts[ key ] || 0 }</dd>
						</div>
					) ) }
				</dl>
			</section>
			<ReportSections screen="automation" automation={ automation } report={ report } dirty={ dirty } onChanged={ onChanged } />
			<section className="scrm-card">
				<h2 className="scrm-card__title">{ __( 'Versions', 'stedica-crm' ) }</h2>
				<p className="scrm-muted">{ __( 'Each time a change is saved to an automation that is on, it becomes a new version. People already in it finish the version they started; new people get the latest.', 'stedica-crm' ) }</p>
				{ report.versions.length === 0 ? (
					<p className="scrm-empty">{ __( 'No versions yet: the first one is made when the automation is turned on.', 'stedica-crm' ) }</p>
				) : (
					<ul className="scrm-rows">
						{ report.versions.map( ( version ) => (
							<li key={ version.id } className="scrm-rows__row">
								<span className="scrm-rows__main">
									<strong>{ /* translators: %d: version number. */ sprintf( __( 'Version %d', 'stedica-crm' ), version.number ) }</strong>
									<span>{ timeAgo( version.created_at ) }</span>
								</span>
								{ version.id === automation.live_version_id && <span className="scrm-chip scrm-chip--run-active">{ __( 'Live', 'stedica-crm' ) }</span> }
								<span className="scrm-rows__count">{ /* translators: %d: number of contacts. */ sprintf( _n( '%d contact', '%d contacts', version.runs, 'stedica-crm' ), version.runs ) }</span>
							</li>
						) ) }
					</ul>
				) }
			</section>
		</>
	);
}

/**
 * Saves the automation as a file another site can import.
 *
 * @param {Object} automation Automation.
 */
async function download( automation ) {
	try {
		const data = await request( `/automations/${ automation.id }/export` );
		const blob = new window.Blob( [ JSON.stringify( data, null, 2 ) ], { type: 'application/json' } );
		const link = document.createElement( 'a' );
		link.href = URL.createObjectURL( blob );
		link.download = `${ automation.name.replace( /[^\p{L}\p{N}]+/gu, '-' ).replace( /^-|-$/g, '' ).toLowerCase() || 'automation' }.json`;
		document.body.appendChild( link );
		link.click();
		link.remove();
		URL.revokeObjectURL( link.href );
	} catch ( rejection ) {
		notify( ( await normalizeError( rejection ) ).message );
	}
}

export default function AutomationBuilder( { id } ) {
	// Redraws step summaries when an extension's input learns names (see automationInputs).
	automationInputs.useRevision();
	const meta = useAutomationMeta();
	const lookups = useLookups();
	const isPhone = useIsPhone();
	const [ record, setRecord ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ selected, setSelected ] = useState( 'trigger' );
	const [ problems, setProblems ] = useState( [] );
	const [ report, setReport ] = useState( null );
	const [ adding, setAdding ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ tab, setTab ] = useState( 'flow' );
	const editorRef = useRef( null );

	const load = useCallback( () => {
		get( 'automations', id )
			.then( ( found ) => {
				setRecord( found );
				setDraft( draftOf( found ) );
				setProblems( found.problems || [] );
				setError( null );
			} )
			.catch( async ( rejection ) => setError( ( await normalizeError( rejection ) ).message ) );
	}, [ id ] );
	useEffect( () => {
		load();
	}, [ load ] );

	const loadReport = useCallback( () => {
		request( `/automations/${ id }/report` )
			.then( setReport )
			.catch( () => setReport( null ) );
	}, [ id ] );
	useEffect( () => {
		loadReport();
	}, [ loadReport ] );

	// What still needs filling in, checked on the server as the flow changes.
	const definitionKey = draft ? JSON.stringify( draft.definition ) : '';
	useEffect( () => {
		if ( ! draft || ! meta ) {
			return undefined;
		}
		let live = true;
		const timer = setTimeout( () => {
			post( '/automations/check', { definition: cleanDefinition( draft.definition, meta ) } )
				.then( ( result ) => live && setProblems( result.problems ) )
				.catch( () => {} );
		}, 500 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ definitionKey, meta ] );

	const specs = useMemo( () => Object.fromEntries( ( meta?.steps || [] ).map( ( spec ) => [ spec.key, spec ] ) ), [ meta ] );
	const branching = useCallback( ( type ) => !! specs[ type ]?.branches || !! specs[ type ]?.paths, [ specs ] );

	if ( error ) {
		return (
			<div className="scrm-record">
				<p role="alert">{ error }</p>
				<a href="#/automations">{ __( 'Back to automations', 'stedica-crm' ) }</a>
			</div>
		);
	}
	if ( ! record || ! draft || meta === null ) {
		return <Spinner />;
	}
	if ( meta === false ) {
		return <p role="alert">{ __( 'The automation builder could not load. Reload the page to try again.', 'stedica-crm' ) }</p>;
	}

	const dirty = JSON.stringify( draft ) !== JSON.stringify( draftOf( record ) );
	const readOnly = isPhone;
	const statuses = automationStatuses();
	const setDefinition = ( definition ) => setDraft( ( previous ) => ( { ...previous, definition } ) );
	const setSteps = ( fn ) => setDraft( ( previous ) => ( { ...previous, definition: { ...previous.definition, steps: fn( previous.definition.steps ) } } ) );
	const taken = () => new Set( allSteps( draft.definition.steps ).map( ( s ) => s.id ) );
	const replaceRecord = ( next ) => {
		setRecord( next );
		automationsResource.refresh();
	};

	async function newEmail() {
		try {
			const email = await post( `/automations/${ id }/emails`, { name: draft.name } );
			setRecord( ( previous ) => ( { ...previous, emails: { ...previous.emails, [ email.id ]: { id: email.id, name: email.name, subject: email.subject, sent: 0, opens: 0, clicks: 0 } } } ) );
			return email.id;
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
			return 0;
		}
	}

	const context = { meta, lookups, readOnly, dirty, newEmail, automation: { id: record.id, emails: record.emails || {} } };

	const flow = {
		draft,
		meta,
		specs,
		lookups,
		context,
		problems,
		readOnly,
		record,
		replaceRecord,
		status: record.status,
		stats: report?.steps,
		selected,
		branching,
		select: ( next ) => {
			setSelected( next );
			if ( next && editorRef.current && window.matchMedia( '(max-width: 1100px)' ).matches ) {
				window.requestAnimationFrame( () => editorRef.current?.scrollIntoView( { behavior: 'smooth', block: 'start' } ) );
			}
		},
		setDefinition,
		setTrigger: ( trigger ) => setDefinition( { ...draft.definition, trigger } ),
		setStep: ( stepId, patch ) => setSteps( ( steps ) => updateStep( steps, stepId, patch ) ),
		add: ( where, index ) => setAdding( { where, index } ),
		canMove: ( stepId, delta ) => canMove( draft.definition.steps, stepId, delta, branching ),
		move: ( stepId, delta ) => setSteps( ( steps ) => moveStep( steps, stepId, delta ) ),
		duplicate: ( step ) => {
			const place = placeOf( draft.definition.steps, step.id );
			const copyOf = { id: newStepId( taken() ), type: step.type, settings: JSON.parse( JSON.stringify( step.settings || {} ) ) };
			setSteps( ( steps ) => insertStep( steps, place.where, place.index + 1, copyOf, false ) );
			setSelected( copyOf.id );
		},
		remove: ( step ) => {
			const inside = allSteps( children( step ).flatMap( ( { list: inner } ) => inner ) ).length;
			const question = inside
				? /* translators: %d: number of steps inside the branches. */ sprintf( _n( 'Delete this step and the %d step in its branches?', 'Delete this step and the %d steps in its branches?', inside, 'stedica-crm' ), inside )
				: __( 'Delete this step?', 'stedica-crm' );
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( question ) ) {
				return;
			}
			setSteps( ( steps ) => removeStep( steps, step.id ) );
			setSelected( 'trigger' );
		},
	};

	function choose( type ) {
		const spec = specs[ type ];
		const step = { id: newStepId( taken() ), type, settings: withDefaults( spec.fields, {} ), ...( spec.paths ? { paths: startingPaths( spec ) } : {} ) };
		setSteps( ( steps ) => insertStep( steps, adding.where, adding.index, step, branching( type ) ) );
		setAdding( null );
		setSelected( step.id );
	}

	async function save() {
		setSaving( true );
		try {
			const saved = await update( 'automations', id, { name: draft.name, description: draft.description, definition: cleanDefinition( draft.definition, meta ), version: record.version } );
			setRecord( saved );
			setDraft( draftOf( saved ) );
			setProblems( saved.problems || [] );
			automationsResource.refresh();
			notify( saved.status === 'active' ? __( 'Saved. New contacts get this version; people already in it finish the one they started.', 'stedica-crm' ) : __( 'Saved.', 'stedica-crm' ) );
			loadReport();
		} catch ( rejection ) {
			const failure = await normalizeError( rejection );
			if ( failure.data?.problems ) {
				setProblems( failure.data.problems );
			}
			notify( failure.message );
		} finally {
			setSaving( false );
		}
	}

	async function act( action, message, question ) {
		// eslint-disable-next-line no-alert
		if ( question && ! window.confirm( question ) ) {
			return;
		}
		try {
			const result = await post( `/automations/${ id }/${ action }` );
			automationsResource.refresh();
			if ( action === 'duplicate' ) {
				navigate( `/automations/${ result.id }` );
			} else {
				setRecord( result );
				setDraft( draftOf( result ) );
				loadReport();
			}
			notify( message );
		} catch ( rejection ) {
			const failure = await normalizeError( rejection );
			if ( failure.data?.problems ) {
				setProblems( failure.data.problems );
			}
			notify( failure.message );
		}
	}

	async function destroy() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this automation? Everyone in it stops where they are, and its emails and figures go too. This cannot be undone.', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await remove( 'automations', id );
			automationsResource.refresh();
			notify( __( 'Deleted.', 'stedica-crm' ) );
			navigate( '/automations' );
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	const trigger = draft.definition.trigger;
	const triggerSpec = meta.triggers.find( ( t ) => t.key === trigger.key );
	const triggerSummary = summarize( triggerSpec, trigger.settings || {}, lookups, context );
	const triggerProblems = problems.filter( ( p ) => ! p.step );
	const sendsEmail = allSteps( draft.definition.steps ).some( ( s ) => s.type === 'send_email' );
	const recoveryClash = meta.recovery_on && trigger.key === 'cart_abandoned' && sendsEmail;
	const entry = entryRules().find( ( r ) => r.value === draft.definition.entry );

	const flowView = (
		<div className="scrm-record__columns scrm-auto-columns">
			<div className="scrm-record__main">
				{ recoveryClash && <Notice status="warning" isDismissible={ false }>{ __( 'The abandoned-cart recovery emails are on in Email settings, so people who leave a cart already get those. This automation would email them as well.', 'stedica-crm' ) }</Notice> }
				{ readOnly && <Notice status="info" isDismissible={ false }>{ __( 'Automations are edited on a larger screen. Here you can see the flow, turn it on and pause it.', 'stedica-crm' ) }</Notice> }
				<section className={ `scrm-card scrm-flow${ readOnly ? ' scrm-flow--read' : '' }` } aria-label={ __( 'Flow', 'stedica-crm' ) }>
					<ol className="scrm-flow__list scrm-flow__root">
						<li className="scrm-flow__step scrm-flow__step--trigger">
							<div className={ `scrm-flow__node${ selected === 'trigger' ? ' is-selected' : '' }${ triggerProblems.length ? ' has-problems' : '' }` }>
								<button type="button" className="scrm-flow__main" onClick={ () => flow.select( 'trigger' ) } aria-current={ selected === 'trigger' ? 'step' : undefined }>
									<span className="scrm-flow__kicker">{ __( 'Starts when', 'stedica-crm' ) }</span>
									<span className="scrm-flow__label">{ triggerSpec?.label || __( 'Choose what starts it', 'stedica-crm' ) }</span>
									{ triggerSummary && <span className="scrm-flow__summary">{ triggerSummary }</span> }
									{ entry && <span className="scrm-flow__summary">{ /* translators: %s: how often, e.g. "Only once". */ sprintf( __( 'Each contact: %s', 'stedica-crm' ), entry.label ) }</span> }
									{ triggerProblems.length > 0 && (
										<span className="scrm-flow__problem">
											<Icon icon={ caution } size={ 16 } />
											{ /* translators: %d: number of problems. */ sprintf( _n( '%d thing to finish', '%d things to finish', triggerProblems.length, 'stedica-crm' ), triggerProblems.length ) }
										</span>
									) }
								</button>
							</div>
						</li>
						<li className="scrm-flow__step scrm-flow__step--steps">
							<StepList steps={ draft.definition.steps } where={ { parent: null } } flow={ flow } />
						</li>
					</ol>
				</section>
			</div>
			<div className="scrm-record__side" ref={ editorRef }>
				{ selected ? (
					<NodeEditor flow={ flow } />
				) : (
					<section className="scrm-card">
						<p className="scrm-muted">{ __( 'Choose a step to change its settings, or use + to add one.', 'stedica-crm' ) }</p>
					</section>
				) }
				{ ! readOnly && (
					<section className="scrm-card">
						<TextareaControl
							label={ __( 'Notes for your team', 'stedica-crm' ) }
							value={ draft.description }
							onChange={ ( description ) => setDraft( { ...draft, description } ) }
							rows={ 3 }
							__nextHasNoMarginBottom
						/>
					</section>
				) }
			</div>
		</div>
	);

	return (
		<div className="scrm-record scrm-automation">
			<header className="scrm-record__header">
				<a className="scrm-record__back" href="#/automations" aria-label={ __( 'Back to automations', 'stedica-crm' ) }>
					←
				</a>
				<div className="scrm-record__title">
					{ readOnly ? (
						<h1>{ record.name }</h1>
					) : (
						<TextControl label={ __( 'Automation name', 'stedica-crm' ) } value={ draft.name } onChange={ ( name ) => setDraft( { ...draft, name } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					) }
					<p>
						<span className={ `scrm-chip scrm-chip--automation-${ record.status }` }>{ statuses[ record.status ] }</span>{ ' ' }
						{ record.entered > 0 && /* translators: 1: number of contacts who started, 2: number who finished. */ sprintf( __( '%1$d started, %2$d finished', 'stedica-crm' ), record.entered, record.completed ) }
					</p>
				</div>
			</header>
			<div className="scrm-quick-actions">
				{ ! readOnly && (
					<Button variant={ dirty ? 'primary' : 'secondary' } onClick={ save } isBusy={ saving } disabled={ saving || ! dirty || ! draft.name.trim() } __next40pxDefaultSize>
						{ __( 'Save', 'stedica-crm' ) }
					</Button>
				) }
				{ record.status !== 'active' && (
					<Button
						variant="primary"
						onClick={ () =>
							act(
								'activate',
								__( 'The automation is on.', 'stedica-crm' ),
								record.status === 'draft' ? __( 'Turn this automation on? From now on, contacts who meet the trigger start it.', 'stedica-crm' ) : null
							)
						}
						disabled={ dirty || problems.length > 0 }
						__next40pxDefaultSize
					>
						{ record.status === 'paused' ? __( 'Turn back on', 'stedica-crm' ) : __( 'Turn on', 'stedica-crm' ) }
					</Button>
				) }
				{ record.status === 'active' && (
					<Button variant="secondary" onClick={ () => act( 'pause', __( 'Paused. People in it stay where they are until you turn it back on.', 'stedica-crm' ) ) } __next40pxDefaultSize>
						{ __( 'Pause', 'stedica-crm' ) }
					</Button>
				) }
				<DropdownMenu icon={ moreVertical } label={ __( 'More actions', 'stedica-crm' ) }>
					{ ( { onClose } ) => (
						<MenuGroup>
							<MenuItem onClick={ () => ( act( 'duplicate', __( 'Copied.', 'stedica-crm' ) ), onClose() ) }>{ __( 'Duplicate', 'stedica-crm' ) }</MenuItem>
							<MenuItem onClick={ () => ( download( record ), onClose() ) }>{ __( 'Export to a file', 'stedica-crm' ) }</MenuItem>
							<MenuItem isDestructive onClick={ () => ( destroy(), onClose() ) }>
								{ __( 'Delete', 'stedica-crm' ) }
							</MenuItem>
						</MenuGroup>
					) }
				</DropdownMenu>
			</div>
			{ dirty && problems.length === 0 && record.status !== 'active' && <p className="scrm-hint">{ __( 'Save your changes before you turn it on.', 'stedica-crm' ) }</p> }
			{ ! dirty && problems.length > 0 && record.status !== 'active' && <p className="scrm-hint">{ __( 'Finish the steps marked in the flow before you turn it on.', 'stedica-crm' ) }</p> }
			<TabPanel
				className="scrm-tabs"
				initialTabName={ tab }
				onSelect={ setTab }
				tabs={ [
					{ name: 'flow', title: __( 'Flow', 'stedica-crm' ) },
					{ name: 'people', title: __( 'People', 'stedica-crm' ) },
					{ name: 'history', title: __( 'Totals and versions', 'stedica-crm' ) },
				] }
			>
				{ ( current ) =>
					( {
						flow: flowView,
						people: <People automation={ record } manual={ trigger.key === 'manual' && record.definition?.trigger?.key === 'manual' } onChanged={ loadReport } />,
						history: (
							<History
								automation={ record }
								report={ report }
								dirty={ dirty }
								onChanged={ () => {
									load();
									loadReport();
								} }
							/>
						),
					} )[ current.name ]
				}
			</TabPanel>
			{ adding && <AddStepDialog meta={ meta } moves={ ( placeOfList( draft.definition.steps, adding.where )?.length || 0 ) > adding.index } onChoose={ choose } onClose={ () => setAdding( null ) } /> }
		</div>
	);
}

/**
 * The steps of one list.
 *
 * @param {Array}  steps Steps.
 * @param {Object} where Which list.
 * @return {Array|null} Its steps.
 */
function placeOfList( steps, where ) {
	if ( ! where?.parent ) {
		return steps;
	}
	const parent = allSteps( steps ).find( ( s ) => s.id === where.parent );
	return parent ? children( parent ).find( ( { branch } ) => branch === where.branch )?.list || [] : null;
}
