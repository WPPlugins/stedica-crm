/* Stedica CRM: the Print button on quote and invoice pages. */
document.addEventListener( 'click', function ( event ) {
	if ( event.target instanceof Element && event.target.closest( '[data-scrm-print]' ) ) {
		window.print();
	}
} );
