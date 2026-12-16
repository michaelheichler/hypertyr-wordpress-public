/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { STEP } from './step';

const ORDER = [ STEP.select, STEP.upload, STEP.decide, STEP.done ];

const titles = () => ( {
	[ STEP.select ]: __( 'Select', 'hypertyr' ),
	[ STEP.upload ]: __( 'Upload', 'hypertyr' ),
	[ STEP.decide ]: __( 'Choose Labels', 'hypertyr' ),
	[ STEP.done ]: __( 'Done', 'hypertyr' ),
} );

const stateOf = ( step, current, skipped ) => {
	if ( step === current ) {
		return 'is-current';
	}
	if ( skipped.includes( step ) ) {
		return 'is-skipped';
	}
	return ORDER.indexOf( step ) < ORDER.indexOf( current )
		? 'is-complete'
		: 'is-upcoming';
};

export default function Stepper( { current, skipped = [] } ) {
	const names = titles();
	return (
		<ol
			className="hypertyr-stepper"
			aria-label={ __( 'Wizard steps', 'hypertyr' ) }
		>
			{ ORDER.map( ( step, index ) => {
				const state = stateOf( step, current, skipped );
				return (
					<li
						key={ step }
						className={ `hypertyr-stepper__step ${ state }` }
						aria-current={
							state === 'is-current' ? 'step' : undefined
						}
					>
						<span
							className="hypertyr-stepper__mark"
							aria-hidden="true"
						>
							{ index + 1 }
						</span>
						<span className="hypertyr-stepper__name">
							{ names[ step ] }
						</span>
						{ state === 'is-skipped' && (
							<span className="hypertyr-stepper__note">
								{ __( 'skipped', 'hypertyr' ) }
							</span>
						) }
						{ state === 'is-complete' && (
							<span className="screen-reader-text">
								{ __( 'complete', 'hypertyr' ) }
							</span>
						) }
					</li>
				);
			} ) }
		</ol>
	);
}
