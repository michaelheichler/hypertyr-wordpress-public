/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody, CheckboxControl } from '@wordpress/components';
import { boot } from '../lib/boot';
import PopoverPreview from './PopoverPreview';
import SaveBar from './SaveBar';
import useSettingsDraft from './useSettingsDraft';

export const ITEMS = [
	{ value: 'origin', label: __( 'C2PA and origin lines', 'hypertyr' ) },
	{ value: 'date', label: __( 'Date of the Label', 'hypertyr' ) },
	{ value: 'verdict', label: __( 'Result', 'hypertyr' ) },
	{ value: 'signal', label: __( 'Signal strength', 'hypertyr' ) },
	{ value: 'tested_at', label: __( 'Date of the Check', 'hypertyr' ) },
	{ value: 'qr', label: __( 'QR code', 'hypertyr' ) },
	{
		value: 'certificate',
		label: __( 'Certificate number and link', 'hypertyr' ),
	},
];

function ItemSwitches( { allowed, shown, onChange } ) {
	return (
		<fieldset className="hypertyr-popover-items">
			<legend className="hypertyr-field-label">
				{ __( 'Show in the popover', 'hypertyr' ) }
			</legend>
			{ ITEMS.filter( ( item ) => allowed.includes( item.value ) ).map(
				( item ) => (
					<CheckboxControl
						key={ item.value }
						label={ item.label }
						checked={ shown.includes( item.value ) }
						onChange={ ( on ) =>
							onChange(
								on
									? [ ...shown, item.value ]
									: shown.filter( ( v ) => v !== item.value )
							)
						}
						__nextHasNoMarginBottom
					/>
				)
			) }
			<p className="hypertyr-help">
				{ __(
					'The hypertyr mark and the line that names who made each statement always stay visible.',
					'hypertyr'
				) }
			</p>
		</fieldset>
	);
}

export default function PopoverCard() {
	const { settings, status, change, save, reset } = useSettingsDraft( [
		'popover_items',
	] );
	const capabilities = boot().capabilities ?? {};
	const allowed = capabilities.popover ?? [];
	return (
		<Card className="hypertyr-card hypertyr-defaults">
			<CardBody>
				<h2 className="hypertyr-card__title">
					{ __( 'Popover', 'hypertyr' ) }
				</h2>
				<div className="hypertyr-defaults__grid">
					<div className="hypertyr-defaults__controls">
						<ItemSwitches
							allowed={ allowed }
							shown={ settings.popover_items }
							onChange={ change( 'popover_items' ) }
						/>
					</div>
					<PopoverPreview settings={ settings } allowed={ allowed } />
				</div>
				<SaveBar
					status={ status }
					onSave={ save }
					onDiscard={ reset }
					label={ __( 'Save popover', 'hypertyr' ) }
					errorTitle={ __( 'Could not save Popover', 'hypertyr' ) }
					savedText={ __(
						'The popover is saved, and visitors see the new version.',
						'hypertyr'
					) }
				/>
			</CardBody>
		</Card>
	);
}
