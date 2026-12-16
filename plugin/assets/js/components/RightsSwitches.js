/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { boot } from '../lib/boot';
import Switch from '../settings/Switch';
import ProductLockup, { PROTECT } from './ProductLockup';

const NOTE_LOGO_WIDTH = 140;

function ProtectNote() {
	const logo = (
		<ProductLockup
			word={ PROTECT }
			width={ NOTE_LOGO_WIDTH }
			className="hypertyr-protect-note__logo"
		/>
	);
	return (
		<p className="hypertyr-protect-note">
			{ createInterpolateElement(
				__(
					'When enabled, <logo/> signals that this image may not be used for AI training.',
					'hypertyr'
				),
				{ logo }
			) }
		</p>
	);
}

export default function RightsSwitches( {
	id,
	rights,
	onChange,
	disabled = false,
} ) {
	return (
		<div className="hypertyr-rights">
			<Switch
				id={ `hypertyr-rights-copyright-${ id }` }
				label={ __( 'Copyright notice', 'hypertyr' ) }
				checked={ !! rights.copyright }
				disabled={ disabled }
				onChange={ ( copyright ) => onChange( { copyright } ) }
			/>
			{ boot().capabilities?.protect === true && (
				<div className="hypertyr-rights__ai">
					<Switch
						id={ `hypertyr-rights-ai-${ id }` }
						label={ __( 'No AI training', 'hypertyr' ) }
						checked={ !! rights.ai_training_optout }
						disabled={ disabled }
						onChange={ ( optout ) =>
							onChange( { ai_training_optout: optout } )
						}
					/>
					<ProtectNote />
				</div>
			) }
		</div>
	);
}
