/* SPDX-License-Identifier: GPL-2.0-or-later */
const fetched = ( ids ) =>
	Promise.all(
		ids.map( ( id ) => {
			const model = window.wp.media.attachment( id );
			return Promise.resolve( model.fetch() ).then( () => model );
		} )
	);

export const addToLibrary = async ( frame, ids ) => {
	const library = frame?.state()?.get( 'library' );
	if ( ! library || ! ids.length ) {
		return [];
	}
	const models = ( await fetched( ids ) ).filter( ( model ) =>
		library.validator( model )
	);
	models.forEach( ( model ) => library.validate( model ) );
	return models;
};

export const selectInFrame = async ( frame, ids ) => {
	const selection = frame.state()?.get( 'selection' );
	const models = await addToLibrary( frame, ids );
	if ( ! selection || ! models.length ) {
		return;
	}
	selection.add( selection.multiple ? models : models.slice( -1 ) );
	frame.trigger( 'library:selection:add' );
};
