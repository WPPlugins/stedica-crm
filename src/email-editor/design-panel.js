/**
 * The email's design: logo, colours, font and width. The server applies it when it renders
 * the email (Renderer::design checks every value).
 */
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import { Button, ColorIndicator, ColorPalette, Dropdown, PanelBody, RangeControl, SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export const DEFAULT_DESIGN = {
	background: '#f2f4f7',
	content: '#ffffff',
	text: '#1e1e1e',
	link: '#1d4ed8',
	button: '#1d4ed8',
	button_text: '#ffffff',
	font: 'system',
	width: 600,
	logo: '',
	logo_width: 160,
};

/** The fonts' CSS stacks, as Renderer::FONTS has them. */
export const FONT_STACKS = {
	system: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif',
	arial: 'Arial, Helvetica, sans-serif',
	helvetica: '"Helvetica Neue", Helvetica, Arial, sans-serif',
	georgia: 'Georgia, "Times New Roman", Times, serif',
	verdana: 'Verdana, Geneva, sans-serif',
	trebuchet: '"Trebuchet MS", Tahoma, sans-serif',
};

/**
 * One colour as a row that opens its palette, like the colour settings in WordPress's own
 * block sidebar.
 *
 * @param {Object}   props
 * @param {string}   props.label    Name of the colour.
 * @param {string}   props.value    Hex colour.
 * @param {Function} props.onChange Receives the new colour.
 * @param {Array}    props.colors   Palette.
 */
function Color( { label, value, onChange, colors } ) {
	return (
		<Dropdown
			className="scrm-ee__color"
			popoverProps={ { placement: 'left-start', offset: 36, shift: true } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button className="scrm-ee__color-toggle" onClick={ onToggle } aria-expanded={ isOpen } __next40pxDefaultSize>
					<ColorIndicator colorValue={ value } />
					<span>{ label }</span>
					<span className="scrm-ee__color-value">{ value.toUpperCase() }</span>
				</Button>
			) }
			renderContent={ () => (
				<div className="scrm-ee__color-picker">
					<ColorPalette colors={ colors } value={ value } onChange={ ( color ) => onChange( color || value ) } clearable={ false } enableAlpha={ false } />
				</div>
			) }
		/>
	);
}

export default function DesignPanel( { design, onChange, colors } ) {
	const set = ( key ) => ( value ) => onChange( { ...design, [ key ]: value } );
	const palette = [ ...colors, { name: __( 'Light gray', 'stedica-crm' ), slug: 'light-gray', color: '#f2f4f7' } ];
	return (
		<>
			<PanelBody title={ __( 'Logo', 'stedica-crm' ) }>
				{ design.logo && <img className="scrm-ee__logo" src={ design.logo } alt="" style={ { width: Math.min( 240, design.logo_width ) } } /> }
				<MediaUploadCheck>
					<MediaUpload
						allowedTypes={ [ 'image' ] }
						onSelect={ ( media ) => onChange( { ...design, logo: media.url } ) }
						render={ ( { open } ) => (
							<Button variant="secondary" onClick={ open } __next40pxDefaultSize>
								{ design.logo ? __( 'Replace logo', 'stedica-crm' ) : __( 'Choose a logo', 'stedica-crm' ) }
							</Button>
						) }
					/>
				</MediaUploadCheck>
				{ design.logo && (
					<>
						<Button variant="tertiary" isDestructive onClick={ () => onChange( { ...design, logo: '' } ) }>
							{ __( 'Remove logo', 'stedica-crm' ) }
						</Button>
						<RangeControl label={ __( 'Logo width (pixels)', 'stedica-crm' ) } value={ design.logo_width } onChange={ set( 'logo_width' ) } min={ 40 } max={ 400 } __next40pxDefaultSize __nextHasNoMarginBottom />
					</>
				) }
			</PanelBody>
			<PanelBody title={ __( 'Colours', 'stedica-crm' ) } initialOpen={ false }>
				<div className="scrm-ee__colors">
					<Color label={ __( 'Background', 'stedica-crm' ) } value={ design.background } onChange={ set( 'background' ) } colors={ palette } />
					<Color label={ __( 'Email body', 'stedica-crm' ) } value={ design.content } onChange={ set( 'content' ) } colors={ palette } />
					<Color label={ __( 'Text', 'stedica-crm' ) } value={ design.text } onChange={ set( 'text' ) } colors={ palette } />
					<Color label={ __( 'Links', 'stedica-crm' ) } value={ design.link } onChange={ set( 'link' ) } colors={ palette } />
					<Color label={ __( 'Buttons', 'stedica-crm' ) } value={ design.button } onChange={ set( 'button' ) } colors={ palette } />
					<Color label={ __( 'Button text', 'stedica-crm' ) } value={ design.button_text } onChange={ set( 'button_text' ) } colors={ palette } />
				</div>
			</PanelBody>
			<PanelBody title={ __( 'Font and width', 'stedica-crm' ) } initialOpen={ false }>
				<SelectControl
					label={ __( 'Font', 'stedica-crm' ) }
					help={ __( 'Fonts every mail app has.', 'stedica-crm' ) }
					value={ design.font }
					options={ [
						{ value: 'system', label: __( 'System font', 'stedica-crm' ) },
						{ value: 'arial', label: 'Arial' },
						{ value: 'helvetica', label: 'Helvetica' },
						{ value: 'georgia', label: 'Georgia' },
						{ value: 'verdana', label: 'Verdana' },
						{ value: 'trebuchet', label: 'Trebuchet MS' },
					] }
					onChange={ set( 'font' ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<RangeControl label={ __( 'Email width (pixels)', 'stedica-crm' ) } help={ __( '600 suits most mail apps. On phones the email always fits the screen.', 'stedica-crm' ) } value={ design.width } onChange={ set( 'width' ) } min={ 480 } max={ 720 } step={ 10 } __next40pxDefaultSize __nextHasNoMarginBottom />
			</PanelBody>
		</>
	);
}
