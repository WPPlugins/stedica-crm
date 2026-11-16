/**
 * Editor side of the blocks. Their titles, attributes and front-end output come from
 * blocks/<name>/block.json and PHP; this file only adds the editing controls.
 */
import apiFetch from '@wordpress/api-fetch';
import { InnerBlocks, InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { registerBlockType } from '@wordpress/blocks';
import { ExternalLink, FormTokenField, Notice, PanelBody, Placeholder, RangeControl, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

const config = window.stedicaCRMBlocks || {};
let pending = null;

/**
 * Forms, and the tags, segments and stages a restricted block can require. Fetched once
 * per editor session.
 *
 * @return {Object|null} Options, or null while loading.
 */
function useOptions() {
	const [ options, setOptions ] = useState( null );
	useEffect( () => {
		let live = true;
		pending ??= apiFetch( { path: '/stedica-crm/v1/forms/options' } ).catch( () => ( { forms: [], can_target: false, tags: [], segments: [], stages: [] } ) );
		pending.then( ( result ) => live && setOptions( result ) );
		return () => {
			live = false;
		};
	}, [] );
	return options;
}

function FormPicker( { options, value, onChange, label, allowNone = false } ) {
	return (
		<SelectControl
			label={ label }
			value={ String( value || 0 ) }
			options={ [
				{ value: '0', label: allowNone ? __( 'No form', 'stedica-crm' ) : __( 'Choose a form…', 'stedica-crm' ) },
				...options.forms.map( ( form ) => ( {
					value: String( form.id ),
					/* translators: %s: form name. */
					label: form.enabled ? form.name : sprintf( __( '%s (off)', 'stedica-crm' ), form.name ),
				} ) ),
			] }
			onChange={ ( id ) => onChange( Number( id ) ) }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		/>
	);
}

/**
 * Points to Stedica Surveys & Forms for longer forms, when it is active.
 *
 * @return {Element|null} The note, or null without Surveys & Forms.
 */
function SurveysNote() {
	if ( ! config.surveysUrl ) {
		return null;
	}
	return (
		<p className="stedica-crm-form__surveys">
			{ __( 'For longer forms with steps, file uploads, calculations or payments, use Stedica Surveys & Forms. It can send its entries to this CRM.', 'stedica-crm' ) }{ ' ' }
			<ExternalLink href={ config.surveysUrl }>{ __( 'Create a form in Stedica Surveys & Forms', 'stedica-crm' ) }</ExternalLink>
		</p>
	);
}

const DISPLAY = () => [
	{ value: 'inline', label: __( 'In the page', 'stedica-crm' ) },
	{ value: 'modal', label: __( 'In a pop-up, opened by a button', 'stedica-crm' ) },
	{ value: 'slide-in', label: __( 'Slides in after a delay', 'stedica-crm' ) },
];

registerBlockType( 'stedica-crm/form', {
	edit( { attributes, setAttributes } ) {
		const blockProps = useBlockProps();
		const options = useOptions();
		const { formId, display, buttonLabel, delay } = attributes;

		if ( ! options ) {
			return (
				<div { ...blockProps }>
					<Spinner />
				</div>
			);
		}
		const controls = (
			<InspectorControls>
				<PanelBody title={ __( 'Form', 'stedica-crm' ) }>
					<FormPicker options={ options } value={ formId } onChange={ ( id ) => setAttributes( { formId: id } ) } label={ __( 'Form', 'stedica-crm' ) } />
					<SelectControl label={ __( 'Show it', 'stedica-crm' ) } value={ display } options={ DISPLAY() } onChange={ ( value ) => setAttributes( { display: value } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					{ display === 'modal' && (
						<TextControl
							label={ __( 'Button label', 'stedica-crm' ) }
							help={ __( 'Leave empty to use the form’s name.', 'stedica-crm' ) }
							value={ buttonLabel }
							onChange={ ( value ) => setAttributes( { buttonLabel: value } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) }
					{ display === 'slide-in' && (
						<RangeControl label={ __( 'Seconds before it slides in', 'stedica-crm' ) } value={ delay } min={ 0 } max={ 120 } onChange={ ( value ) => setAttributes( { delay: value ?? 10 } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					) }
					<SurveysNote />
				</PanelBody>
			</InspectorControls>
		);

		if ( ! formId ) {
			return (
				<div { ...blockProps }>
					{ controls }
					<Placeholder icon="feedback" label={ __( 'Stedica CRM form', 'stedica-crm' ) } instructions={ options.forms.length ? __( 'Choose the form to show.', 'stedica-crm' ) : __( 'There are no forms yet. Create one in the CRM first.', 'stedica-crm' ) }>
						{ options.forms.length > 0 && <FormPicker options={ options } value={ formId } onChange={ ( id ) => setAttributes( { formId: id } ) } label={ __( 'Form', 'stedica-crm' ) } /> }
						{ config.formsUrl && <ExternalLink href={ config.formsUrl }>{ __( 'Manage forms', 'stedica-crm' ) }</ExternalLink> }
						<SurveysNote />
					</Placeholder>
				</div>
			);
		}
		return (
			<div { ...blockProps }>
				{ controls }
				{ display !== 'inline' && (
					<p className="stedica-crm-form__editor-note">
						{ display === 'modal'
							? __( 'On the page, this form opens from a button.', 'stedica-crm' )
							: /* translators: %d: number of seconds. */ sprintf( __( 'On the page, this form slides in after %d seconds.', 'stedica-crm' ), delay ) }
					</p>
				) }
				<ServerSideRender block="stedica-crm/form" attributes={ { formId, display: 'inline' } } />
			</div>
		);
	},
	save: () => null,
} );

const RULES = () => [
	{ value: 'tag', label: __( 'Contacts with any of these tags', 'stedica-crm' ) },
	{ value: 'segment', label: __( 'Contacts in any of these segments', 'stedica-crm' ) },
	{ value: 'stage', label: __( 'Contacts at any of these stages', 'stedica-crm' ) },
];

registerBlockType( 'stedica-crm/restricted', {
	edit( { attributes, setAttributes } ) {
		const blockProps = useBlockProps( { className: 'stedica-crm-restricted is-editing' } );
		const options = useOptions();
		const { rule, values, message, formId } = attributes;
		const choices = options ? { tag: options.tags, segment: options.segments, stage: options.stages }[ rule ] || [] : [];
		const selected = values.map( ( value ) => choices.find( ( choice ) => String( choice.value ) === String( value ) )?.label ).filter( Boolean );
		const ruleLabel = RULES().find( ( r ) => r.value === rule )?.label;

		return (
			<div { ...blockProps }>
				<InspectorControls>
					<PanelBody title={ __( 'Who can see it', 'stedica-crm' ) }>
						{ ! options && <Spinner /> }
						{ options && ! options.can_target && (
							<Notice status="info" isDismissible={ false }>
								{ __( 'Only CRM users can choose who sees this content.', 'stedica-crm' ) }
							</Notice>
						) }
						{ options?.can_target && (
							<>
								<SelectControl label={ __( 'Show it to', 'stedica-crm' ) } value={ rule } options={ RULES() } onChange={ ( value ) => setAttributes( { rule: value, values: [] } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
								<FormTokenField
									label={ __( 'Which ones', 'stedica-crm' ) }
									value={ selected }
									suggestions={ choices.map( ( choice ) => choice.label ) }
									onChange={ ( labels ) => setAttributes( { values: labels.map( ( label ) => choices.find( ( choice ) => choice.label === label )?.value ).filter( ( v ) => v !== undefined ) } ) }
									__experimentalExpandOnFocus
									__experimentalValidateInput={ ( label ) => choices.some( ( choice ) => choice.label === label ) }
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
							</>
						) }
					</PanelBody>
					<PanelBody title={ __( 'Everyone else sees', 'stedica-crm' ) }>
						<TextareaControl
							label={ __( 'Message', 'stedica-crm' ) }
							placeholder={ __( 'For example: Sign up to read the rest.', 'stedica-crm' ) }
							value={ message }
							onChange={ ( value ) => setAttributes( { message: value } ) }
							rows={ 3 }
							__nextHasNoMarginBottom
						/>
						{ options && <FormPicker options={ options } value={ formId } onChange={ ( id ) => setAttributes( { formId: id } ) } label={ __( 'And this form', 'stedica-crm' ) } allowNone /> }
						<p className="components-base-control__help">
							{ rule === 'tag'
								? __( 'Visitors who are not logged in see the content as soon as they send a form that adds one of these tags.', 'stedica-crm' )
								: __( 'Segment and stage rules apply to logged-in users only: an email typed into a form does not prove who someone is.', 'stedica-crm' ) }
						</p>
					</PanelBody>
				</InspectorControls>
				<p className="stedica-crm-restricted__label">
					{ selected.length
						? /* translators: 1: rule, e.g. "Contacts with any of these tags", 2: comma-separated names. */ sprintf( __( 'Visible only to: %1$s: %2$s', 'stedica-crm' ), ruleLabel, selected.join( ', ' ) )
						: __( 'Restricted content: choose who can see it in the block settings. Until then, nobody can.', 'stedica-crm' ) }
				</p>
				<InnerBlocks />
			</div>
		);
	},
	save: () => <InnerBlocks.Content />,
} );

registerBlockType( 'stedica-crm/portal', {
	edit() {
		const blockProps = useBlockProps();
		return (
			<div { ...blockProps }>
				<Placeholder icon="id-alt" label={ __( 'Stedica CRM client portal', 'stedica-crm' ) }>
					<p>
						{ __( 'Signed-in clients see their quotes and invoices, the files you shared with them, and their details, email choices and privacy requests here. Visitors who are not signed in see a sign-in form.', 'stedica-crm' ) }
					</p>
					<p>{ __( 'Give a client access from their contact page in the CRM.', 'stedica-crm' ) }</p>
				</Placeholder>
			</div>
		);
	},
	save: () => null,
} );
