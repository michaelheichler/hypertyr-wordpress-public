/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useRef } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import BadgeSvgPreview from '../components/BadgeSvgPreview';
import { useArtworkVariant } from '../components/LabelPicker';
import { boot } from '../lib/boot';
import {
	checkedTitle,
	kindOf,
	verifiedPillKind,
	verifiedPillTitle,
	wordingOf,
} from '../lib/labels';
import StepHeading from './StepHeading';

function Counts( { counts } ) {
	const rows = [
		[ __( 'Labelled', 'hypertyr' ), counts.labelled ],
		[ __( 'Checked', 'hypertyr' ), counts.tested ],
		[ __( 'Unlabelled', 'hypertyr' ), counts.unlabelled ],
		...( counts.unsupported > 0
			? [ [ __( 'No Label support', 'hypertyr' ), counts.unsupported ] ]
			: [] ),
	];
	return (
		<dl className="hypertyr-wizard__counts">
			{ rows.map( ( [ term, value ] ) => (
				<div key={ term } className="hypertyr-wizard__count">
					<dt>{ term }</dt>
					<dd>{ value }</dd>
				</div>
			) ) }
		</dl>
	);
}

const DETECT_TONE = {
	ai_generated: 'synthetic',
	ai_modified: 'leaning_synthetic',
	human_generated: 'authentic',
};

function LabelArt( { kind, variant, detect = false, wording } ) {
	const tone = detect ? DETECT_TONE[ kind.value ] ?? 'authentic' : 'declared';
	const text = detect ? checkedTitle( kind.value, wording ) : kind.title;
	return (
		<span
			className="hypertyr-chip-medal"
			role="img"
			aria-label={ text }
			data-kind={ kind.value }
			data-tone={ tone }
		>
			<span className="hypertyr-chip-medal__icon" aria-hidden="true">
				<BadgeSvgPreview
					kind={ kind.value }
					tone={ tone }
					variant={ variant }
					compact
				/>
			</span>
			<span className="hypertyr-chip-medal__text">{ text }</span>
		</span>
	);
}

function CertificateLink( { url } ) {
	return (
		<a
			className="hypertyr-wizard-result__certificate"
			href={ url }
			target="_blank"
			rel="noreferrer"
		>
			{ __( 'Certificate', 'hypertyr' ) }
		</a>
	);
}

function Outcome( { image, variant } ) {
	if ( image.verified_pill ) {
		const medalKind = verifiedPillKind( image.label, image.verified_pill );
		const text = verifiedPillTitle(
			image.verified_pill,
			wordingOf( image )
		);
		return (
			<span
				className="hypertyr-chip-medal is-verified-pill"
				role="img"
				aria-label={ text }
				data-kind={ medalKind }
				data-tone={ image.verified_pill }
			>
				<span className="hypertyr-chip-medal__icon" aria-hidden="true">
					<BadgeSvgPreview
						kind={ medalKind }
						tone={ image.verified_pill }
						variant={ variant }
						compact
					/>
				</span>
				<span className="hypertyr-chip-medal__text">{ text }</span>
			</span>
		);
	}
	const kind = kindOf( image.label );
	if ( kind ) {
		return (
			<>
				<LabelArt
					kind={ kind }
					variant={ variant }
					detect={ image.detect }
					wording={ wordingOf( image ) }
				/>
				{ image.certificate && (
					<CertificateLink url={ image.certificate } />
				) }
				{ image.certificate_pending && (
					<span className="hypertyr-chip hypertyr-chip--state hypertyr-chip--is-pending">
						{ __( 'Certificate follows', 'hypertyr' ) }
					</span>
				) }
			</>
		);
	}
	return (
		<span className="hypertyr-chip hypertyr-chip--state hypertyr-chip--is-pending">
			{ image.labelable
				? __( 'Unlabelled', 'hypertyr' )
				: __( 'No Label support', 'hypertyr' ) }
		</span>
	);
}

function Results( { images } ) {
	const root = useRef( null );
	const variant = useArtworkVariant( root );
	return (
		<ul className="hypertyr-wizard__results" ref={ root }>
			{ images.map( ( image ) => (
				<li key={ image.id } className="hypertyr-wizard-result">
					<span className="hypertyr-wizard-result__thumb">
						{ image.thumb && <img src={ image.thumb } alt="" /> }
					</span>
					<span className="hypertyr-wizard-result__title">
						{ image.title }
					</span>
					<Outcome image={ image } variant={ variant } />
				</li>
			) ) }
		</ul>
	);
}

function Exit( { exit } ) {
	if ( exit === null ) {
		return null;
	}
	if ( exit ) {
		return (
			<Button
				className="hypertyr-wizard__exit"
				variant="secondary"
				onClick={ exit.onClick }
				__next40pxDefaultSize
			>
				{ exit.label }
			</Button>
		);
	}
	return (
		<a className="hypertyr-wizard__link" href={ boot().urls.library }>
			{ __( 'Open Media Library', 'hypertyr' ) }
		</a>
	);
}

export default function DoneStep( { session, onRestart, exit, headingRef } ) {
	return (
		<>
			<StepHeading ref={ headingRef }>
				{ __( 'Upload finished', 'hypertyr' ) }
			</StepHeading>
			<Counts counts={ session.counts } />
			<Results images={ session.images } />
			{ session.counts.unlabelled > 0 && (
				<div className="hypertyr-wizard__cta">
					<p>
						{ __(
							'You can label these images later in the attachment details.',
							'hypertyr'
						) }
					</p>
				</div>
			) }
			<div className="hypertyr-wizard__footer">
				<Exit exit={ exit } />
				<Button
					variant="primary"
					data-hypertyr-track="wizard.restart"
					onClick={ onRestart }
					__next40pxDefaultSize
				>
					{ __( 'Upload more images', 'hypertyr' ) }
				</Button>
			</div>
		</>
	);
}
