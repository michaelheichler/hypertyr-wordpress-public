/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

const DECLARANT_ROLES = [
	{
		value: 'creator',
		label: __( 'Creator', 'hypertyr' ),
	},
	{
		value: 'publisher',
		label: __( 'Publisher', 'hypertyr' ),
	},
];

export const declarantRole = ( settings ) =>
	settings.declarant_role === 'publisher' ? 'publisher' : 'creator';

function RoleTile( { option, role, disabled, onPick } ) {
	const id = `hypertyr-declarant-role-${ option.value }`;
	return (
		<div className="hypertyr-roles__option">
			<input
				type="radio"
				id={ id }
				name="hypertyr-declarant-role"
				value={ option.value }
				checked={ role === option.value }
				disabled={ disabled }
				onChange={ () => onPick( option.value ) }
			/>
			<label htmlFor={ id } className="hypertyr-roles__tile">
				<span className="hypertyr-roles__name">{ option.label }</span>
			</label>
		</div>
	);
}

export default function RolePicker( { role, disabled, onPick } ) {
	return (
		<fieldset
			className="hypertyr-roles hypertyr-roles--pair hypertyr-declaration__roles"
			disabled={ disabled }
		>
			<legend className="hypertyr-field-label">
				{ __( 'Declarant role', 'hypertyr' ) }
			</legend>
			<div className="hypertyr-roles__grid">
				{ DECLARANT_ROLES.map( ( option ) => (
					<RoleTile
						key={ option.value }
						option={ option }
						role={ role }
						disabled={ disabled }
						onPick={ onPick }
					/>
				) ) }
			</div>
		</fieldset>
	);
}
