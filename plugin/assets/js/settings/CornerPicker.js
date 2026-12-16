/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

const CORNERS = [
	{ value: 'top-right', label: __( 'Top right', 'hypertyr' ) },
	{ value: 'top-left', label: __( 'Top left', 'hypertyr' ) },
	{ value: 'bottom-right', label: __( 'Bottom right', 'hypertyr' ) },
	{ value: 'bottom-left', label: __( 'Bottom left', 'hypertyr' ) },
];

export default function CornerPicker( { value, onChange } ) {
	return (
		<fieldset className="hypertyr-corner">
			<legend className="hypertyr-field-label">
				{ __( 'Corner', 'hypertyr' ) }
			</legend>
			<div className="hypertyr-corner__grid">
				{ CORNERS.map( ( corner ) => (
					<label
						key={ corner.value }
						htmlFor={ `hypertyr-corner-${ corner.value }` }
						className={ `hypertyr-corner__option is-${ corner.value }` }
					>
						<input
							type="radio"
							id={ `hypertyr-corner-${ corner.value }` }
							name="hypertyr-corner"
							value={ corner.value }
							checked={ value === corner.value }
							onChange={ () => onChange( corner.value ) }
						/>
						<span
							className="hypertyr-corner__mark"
							aria-hidden="true"
						/>
						<span className="hypertyr-corner__text">
							{ corner.label }
						</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}
