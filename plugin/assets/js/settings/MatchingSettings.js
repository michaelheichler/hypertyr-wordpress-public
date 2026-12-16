/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Button } from '@wordpress/components';
import { useLayoutEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { boot } from '../lib/boot';
import FingerprintBatch from './FingerprintBatch';
import SaveBar, { SAVE } from './SaveBar';
import Switch from './Switch';
import { DEFAULT_BATCH_LIMIT } from './useFingerprintBatch';
import useSettingsDraft from './useSettingsDraft';

import './MatchingSettings.scss';

const BATCH = 'matching_batch_limit';
const MONTHLY = 'matching_monthly_limit';
const AUTO = 'matching_auto_fingerprint';
const limits = {
	[ BATCH ]: {
		label: __( 'Maximum images per manual batch', 'hypertyr' ),
		min: 1,
		max: 100,
	},
	[ MONTHLY ]: {
		label: __(
			'Monthly quota units for automatic fingerprinting',
			'hypertyr'
		),
		min: 0,
		max: 100000,
	},
};

function validLimit( name, value ) {
	const { min, max } = limits[ name ];
	return Number.isInteger( value ) && value >= min && value <= max;
}

function LimitField( { name, value, onChange } ) {
	const { label, min, max } = limits[ name ];
	const invalid = ! validLimit( name, value );
	const id = `hypertyr-${ name }`;
	return (
		<p className="hypertyr-matching-limit">
			<label htmlFor={ id }>{ label }</label>
			<input
				id={ id }
				name={ name }
				type="number"
				min={ min }
				max={ max }
				step="1"
				required
				value={ value }
				aria-invalid={ invalid }
				aria-describedby={ invalid ? id + '-error' : undefined }
				onChange={ ( { target } ) =>
					onChange( target.value === '' ? '' : target.valueAsNumber )
				}
			/>
			{ invalid && (
				<span role="alert" id={ id + '-error' }>
					{ sprintf(
						/* translators: %1$d and %2$d are the minimum and maximum because each limit has a different range. */
						__(
							'Enter a whole number from %1$d to %2$d.',
							'hypertyr'
						),
						min,
						max
					) }
				</span>
			) }
		</p>
	);
}

function MatchingSaveBar( { status, valid, save, reset } ) {
	const [ failed, setFailed ] = useState( false );
	useLayoutEffect( () => {
		if ( status !== SAVE.dirty ) {
			setFailed( status === SAVE.error );
		}
	}, [ status ] );
	if ( status === SAVE.error || ( failed && status === SAVE.dirty ) ) {
		return (
			<div className="hypertyr-savebar">
				<Button
					variant="primary"
					disabled={ ! valid }
					data-hypertyr-track="settings.save"
					onClick={ save }
				>
					{ __( 'Retry save', 'hypertyr' ) }
				</Button>
				<Button variant="secondary" onClick={ reset }>
					{ __( 'Discard changes', 'hypertyr' ) }
				</Button>
				<p role="alert">
					{ __( 'Could not save settings', 'hypertyr' ) }
				</p>
			</div>
		);
	}
	return (
		<SaveBar
			status={ valid ? status : SAVE.idle }
			onSave={ save }
			label={ __( 'Save matching settings', 'hypertyr' ) }
			savedText={ __( 'Matching settings saved.', 'hypertyr' ) }
		/>
	);
}

export default function MatchingSettings() {
	const {
		settings = {},
		status,
		change,
		save,
		reset,
	} = useSettingsDraft( [ BATCH, MONTHLY, AUTO ] );
	const batch = settings[ BATCH ] ?? DEFAULT_BATCH_LIMIT;
	const monthly = settings[ MONTHLY ] ?? 0;
	const valid = validLimit( BATCH, batch ) && validLimit( MONTHLY, monthly );
	const automatic = monthly !== 0 && settings[ AUTO ] === true;
	const changeMonthly = ( value ) => {
		change( MONTHLY )( value );
		if ( monthly === 0 || value === 0 ) {
			change( AUTO )( false );
		}
	};
	const saveLimits = () =>
		save( { [ BATCH ]: batch, [ MONTHLY ]: monthly, [ AUTO ]: automatic } );
	return (
		<FingerprintBatch batchLimit={ boot().settings?.[ BATCH ] }>
			<fieldset disabled={ status === SAVE.saving }>
				<legend>{ __( 'Matching limits', 'hypertyr' ) }</legend>
				<LimitField
					name={ BATCH }
					value={ batch }
					onChange={ change( BATCH ) }
				/>
				<LimitField
					name={ MONTHLY }
					value={ monthly }
					onChange={ changeMonthly }
				/>
				<Switch
					id="hypertyr-auto-fingerprint"
					label={ __(
						'I agree to send new uploads to hypertyr for automatic image matching.',
						'hypertyr'
					) }
					help={ __(
						'Set the monthly limit to zero to turn off automatic matching.',
						'hypertyr'
					) }
					checked={ automatic }
					disabled={
						! validLimit( MONTHLY, monthly ) || monthly === 0
					}
					onChange={ change( AUTO ) }
				/>
			</fieldset>
			<MatchingSaveBar
				status={ status }
				valid={ valid }
				save={ saveLimits }
				reset={ reset }
			/>
		</FingerprintBatch>
	);
}
