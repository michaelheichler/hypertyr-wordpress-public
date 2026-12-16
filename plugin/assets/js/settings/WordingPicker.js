/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import BadgeSvgPreview from '../components/BadgeSvgPreview';
import { checkedTitle, KINDS, LABEL_WORDS, RESULT_WORDS } from '../lib/labels';

const WORDINGS = [
	{ value: LABEL_WORDS, label: __( 'Label words', 'hypertyr' ) },
	{ value: RESULT_WORDS, label: __( 'Result words', 'hypertyr' ) },
];

const TONE_FOR = {
	ai_generated: 'synthetic',
	ai_modified: 'leaning_synthetic',
	human_generated: 'authentic',
};

function Badges( { wording } ) {
	return (
		<span className="hypertyr-wording__pills">
			{ KINDS.map( ( kind ) => {
				const tone = TONE_FOR[ kind.value ] ?? 'authentic';
				const title = checkedTitle( kind.value, wording );
				return (
					<span
						key={ kind.value }
						className={ `hypertyr-wording__item is-${ tone }` }
					>
						<span
							className="hypertyr-wording__medal"
							aria-hidden="true"
						>
							<BadgeSvgPreview
								kind={ kind.value }
								tone={ tone }
								variant="black"
								compact
							/>
						</span>
						<span className="hypertyr-wording__label">
							{ title }
						</span>
					</span>
				);
			} ) }
		</span>
	);
}

export default function WordingPicker( { value, onChange } ) {
	return (
		<fieldset className="hypertyr-wording">
			<legend className="hypertyr-field-label">
				{ __( 'Wording for checked badges', 'hypertyr' ) }
			</legend>
			<div className="hypertyr-wording__options">
				{ WORDINGS.map( ( wording ) => (
					<label
						key={ wording.value }
						htmlFor={ `hypertyr-wording-${ wording.value }` }
						className="hypertyr-wording__option"
					>
						<input
							type="radio"
							id={ `hypertyr-wording-${ wording.value }` }
							name="hypertyr-wording"
							value={ wording.value }
							checked={ value === wording.value }
							onChange={ () => onChange( wording.value ) }
						/>
						<span className="hypertyr-wording__tile">
							<span className="hypertyr-wording__name">
								{ wording.label }
							</span>
							<Badges wording={ wording.value } />
						</span>
					</label>
				) ) }
			</div>
			<p className="hypertyr-help">
				{ __(
					'A changed choice applies to Labels set afterwards.',
					'hypertyr'
				) }
			</p>
		</fieldset>
	);
}
