/* SPDX-License-Identifier: GPL-2.0-or-later */

const RESUME = 'hypertyr_resume';
const STORE = 'hypertyr-wizard-batch';

const batch = new Set();

const store = ( write ) => {
	try {
		return write( window.sessionStorage );
	} catch ( error ) {
		return null;
	}
};

const save = () =>
	store( ( storage ) =>
		storage.setItem( STORE, JSON.stringify( [ ...batch ] ) )
	);

// Because a reload continues the batch, while a new visit starts an empty one.
export const restoreBatch = ( navigation ) => {
	batch.clear();
	if ( navigation !== 'reload' ) {
		save();
		return;
	}
	const kept = store( ( storage ) => storage.getItem( STORE ) );
	try {
		JSON.parse( kept ?? '[]' ).forEach( ( id ) =>
			batch.add( Number( id ) )
		);
	} catch ( error ) {
		save();
	}
};

export const resumes = () =>
	new URLSearchParams( window.location.search ).has( RESUME );

export const addToBatch = ( id ) => {
	batch.add( Number( id ) );
	save();
};

export const clearBatch = () => {
	batch.clear();
	save();
};

export const scoped = ( path ) =>
	resumes()
		? path
		: `${ path }?only=${ encodeURIComponent( [ ...batch ].join( ',' ) ) }`;

restoreBatch(
	window.performance?.getEntriesByType?.( 'navigation' )[ 0 ]?.type
);
