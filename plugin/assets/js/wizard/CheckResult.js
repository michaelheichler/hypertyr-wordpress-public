/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';
import {
	verifiedPillMislabelText,
	causeText,
	certaintyName,
	inconclusiveCreditText,
	isDiffuseTier,
	conflicts,
	kindOf,
	tierName,
	VERIFIED_PILL,
} from '../lib/labels';
import UnisonoPassport from '../components/UnisonoPassport';

const replacedLabel = ( image ) =>
	image.label &&
	image.choices.includes( VERIFIED_PILL ) &&
	conflicts( image.label, image.result.verdict )
		? kindOf( image.label )?.title
		: null;

function Certainty( { certainty } ) {
	const name = certaintyName( certainty );
	if ( ! name ) {
		return null;
	}
	return (
		<span className="hypertyr-wizard-image__certainty">
			{ sprintf(
				/* translators:because word order varies, %s holds High or Medium */
				__( 'Signal strength %s', 'hypertyr' ),
				name
			) }
		</span>
	);
}

export default function CheckResult( { image } ) {
	if ( image.check === 'failed' ) {
		return (
			<p className="hypertyr-wizard-image__state">
				{ __(
					'The Check did not finish. The image gets a Chosen Label.',
					'hypertyr'
				) }
			</p>
		);
	}
	if ( ! image.result ) {
		return null;
	}
	const { tier, verdict, certainty, cause } = image.result;
	const diffuse = isDiffuseTier( tier );
	const causeLine = diffuse ? causeText( cause ) : null;
	const replaced = replacedLabel( image );
	const mislabel = image.choices.includes( VERIFIED_PILL )
		? verifiedPillMislabelText(
				image.label,
				verdict,
				image.mislabels_by_kind,
				image.source_kind
		  )
		: null;
	// Because the Verified pill on the card already names its Result.
	const named = image.choices.includes( VERIFIED_PILL );
	return (
		<div className="hypertyr-wizard-image__result">
			<p className="hypertyr-wizard-image__verdict">
				{ ! named && (
					<span
						className={ `hypertyr-verdict hypertyr-verdict--${ tier }` }
					>
						{ tierName( tier ) }
					</span>
				) }
				<Certainty certainty={ certainty } />
			</p>
			{ causeLine && (
				<p className="hypertyr-wizard-image__state">{ causeLine }</p>
			) }
			{ diffuse && (
				<p className="hypertyr-wizard-image__state">
					{ inconclusiveCreditText() }
				</p>
			) }
			{ tier === 'leaning_synthetic' && (
				<p className="hypertyr-wizard-image__state">
					{ __(
						'The image shows moderate synthetic traces, which does not confirm AI editing on its own.',
						'hypertyr'
					) }
				</p>
			) }
			{ replaced && (
				<p className="hypertyr-wizard-image__state">
					{ sprintf(
						/* translators:because word order varies, %s holds the Label name */
						__(
							'The Verified pill replaces the %s Label.',
							'hypertyr'
						),
						replaced
					) }
				</p>
			) }
			{ mislabel && (
				<p className="hypertyr-wizard-image__state">{ mislabel }</p>
			) }
			<UnisonoPassport result={ image.result } compact />
		</div>
	);
}
