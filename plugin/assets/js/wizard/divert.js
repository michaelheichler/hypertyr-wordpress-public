/* SPDX-License-Identifier: GPL-2.0-or-later */
import { wizardActive } from './active';
import { DIALOG, inboxOf, requestDialog } from './channel';

const acceptsImages = ( library ) => {
	const types = []
		.concat( library?.props?.get( 'type' ) ?? [] )
		.filter( Boolean );
	return (
		! types.length ||
		types.some( ( type ) => String( type ).startsWith( 'image' ) )
	);
};

// Because a cropper places a cropped copy that would stay Unlabelled.
export const takesOverFrame = ( frame ) => {
	const library = frame.state?.()?.get( 'library' );
	return (
		wizardActive() &&
		!! library &&
		acceptsImages( library ) &&
		! frame.states?.get( 'cropper' )
	);
};

const isModalFrame = ( frame ) => typeof frame.uploadContent === 'function';

const route = ( frame, files ) => {
	if ( isModalFrame( frame ) ) {
		frame.content.mode( 'upload' );
		inboxOf( frame ).emit( files );
		return;
	}
	requestDialog( frame );
	inboxOf( DIALOG ).emit( files );
};

// Because plupload stops at the first handler that returns false.
export const divertTo = ( frame ) => ( uploader, files ) => {
	if ( ! takesOverFrame( frame ) ) {
		return undefined;
	}
	const natives = files
		.map( ( file ) => file.getNative?.() )
		.filter( Boolean );
	if ( ! natives.length ) {
		return undefined;
	}
	files.forEach( ( file ) => uploader.removeFile( file ) );
	route( frame, natives );
	return false;
};
