/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';
import {
	checkedTitle,
	kindOf,
	RESULT_WORDS,
	tierName,
	verifiedPillKind,
	verifiedPillTitle,
	wordingOf,
} from '../lib/labels';
import { boot } from '../lib/boot';
import { hasMark } from '../lib/services';
import BadgeSvgPreview from './BadgeSvgPreview';

const DETECT_TONE = {
	ai_generated: 'synthetic',
	ai_modified: 'leaning_synthetic',
	human_generated: 'authentic',
};

const RESULT_TONES = [
	'authentic',
	'leaning_authentic',
	'diffuse',
	'leaning_synthetic',
	'synthetic',
];

// Because the public badge uses the Result tier, a fixed tone would contradict it.
const checkedTone = ( kind, tier ) =>
	RESULT_TONES.includes( tier )
		? tier
		: ( DETECT_TONE[ kind ] ?? 'authentic' );

const currentMedal = ( label, tier ) => {
	const placement = label.placement ?? {};
	if ( placement.verified_pill ) {
		return {
			kind: verifiedPillKind( null, placement.verified_pill ),
			tone: placement.verified_pill,
		};
	}
	if ( placement.detect ) {
		return {
			kind: label.kind,
			tone: checkedTone( label.kind, tier ),
		};
	}
	return {
		kind: label.kind,
		tone: 'declared',
	};
};

const checkedLabelTitle = ( kind, wording, tier ) =>
	wording === RESULT_WORDS && RESULT_TONES.includes( tier )
		? tierName( tier ).toUpperCase()
		: checkedTitle( kind, wording );

const currentTitle = ( label, tier ) => {
	const placement = label.placement ?? {};
	const wording = wordingOf( placement );
	if ( placement.verified_pill ) {
		return verifiedPillTitle( placement.verified_pill, wording );
	}
	return placement.detect
		? checkedLabelTitle( label.kind, wording, tier )
		: kindOf( label.kind )?.title;
};

// Because the page badge draws LabelState::badge_layers(), the panel shows the same recorded layers.
const recordedLayers = ( label ) => ( {
	metadata: true,
	c2pa: !! label.badge_layers?.c2pa,
	watermark: !! label.badge_layers?.watermark,
} );

const failedLine = ( label ) =>
	label.watermark_error ||
	__( 'The Invisible Watermark failed.', 'hypertyr' );

// Because a copy keeps its recorded mark after the package ends, only the retry claim needs MARK.
const watermarkLine = ( label ) => {
	if ( 'pending' === label.watermark ) {
		return hasMark( boot()?.connection )
			? __(
					'The Invisible Watermark is pending, and the plugin retries automatically.',
					'hypertyr'
				)
			: null;
	}
	return {
		applied: sprintf(
			/* translators:because word order varies, %s holds the mark ID */ __(
				'Invisible Watermark %s',
				'hypertyr'
			),
			label.mark_id ?? ''
		),
		failed: failedLine( label ),
	}[ label.watermark ];
};

function WatermarkFact( { label } ) {
	const line = watermarkLine( label );
	if ( ! line ) {
		return null;
	}
	return (
		<ul className="hypertyr-current__facts">
			<li
				className={
					label.watermark === 'applied' ? 'hypertyr-mono' : ''
				}
			>
				{ line }
			</li>
		</ul>
	);
}

export default function CurrentLabel( { label, tier, children } ) {
	const medal = currentMedal( label, tier );
	const title = currentTitle( label, tier );
	return (
		<div className="hypertyr-current">
			<div className="hypertyr-current__stage">
				<span
					className="hypertyr-current__art"
					role="img"
					aria-label={ title }
					data-kind={ medal.kind }
					data-tone={ medal.tone }
				>
					<span
						className="hypertyr-current__medal"
						aria-hidden="true"
					>
						<BadgeSvgPreview
							kind={ medal.kind }
							tone={ medal.tone }
							variant="black"
							layers={ recordedLayers( label ) }
						/>
					</span>
					<span className="hypertyr-current__title">{ title }</span>
				</span>
			</div>
			<WatermarkFact label={ label } />
			{ children }
		</div>
	);
}
