/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import { boot } from '../lib/boot';
import { checkCost } from '../lib/quotaText';
import SaveBar from './SaveBar';
import Switch from './Switch';
import useSettingsDraft from './useSettingsDraft';

const ROLES = [
	{
		value: 'administrators',
		label: __( 'Administrators', 'hypertyr' ),
	},
	{
		value: 'editors',
		label: __( 'Editors and above (default)', 'hypertyr' ),
	},
	{
		value: 'uploaders',
		label: __( 'Everyone who uploads', 'hypertyr' ),
	},
];

function RoleChoice( { value, onChange } ) {
	return (
		<fieldset className="hypertyr-roles">
			<legend className="hypertyr-field-label">
				{ __( 'Who may run Checks', 'hypertyr' ) }
			</legend>
			<div className="hypertyr-roles__grid">
				{ ROLES.map( ( role ) => (
					<div key={ role.value } className="hypertyr-roles__option">
						<input
							type="radio"
							id={ `hypertyr-role-${ role.value }` }
							name="hypertyr-test-role"
							value={ role.value }
							checked={ value === role.value }
							aria-labelledby={ `hypertyr-role-${ role.value }-name` }
							onChange={ () => onChange( role.value ) }
						/>
						<label
							htmlFor={ `hypertyr-role-${ role.value }` }
							className="hypertyr-roles__tile"
						>
							<span
								id={ `hypertyr-role-${ role.value }-name` }
								className="hypertyr-roles__name"
							>
								{ role.label }
							</span>
						</label>
					</div>
				) ) }
			</div>
		</fieldset>
	);
}

export default function TestsCard() {
	const capabilities = boot().capabilities ?? {};
	const { settings, status, change, save, reset } = useSettingsDraft( [
		'test_role',
		...( capabilities.auto_test ? [ 'auto_test' ] : [] ),
	] );
	return (
		<Card className="hypertyr-card hypertyr-tests">
			<CardBody>
				<h2 className="hypertyr-card__title">
					{ __( 'Permissions', 'hypertyr' ) }
				</h2>
				<p className="hypertyr-muted hypertyr-tests__lede">
					{ checkCost() }{ ' ' }
					{ __(
						'Everyone on this site shares the balance.',
						'hypertyr'
					) }
				</p>
				<div className="hypertyr-tests__controls">
					<RoleChoice
						value={ settings.test_role }
						onChange={ change( 'test_role' ) }
					/>
					{ capabilities.auto_test && (
						<div className="hypertyr-tests__wizard-row">
							<span className="hypertyr-wizard-tag">
								{ __( 'Shown in Upload Wizard', 'hypertyr' ) }
							</span>
							<Switch
								id="hypertyr-auto-test"
								label={ __(
									'Preselect “Verification with DETECT by hypertyr” for new images',
									'hypertyr'
								) }
								help={ __(
									'The Choose Labels step then preselects the Check for each new image, as far as the Quota reaches. Whoever uploads can still pick a Label instead.',
									'hypertyr'
								) }
								checked={ settings.auto_test }
								onChange={ change( 'auto_test' ) }
							/>
						</div>
					) }
				</div>
				<SaveBar
					status={ status }
					onSave={ save }
					onDiscard={ reset }
					label={ __( 'Save permissions', 'hypertyr' ) }
					errorTitle={ __(
						'Could not save Permissions',
						'hypertyr'
					) }
					savedText={ __(
						'The settings are saved, and the next upload follows them.',
						'hypertyr'
					) }
				/>
			</CardBody>
		</Card>
	);
}
