/**
 * The email editor: WordPress's block editor on its own wp-admin page, limited to the blocks
 * that work in email. The page prints `window.stedicaCRMEmailEditor` with what to open.
 */
import { registerCoreBlocks } from '@wordpress/block-library';
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import '@wordpress/format-library';
import { addFilter } from '@wordpress/hooks';
import { MediaUpload } from '@wordpress/media-utils';

import { registerCartBlock } from './cart-block';
import Editor from './editor';
import { registerMergeTags } from './merge-tags';
import './style.scss';

// The image block's "Media Library" button opens WordPress's media library.
addFilter( 'editor.MediaUpload', 'stedica-crm/email-editor/media-upload', () => MediaUpload );

domReady( () => {
	const root = document.getElementById( 'stedica-crm-email-editor' );
	const boot = window.stedicaCRMEmailEditor;
	if ( ! root || ! boot ) {
		return;
	}
	registerCoreBlocks();
	registerCartBlock( boot.currency );
	registerMergeTags();
	createRoot( root ).render( <Editor boot={ boot } /> );
} );
