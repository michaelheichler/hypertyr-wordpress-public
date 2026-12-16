/* SPDX-License-Identifier: GPL-2.0-or-later */
export const FIRST_DELAY = 5000;
export const LONGEST_DELAY = 60000;

const COUNTS = [ 'active', 'images', 'running', 'open' ];

const sameCounts = ( before, after ) =>
	COUNTS.every( ( key ) => before[ key ] === after[ key ] );

const longer = ( delay ) => Math.min( delay * 2, LONGEST_DELAY );

export function pollPin( initial, read, onRead ) {
	let last = initial;
	let delay = FIRST_DELAY;
	let timer = 0;
	let stopped = false;

	function wait() {
		if ( ! stopped ) {
			timer = window.setTimeout( poll, delay );
		}
	}

	function resume() {
		if ( ! document.hidden ) {
			document.removeEventListener( 'visibilitychange', resume );
			poll();
		}
	}

	function poll() {
		if ( document.hidden ) {
			document.addEventListener( 'visibilitychange', resume );
			return;
		}
		read().then(
			( next ) => {
				if ( stopped ) {
					return;
				}
				delay = sameCounts( last, next )
					? longer( delay )
					: FIRST_DELAY;
				last = next;
				onRead( next );
				if ( next.active ) {
					wait();
				}
			},
			() => {
				delay = longer( delay );
				wait();
			}
		);
	}

	wait();
	return () => {
		stopped = true;
		window.clearTimeout( timer );
		document.removeEventListener( 'visibilitychange', resume );
	};
}
