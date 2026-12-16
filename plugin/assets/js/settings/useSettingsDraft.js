/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { saveSettings } from '../lib/api';
import { boot, subscribe, updateBoot } from '../lib/boot';
import { SAVE } from './SaveBar';

const pick = ( settings, keys ) =>
	Object.fromEntries( keys.map( ( key ) => [ key, settings[ key ] ] ) );

export default function useSettingsDraft( keys ) {
	if ( ! Array.isArray( keys ) ) {
		throw new TypeError( 'useSettingsDraft needs the keys of its card.' );
	}
	const [ settings, setSettings ] = useState( boot().settings );
	const [ status, setStatus ] = useState( SAVE.idle );
	const statusRef = useRef( status );
	statusRef.current = status;

	useEffect( () => {
		if ( typeof subscribe !== 'function' ) {
			return undefined;
		}
		return subscribe( ( next ) => {
			if ( ! next?.settings ) {
				return;
			}
			// Skip dirty cards because shared saves must not overwrite local edits.
			if (
				statusRef.current === SAVE.dirty ||
				statusRef.current === SAVE.saving
			) {
				return;
			}
			setSettings( next.settings );
		} );
	}, [] );

	const change = ( key ) => ( value ) => {
		setSettings( ( current ) => ( { ...current, [ key ]: value } ) );
		setStatus( SAVE.dirty );
	};

	const reset = () => {
		setSettings( boot().settings );
		setStatus( SAVE.idle );
	};

	const save = async ( extra = {} ) => {
		setStatus( SAVE.saving );
		try {
			const response = await saveSettings( {
				...pick( settings, keys ),
				...extra,
			} );
			updateBoot( { settings: response.settings } );
			setSettings( response.settings );
			setStatus( SAVE.saved );
		} catch {
			setStatus( SAVE.error );
		}
	};

	return { settings, status, change, save, reset };
}
