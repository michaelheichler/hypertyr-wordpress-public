/* SPDX-License-Identifier: GPL-2.0-or-later */

// Because a wizard mounts a render later than the drop that opened it.
const createTopic = ( keepBacklog ) => {
	const listeners = new Set();
	const backlog = [];
	return {
		emit( payload ) {
			if ( listeners.size ) {
				listeners.forEach( ( listener ) => listener( payload ) );
			} else if ( keepBacklog ) {
				backlog.push( payload );
			}
		},
		listen( listener ) {
			listeners.add( listener );
			backlog.splice( 0 ).forEach( ( payload ) => listener( payload ) );
			return () => listeners.delete( listener );
		},
	};
};

const inboxes = new WeakMap();

// Because a closed media frame stays mounted, files go to one frame only.
export const inboxOf = ( owner ) => {
	if ( ! inboxes.has( owner ) ) {
		inboxes.set( owner, createTopic( true ) );
	}
	return inboxes.get( owner );
};

export const DIALOG = {};

const dialog = createTopic( true );
export const requestDialog = ( frame ) => dialog.emit( frame );
export const onDialogRequest = ( listener ) => dialog.listen( listener );

const arrival = createTopic( false );
export const announceArrival = () => arrival.emit();
export const onArrival = ( listener ) => arrival.listen( listener );
