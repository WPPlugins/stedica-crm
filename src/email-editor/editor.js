/**
 * The editor frame: a top bar (back, add block, undo, preview, test, save), the canvas styled
 * like the email, and a sidebar with the email's settings and design or the selected block's
 * settings. Content is saved as block markup; the server turns it into email HTML.
 */
import apiFetch from '@wordpress/api-fetch';
import { BlockCanvas, BlockEditorProvider, BlockInspector, Inserter, store as blockEditorStore } from '@wordpress/block-editor';
import { parse, serialize } from '@wordpress/blocks';
import { Button, Dropdown, Notice, PanelBody, Popover, SlotFillProvider, Spinner, TextControl } from '@wordpress/components';
import { useStateWithHistory } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { chevronLeft, desktop, mobile, pencil, redo as redoIcon, undo as undoIcon } from '@wordpress/icons';
import { ShortcutProvider } from '@wordpress/keyboard-shortcuts';
import { uploadMedia } from '@wordpress/media-utils';

import DesignPanel, { DEFAULT_DESIGN, FONT_STACKS } from './design-panel';
import { MergeTagList } from './merge-tags';

const NS = '/stedica-crm/v1';
const EDITABLE = [ 'draft', 'scheduled', 'paused' ];

async function message( error ) {
	return error?.message || __( 'Something went wrong. Please try again.', 'stedica-crm' );
}

/**
 * CSS that makes the canvas look like the email.
 *
 * @param {Object}        design Design.
 * @param {Array<Object>} colors Palette.
 * @param {Array<Object>} sizes  Font sizes.
 * @return {string} CSS.
 */
/**
 * A link tag for a stylesheet address.
 *
 * @param {string} url Address.
 * @return {string} HTML.
 */
const stylesheetTag = ( url ) => {
	const link = document.createElement( 'link' );
	link.rel = 'stylesheet';
	link.href = url;
	return link.outerHTML;
};

function canvasCss( design, colors, sizes ) {
	const d = { ...DEFAULT_DESIGN, ...design };
	const palette = colors.map( ( c ) => `.has-${ c.slug }-color{color:${ c.color } !important}.has-${ c.slug }-background-color{background-color:${ c.color } !important;padding:12px 16px}` ).join( '' );
	const fontSizes = sizes.map( ( s ) => `.has-${ s.slug }-font-size{font-size:${ s.size } !important}` ).join( '' );
	return `
		html,body{background:${ d.background };margin:0}
		.is-root-container{box-sizing:border-box;max-width:${ d.width }px;margin:32px auto;padding:32px;background:${ d.content };color:${ d.text };font-family:${ FONT_STACKS[ d.font ] || FONT_STACKS.system };font-size:16px;line-height:1.6;min-height:240px}
		.is-layout-flex{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
		.is-layout-flex>*{margin:0}
		.is-root-container p,.is-root-container ul,.is-root-container ol{margin:0 0 16px}
		.is-root-container h1{font-size:28px;line-height:1.25;margin:0 0 16px}
		.is-root-container h2{font-size:22px;line-height:1.3;margin:0 0 14px}
		.is-root-container h3{font-size:18px;margin:0 0 12px}
		.is-root-container a{color:${ d.link }}
		.is-root-container blockquote{margin:0 0 16px;padding-left:16px;border-left:4px solid ${ d.link }}
		.is-root-container .wp-block-button__link{background-color:${ d.button };color:${ d.button_text };border-radius:4px;padding:12px 24px;text-decoration:none;font-weight:600}
		.is-root-container .wp-block-button.is-style-outline .wp-block-button__link{background:transparent;color:${ d.button };border:2px solid ${ d.button }}
		.is-root-container img{max-width:100%;height:auto}
		.is-root-container hr{border:0;border-top:1px solid #e5e7eb}
		.scrm-cart-block{border:1px dashed #c3c4c7;padding:12px}
		.scrm-cart-block table{width:100%;border-collapse:collapse}
		.scrm-cart-block td{padding:6px 0;border-bottom:1px solid #e5e7eb}
		.scrm-cart-block td:last-child{text-align:right}
		.scrm-cart-block__total td{font-weight:700;border-bottom:0}
		.scrm-cart-block__note{font-size:13px;color:#6b7280;margin:0 0 8px}
		${ palette }${ fontSizes }`;
}

