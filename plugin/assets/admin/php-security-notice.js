/* SPDX-License-Identifier: GPL-2.0-or-later */
( () => {
	const notice = document.querySelector( '.hypertyr-php-notice' );
	if ( ! notice || ! window.ajaxurl || ! window.fetch ) {
		return;
	}
	notice.addEventListener( 'click', ( event ) => {
		if ( ! event.target.closest( '.notice-dismiss' ) ) {
			return;
		}
		const body = new FormData();
		body.append( 'action', notice.dataset.hypertyrPhpAction );
		body.append( 'nonce', notice.dataset.hypertyrPhpNonce );
		window
			.fetch( window.ajaxurl, {
				method: 'POST',
				credentials: 'same-origin',
				body,
			} )
			.catch( () => {} );
	} );
} )();
