/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { fetchOverview } from '../lib/api';

export const REFRESH_MS = 10000;

export default function useOverview() {
	const [ overview, setOverview ] = useState( null );
	const [ error, setError ] = useState( '' );
	const request = useRef( 0 );
	const polling = ( overview?.counts?.running ?? 0 ) > 0;

	// Because an older poll may answer after a newer reload, only the latest request counts.
	const load = useCallback( async () => {
		const sequence = ++request.current;
		try {
			const next = await fetchOverview();
			if ( sequence === request.current ) {
				setOverview( next );
				setError( '' );
			}
		} catch ( failure ) {
			if ( sequence === request.current ) {
				setError( failure.message );
			}
		}
	}, [] );

	const invalidate = useCallback( () => {
		request.current++;
	}, [] );

	useEffect( () => {
		load();
		return invalidate;
	}, [ load, invalidate ] );

	useEffect( () => {
		if ( ! polling ) {
			return undefined;
		}
		const timer = window.setInterval( load, REFRESH_MS );
		return () => window.clearInterval( timer );
	}, [ polling, load ] );

	return { overview, error, reload: load };
}