function Preview( { content, design, meta, type, width } ) {
	const [ html, setHtml ] = useState( null );
	const [ error, setError ] = useState( null );
	useEffect( () => {
		let live = true;
		apiFetch( { path: `${ NS }/campaigns/preview`, method: 'POST', data: { content, design, subject: meta.subject, preheader: meta.preheader, type } } )
			.then( ( rendered ) => live && setHtml( rendered.html ) )
			.catch( async ( rejection ) => live && setError( await message( rejection ) ) );
		return () => {
			live = false;
		};
	}, [ content, design, meta.subject, meta.preheader, type ] );
	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( html === null ) {
		return <Spinner />;
	}
	return (
		<div className="scrm-ee__preview">
			{ meta.subject && (
				<p className="scrm-ee__preview-subject">
					<strong>{ meta.subject }</strong> { meta.preheader }
				</p>
			) }
			<iframe className={ `scrm-ee__preview-frame scrm-ee__preview-frame--${ width }` } title={ __( 'Email preview', 'stedica-crm' ) } srcDoc={ html } sandbox="" />
		</div>
	);
}

function TestButton( { id, disabled, email } ) {
	const [ to, setTo ] = useState( email || '' );
	const [ busy, setBusy ] = useState( false );
	const [ note, setNote ] = useState( '' );
	async function send() {
		setBusy( true );
		setNote( '' );
		try {
			await apiFetch( { path: `${ NS }/campaigns/${ id }/test`, method: 'POST', data: { email: to.trim() } } );
			/* translators: %s: email address. */
			setNote( sprintf( __( 'Test sent to %s.', 'stedica-crm' ), to.trim() ) );
		} catch ( rejection ) {
			setNote( await message( rejection ) );
		} finally {
			setBusy( false );
		}
	}
	return (
		<Dropdown
			popoverProps={ { placement: 'bottom-end' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button variant="tertiary" onClick={ onToggle } aria-expanded={ isOpen } disabled={ disabled } label={ disabled ? __( 'Save first, then send a test.', 'stedica-crm' ) : undefined } showTooltip={ disabled } __next40pxDefaultSize>
					{ __( 'Send test', 'stedica-crm' ) }
				</Button>
			) }
			renderContent={ () => (
				<div className="scrm-ee__test">
					<TextControl label={ __( 'Send a test to', 'stedica-crm' ) } type="email" value={ to } onChange={ setTo } __next40pxDefaultSize __nextHasNoMarginBottom />
					<Button variant="primary" onClick={ send } isBusy={ busy } disabled={ busy || ! /\S+@\S+\.\S+/.test( to ) } __next40pxDefaultSize>
						{ __( 'Send test', 'stedica-crm' ) }
					</Button>
					{ note && (
						<p role="status" className="scrm-ee__note">
							{ note }
						</p>
					) }
				</div>
			) }
		/>
	);
}

