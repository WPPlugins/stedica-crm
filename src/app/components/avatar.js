/**
 * Initials in a coloured circle. Contacts never load Gravatar: that would send every
 * contact's email hash to a third party just to draw a list. Companies may show the logo
 * their own website publishes, when the site owner turned logos on.
 */
import { useState } from '@wordpress/element';

const PALETTE = [ '#121330', '#3858e9', '#007017', '#b32d2e', '#8a4fff', '#00758f', '#9a6700' ];

/**
 * Up to two initials from a name or email.
 *
 * @param {string} name Name.
 * @return {string} Initials.
 */
export function initials( name ) {
	const words = String( name || '?' )
		.replace( /@.*$/, '' )
		.split( /[\s._-]+/ )
		.filter( Boolean );
	return (
		( words[ 0 ]?.[ 0 ] || '?' ) + ( words.length > 1 ? words[ words.length - 1 ][ 0 ] : '' )
	).toUpperCase();
}

/**
 * A company's logo, or initials when there is none or it fails to load.
 *
 * @param {Object} props
 * @param {string} props.name Name.
 * @param {number} props.size Size in pixels.
 * @param {string} props.src  Logo address.
 */
export default function Avatar( { name, size = 32, src = null } ) {
	const [ failed, setFailed ] = useState( false );
	if ( src && ! failed ) {
		return <img className="scrm-avatar scrm-avatar--logo" src={ src } alt="" width={ size } height={ size } loading="lazy" onError={ () => setFailed( true ) } />;
	}
	const text = initials( name );
	let hash = 0;
	for ( const char of String( name || '' ) ) {
		hash = ( hash * 31 + char.charCodeAt( 0 ) ) % PALETTE.length;
	}
	return (
		<span
			className="scrm-avatar"
			aria-hidden="true"
			style={ {
				width: size,
				height: size,
				fontSize: Math.round( size * 0.4 ),
				background: PALETTE[ hash ],
			} }
		>
			{ text }
		</span>
	);
}
