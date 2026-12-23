/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { boot } from '../lib/boot';
import { CHECK } from '../lib/labels';
import { checkCost } from '../lib/quotaText';
import { LOCKED } from '../lib/services';
import PinMark from '../pin/PinMark';
import { CheckPictogram } from './pickerIcons';

const cardText = ( check ) => {
	if ( check.available ) {
		return checkCost();
	}
	if ( check.failed ) {
		return __(
			'This image keeps its failed Check. A new Check starts from the Media Library.',
			'hypertyr'
		);
	}
	return check.usedUp
		? __( 'The Quota for this month has no Checks left.', 'hypertyr' )
		: check.reason;
};

export default function CheckOption( {
	check,
	name,
	selected,
	disabled,
	onChange,
} ) {
	if (
		LOCKED.includes( check.service ) ||
		boot().capabilities?.tests !== true
	) {
		return null;
	}
	const id = `${ name }-${ CHECK }`;
	const classes = [
		'hypertyr-picker__option',
		'is-check',
		! check.available && 'is-unavailable',
		selected && 'is-selected',
	]
		.filter( Boolean )
		.join( ' ' );
	return (
		<label htmlFor={ id } className={ classes }>
			<input
				type="radio"
				id={ id }
				name={ name }
				value={ CHECK }
				checked={ selected }
				disabled={ disabled || ! check.available }
				aria-label={ __(
					'Verification with DETECT by hypertyr',
					'hypertyr'
				) }
				aria-describedby={ `${ id }-text` }
				onChange={ () => onChange?.( CHECK ) }
			/>
			<span className="hypertyr-picker__stage">
				<span className="hypertyr-check-card__brand">
					<PinMark className="hypertyr-check-card__mark" />
					<span className="hypertyr-check-card__name">
						{ __(
							'Verification with DETECT by hypertyr',
							'hypertyr'
						) }
					</span>
				</span>
				<span className="hypertyr-picker__check">
					<CheckPictogram />
				</span>
			</span>
			<span id={ `${ id }-text` } className="hypertyr-picker__text">
				{ cardText( check ) }
			</span>
		</label>
	);
}