function Sidebar( { meta, setMeta, design, setDesign, colors, isRecovery, kind } ) {
	const selected = useSelect( ( select ) => select( blockEditorStore ).getSelectedBlockClientId(), [] );
	const [ tab, setTab ] = useState( 'email' );
	const previous = useRef( selected );
	useEffect( () => {
		if ( selected && selected !== previous.current ) {
			setTab( 'block' );
		}
		previous.current = selected;
	}, [ selected ] );
	return (
		<aside className="scrm-ee__sidebar" aria-label={ __( 'Settings', 'stedica-crm' ) }>
			<div className="scrm-ee__tabs" role="tablist">
				{ [
					[ 'email', __( 'Email', 'stedica-crm' ) ],
					[ 'block', __( 'Block', 'stedica-crm' ) ],
				].map( ( [ name, label ] ) => (
					<button key={ name } type="button" role="tab" aria-selected={ tab === name } className={ tab === name ? 'is-active' : '' } onClick={ () => setTab( name ) }>
						{ label }
					</button>
				) ) }
			</div>
			{ tab === 'block' ? (
				selected ? (
					<BlockInspector />
				) : (
					<p className="scrm-ee__empty">{ __( 'Select a block to see its settings.', 'stedica-crm' ) }</p>
				)
			) : (
				<>
					<PanelBody title={ __( 'Email', 'stedica-crm' ) }>
						<TextControl label={ kind === 'template' ? __( 'Template name', 'stedica-crm' ) : __( 'Name', 'stedica-crm' ) } value={ meta.name } onChange={ ( name ) => setMeta( { ...meta, name } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextControl label={ __( 'Subject', 'stedica-crm' ) } value={ meta.subject } onChange={ ( subject ) => setMeta( { ...meta, subject } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
						<TextControl label={ __( 'Preview text', 'stedica-crm' ) } help={ __( 'Shows after the subject in most inboxes.', 'stedica-crm' ) } value={ meta.preheader } onChange={ ( preheader ) => setMeta( { ...meta, preheader } ) } __next40pxDefaultSize __nextHasNoMarginBottom />
					</PanelBody>
					<PanelBody title={ __( 'Personalise', 'stedica-crm' ) } initialOpen={ false }>
						<p className="scrm-ee__help">{ __( 'In a paragraph or heading, use the Personalise button in the block toolbar to insert one of these at the cursor. Or copy one into the subject.', 'stedica-crm' ) }</p>
						<MergeTagList onPick={ ( text ) => window.navigator.clipboard?.writeText( text ) } />
						{ isRecovery && <p className="scrm-ee__help">{ __( 'Recovery emails can use the cart total and a link back to the cart. Add the Cart contents block to list the products.', 'stedica-crm' ) }</p> }
					</PanelBody>
					<DesignPanel design={ design } onChange={ setDesign } colors={ colors } />
				</>
			) }
		</aside>
	);
}

function Workspace( { boot, record, onSaved } ) {
	const isRecovery = record.type === 'recovery';
	const locked = boot.kind === 'campaign' && ! EDITABLE.includes( record.status );
	// Parsed once: saving updates the record's version, not the editor's blocks.
	// eslint-disable-next-line react-hooks/exhaustive-deps
	const initialBlocks = useMemo( () => parse( record.content || '' ), [] );
	const { value, setValue, hasUndo, hasRedo, undo, redo } = useStateWithHistory( { blocks: initialBlocks, selection: undefined } );
	const [ design, setDesign ] = useState( { ...DEFAULT_DESIGN, ...( record.design || {} ) } );
	const [ meta, setMeta ] = useState( { name: record.name || '', subject: record.subject || '', preheader: record.preheader || '' } );
	const [ mode, setMode ] = useState( locked ? 'desktop' : 'edit' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const saved = useRef( { blocks: initialBlocks, design: JSON.stringify( design ), meta: JSON.stringify( meta ) } );
	const dirty = ! locked && ( value.blocks !== saved.current.blocks || JSON.stringify( design ) !== saved.current.design || JSON.stringify( meta ) !== saved.current.meta );
	const path = boot.kind === 'template' ? `${ NS }/email-templates/${ record.id }` : `${ NS }/campaigns/${ record.id }`;
	const back = isRecovery ? boot.store : boot.back;

	const settings = useMemo(
		() => ( {
			allowedBlockTypes: boot.blocks.filter( ( name ) => name !== 'stedica-crm/cart' || isRecovery ),
			colors: boot.colors,
			fontSizes: boot.fontSizes,
			gradients: [],
			disableCustomGradients: true,
			disableCustomFontSizes: true,
			__experimentalFeatures: {
				color: { palette: { theme: boot.colors }, custom: true, defaultPalette: false, gradients: {}, customGradient: false, defaultGradients: false, duotone: {}, customDuotone: false, background: true, text: true, link: false },
				typography: { fontSizes: { theme: boot.fontSizes }, customFontSize: false, defaultFontSizes: false, lineHeight: false, dropCap: false, fontStyle: false, fontWeight: false, letterSpacing: false, textDecoration: false, textTransform: false, writingMode: false },
				spacing: { padding: false, margin: false, blockGap: false },
				border: { color: false, radius: false, style: false, width: false },
			},
			mediaUpload: ( { filesList, onFileChange, allowedTypes, onError } ) => uploadMedia( { filesList, onFileChange, allowedTypes, onError } ),
			hasFixedToolbar: false,
			focusMode: false,
			alignWide: false,
			supportsLayout: false,
			codeEditingEnabled: false,
			canLockBlocks: false,
			enableOpenverseMediaCategory: false,
			__experimentalBlockPatterns: [],
			__experimentalBlockPatternCategories: [],
			imageEditing: false,
			bodyPlaceholder: __( 'Write your email, or type / to choose a block', 'stedica-crm' ),
			// The block styles for the canvas iframe (Editor_Page::canvas_styles).
			__unstableResolvedAssets: { styles: ( boot.canvasStyles || [] ).map( stylesheetTag ).join( '' ), scripts: '' },
		} ),
		[ boot, isRecovery ]
	);

	async function save() {
		if ( ! dirty || saving ) {
			return;
		}
		setSaving( true );
		setError( null );
		try {
			const next = await apiFetch( { path, method: 'PATCH', data: { content: serialize( value.blocks ), design, name: meta.name, subject: meta.subject, preheader: meta.preheader, version: record.version } } );
			saved.current = { blocks: value.blocks, design: JSON.stringify( design ), meta: JSON.stringify( meta ) };
			onSaved( next );
		} catch ( rejection ) {
			setError( rejection?.code === 'stedica_crm_conflict' ? __( 'Someone else saved this email while you were editing. Copy your changes, reload the page and apply them again.', 'stedica-crm' ) : await message( rejection ) );
		} finally {
			setSaving( false );
		}
	}

	// Ctrl/⌘+S saves; Ctrl/⌘+Z and Ctrl/⌘+Shift+Z undo and redo (the canvas frame passes its keys up).
	const latest = useRef();
	latest.current = { save, undo, redo, hasUndo, hasRedo, locked };
	useEffect( () => {
		const onKey = ( event ) => {
			if ( ! ( event.metaKey || event.ctrlKey ) || latest.current.locked ) {
				return;
			}
			const key = event.key.toLowerCase();
			if ( key === 's' ) {
				event.preventDefault();
				latest.current.save();
			} else if ( key === 'z' && ! event.shiftKey && latest.current.hasUndo ) {
				event.preventDefault();
				latest.current.undo();
			} else if ( ( key === 'z' && event.shiftKey ) || key === 'y' ) {
				if ( latest.current.hasRedo ) {
					event.preventDefault();
					latest.current.redo();
				}
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [] );

	// Warn before leaving with unsaved changes.
	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	const content = mode === 'edit' ? '' : serialize( value.blocks );
	return (
		<ShortcutProvider>
			<SlotFillProvider>
				<BlockEditorProvider
					value={ value.blocks }
					selection={ value.selection }
					onInput={ ( blocks, { selection } ) => setValue( { blocks, selection }, true ) }
					onChange={ ( blocks, { selection } ) => setValue( { blocks, selection }, false ) }
					settings={ settings }
				>
					<div className="scrm-ee">
						<header className="scrm-ee__bar">
							<Button icon={ chevronLeft } href={ back } label={ __( 'Back to the CRM', 'stedica-crm' ) } showTooltip __next40pxDefaultSize />
							{ ! locked && mode === 'edit' && <Inserter position="bottom right" /> }
							{ ! locked && (
								<>
									<Button icon={ undoIcon } label={ __( 'Undo', 'stedica-crm' ) } onClick={ undo } disabled={ ! hasUndo } showTooltip __next40pxDefaultSize />
									<Button icon={ redoIcon } label={ __( 'Redo', 'stedica-crm' ) } onClick={ redo } disabled={ ! hasRedo } showTooltip __next40pxDefaultSize />
								</>
							) }
							<h1 className="scrm-ee__title">{ meta.name || __( 'Email', 'stedica-crm' ) }</h1>
							<div className="scrm-ee__modes" role="radiogroup" aria-label={ __( 'View', 'stedica-crm' ) }>
								{ [
									...( locked ? [] : [ [ 'edit', pencil, __( 'Edit', 'stedica-crm' ) ] ] ),
									[ 'desktop', desktop, __( 'Desktop preview', 'stedica-crm' ) ],
									[ 'phone', mobile, __( 'Phone preview', 'stedica-crm' ) ],
								].map( ( [ name, icon, label ] ) => (
									<Button key={ name } icon={ icon } label={ label } showTooltip role="radio" aria-checked={ mode === name } isPressed={ mode === name } onClick={ () => setMode( name ) } __next40pxDefaultSize />
								) ) }
							</div>
							{ boot.kind === 'campaign' && ! locked && <TestButton id={ record.id } disabled={ dirty } email={ boot.user?.email } /> }
							{ ! locked && (
								<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || ! dirty || ! meta.name.trim() } __next40pxDefaultSize>
									{ dirty ? __( 'Save', 'stedica-crm' ) : __( 'Saved', 'stedica-crm' ) }
								</Button>
							) }
						</header>
						{ error && (
							<Notice status="error" onRemove={ () => setError( null ) }>
								{ error }
							</Notice>
						) }
						{ locked && <Notice status="info" isDismissible={ false }>{ __( 'This campaign has gone out, so its content can no longer change. Duplicate it from the campaign page to send a new version.', 'stedica-crm' ) }</Notice> }
						<div className="scrm-ee__body">
							<main className="scrm-ee__canvas">
								{ mode === 'edit' ? (
									<BlockCanvas height="100%" styles={ [ { css: canvasCss( design, boot.colors, boot.fontSizes ) } ] } />
								) : (
									<Preview content={ content } design={ design } meta={ meta } type={ record.type || 'campaign' } width={ mode } />
								) }
							</main>
							{ ! locked && <Sidebar meta={ meta } setMeta={ setMeta } design={ design } setDesign={ setDesign } colors={ boot.colors } isRecovery={ isRecovery } kind={ boot.kind } /> }
						</div>
					</div>
					<Popover.Slot />
				</BlockEditorProvider>
			</SlotFillProvider>
		</ShortcutProvider>
	);
}

export default function Editor( { boot } ) {
	const [ record, setRecord ] = useState( null );
	const [ error, setError ] = useState( null );
	const path = boot.kind === 'template' ? `${ NS }/email-templates/${ boot.id }` : `${ NS }/campaigns/${ boot.id }`;

	useEffect( () => {
		if ( ! boot.id ) {
			setError( __( 'Open the editor from a campaign or a template.', 'stedica-crm' ) );
			return;
		}
		apiFetch( { path: `${ path }?context=edit` } )
			.then( setRecord )
			.catch( async ( rejection ) => setError( await message( rejection ) ) );
	}, [ boot.id, path ] );

	if ( error ) {
		return (
			<div className="scrm-ee__error">
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
				<Button variant="secondary" href={ boot.back }>
					{ __( 'Back to the CRM', 'stedica-crm' ) }
				</Button>
			</div>
		);
	}
	if ( ! record ) {
		return <Spinner />;
	}
	// Saving returns the record with its new version; the editor keeps its own state.
	return <Workspace boot={ boot } record={ record } onSaved={ ( next ) => setRecord( ( current ) => ( { ...current, version: next.version, status: next.status } ) ) } />;
}
