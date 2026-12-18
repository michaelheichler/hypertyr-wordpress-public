/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';
import { boot } from './boot';

export const KINDS = [
	{
		value: 'ai_generated',
		title: 'AI GENERATED',
		human: false,
		description: __(
			'An AI system generated the whole image.',
			'hypertyr'
		),
	},
	{
		value: 'ai_modified',
		title: 'AI MODIFIED',
		human: false,
		description: __(
			'A person created the image, and AI changed part of it.',
			'hypertyr'
		),
	},
	{
		value: 'human_generated',
		title: 'HUMAN CREATED',
		human: true,
		description: __(
			'The creator declares that a person created the image without AI. The Label still applies when someone crops the image or corrects its brightness and contrast.',
			'hypertyr'
		),
	},
];

export const kindOf = ( value ) =>
	KINDS.find( ( kind ) => kind.value === value );

// Because a composite source fits AI MODIFIED but contradicts AI GENERATED.
export const contradictsSignal = ( signal, kind ) => {
	if ( kindOf( signal )?.human !== false || ! kindOf( kind ) ) {
		return false;
	}
	return (
		kindOf( kind ).human ||
		( signal === 'ai_modified' && kind === 'ai_generated' )
	);
};

export const artworkUrl = ( kind, variant = 'black' ) => {
	return `${ boot().urls.artwork }svg/${ kind.replace(
		'_',
		'-'
	) }-${ variant }.svg`;
};

const BADGE_ARCS = [ 'metadata', 'watermark', 'c2pa' ];

// Because BadgePainter::layers burns this stack, the Settings tile mirrors it.
export const declaredBadgeLayers = ( form, kind, variant, lit ) => {
	const svg = ( name ) => `${ boot().urls.artwork }svg/${ name }.svg`;
	const face = `${ kind.replace( '_', '-' ) }-declared-${ variant }`;
	const word = form !== 'badge-mark';
	const arcs = BADGE_ARCS.map( ( layer, index ) => ( {
		src: svg(
			`badge-arc-${ index + 1 }-${
				lit[ layer ] ? 'lit' : 'dim'
			}-${ variant }`
		),
		ring: true,
	} ) );
	return [
		{
			src: svg(
				word
					? `badge-base-${ face }`
					: `badge-mark-declared-${ variant }`
			),
			ring: ! word,
		},
		...arcs,
		...( word
			? [ { src: svg( `badge-capsule-${ face }` ), ring: false } ]
			: [] ),
	];
};

export const isDiffuseTier = ( tier ) =>
	tier === 'diffuse' || tier === 'inconclusive';

export const inconclusiveCreditText = () =>
	__( 'A Diffuse result returns 1 credit to the account.', 'hypertyr' );

export const LABEL_WORDS = 'label';

export const RESULT_WORDS = 'result';

// Because a burned pill keeps the wording of the day it was burned.
export const wordingOf = ( placement ) =>
	placement?.wording === RESULT_WORDS ? RESULT_WORDS : LABEL_WORDS;

export const siteWording = () =>
	wordingOf( { wording: boot().settings?.pill_wording } );

const CHECKED_TIER = {
	human_generated: 'authentic',
	ai_modified: 'leaning_synthetic',
	ai_generated: 'synthetic',
};

// Because a checked Partly synthetic pill in Label words reads AI EDIT, while AI MODIFIED names only the declared Label (owner ruling 2026-12-18).
export const AI_EDIT = 'AI EDIT';

export const checkedTitle = ( kind, wording = siteWording() ) => {
	if ( wording === RESULT_WORDS ) {
		return tierName( CHECKED_TIER[ kind ] )?.toUpperCase();
	}
	return kind === 'ai_modified' ? AI_EDIT : kindOf( kind )?.title;
};

export const VERIFIED_PILL = 'verified_badge';

export const CHECK = 'check';

export const verifiedPillTitle = ( verdict, wording = siteWording() ) =>
	wording === RESULT_WORDS
		? tierName( verdict )?.toUpperCase()
		: kindOf( verifiedPillKind( null, verdict ) ).title;

export const verifiedPillChoice = ( verdict ) => ( {
	value: VERIFIED_PILL,
	title: __( 'Verified pill', 'hypertyr' ),
	human: false,
	verifiedPill: verdict,
	description: __(
		'The Verified pill shows the Result and links its public Certificate.',
		'hypertyr'
	),
} );

export const OFFICIAL = 'official';

export const officialChoiceOf = ( result ) =>
	! result?.declared &&
	result?.owner_override === true &&
	result.choices?.length === 1
		? result.choices[ 0 ]
		: null;

const officialDescription = ( verifiedPill, published ) => {
	if ( verifiedPill ) {
		return published
			? __(
					'The Verified pill shows the Result and carries the QR code and the Certificate link.',
					'hypertyr'
			  )
			: __(
					'The Verified pill shows the Result, and its Certificate stays private.',
					'hypertyr'
			  );
	}
	return published
		? __(
				'This Label comes from the Result and carries the QR code and the Certificate link.',
				'hypertyr'
		  )
		: __(
				'This Label comes from the Result, and its Certificate stays private.',
				'hypertyr'
		  );
};

// Because the picker card shows the checked pill the image gets back, in the site wording.
export const officialCard = ( result ) => {
	const choice = officialChoiceOf( result );
	if ( ! choice ) {
		return null;
	}
	const verifiedPill = choice === VERIFIED_PILL;
	const title = verifiedPill
		? verifiedPillTitle( result.tier )
		: checkedTitle( choice );
	const medalKind = verifiedPill
		? verifiedPillKind( null, result.tier )
		: choice;
	const medalTone =
		result.tier ??
		{
			ai_generated: 'synthetic',
			ai_modified: 'leaning_synthetic',
			human_generated: 'authentic',
		}[ choice ] ??
		'authentic';
	return {
		value: OFFICIAL,
		official: true,
		human: false,
		medalKind,
		medalTone,
		displayTitle: title,
		title: sprintf(
			/* translators:because word order varies, %s holds the words on the checked pill */
			__( '%s, checked by hypertyr', 'hypertyr' ),
			title
		),
		description: officialDescription(
			verifiedPill,
			result.public_certificate !== false
		),
	};
};

export const tierName = ( tier ) =>
	( {
		synthetic: __( 'Synthetic', 'hypertyr' ),
		leaning_synthetic: __( 'Partly synthetic', 'hypertyr' ),
		diffuse: __( 'Diffuse', 'hypertyr' ),
		inconclusive: __( 'Diffuse', 'hypertyr' ),
		leaning_authentic: __( 'Likely authentic', 'hypertyr' ),
		authentic: __( 'Authentic', 'hypertyr' ),
	} )[ tier ] ?? __( 'Diffuse', 'hypertyr' );

export const certaintyName = ( certainty ) =>
	( {
		high: __( 'High', 'hypertyr' ),
		medium: __( 'Medium', 'hypertyr' ),
	} )[ certainty ] ?? null;

export const causeText = ( cause ) =>
	( {
		unsupported_image: __(
			'DETECT by hypertyr does not support this image type.',
			'hypertyr'
		),
		inconsistent_evidence: __(
			'The signals point in different directions.',
			'hypertyr'
		),
		too_few_traces: __(
			'The image holds too few usable signals.',
			'hypertyr'
		),
		analysis_unavailable: __( 'The analysis was unavailable.', 'hypertyr' ),
	} )[ cause ] ?? null;

export const conflicts = ( kind, verdict ) => {
	const human = kindOf( kind )?.human;
	return (
		( human && verdict === 'synthetic' ) ||
		( ! human && verdict === 'authentic' )
	);
};

export const verifiedPillKind = ( current, verdict ) => {
	if ( current && ! conflicts( current, verdict ) ) {
		return current;
	}
	return verdict === 'synthetic' ? 'ai_generated' : 'human_generated';
};

export const verifiedPillMislabelText = (
	current,
	verdict,
	mislabels,
	sourceKind
) => {
	const kind = verifiedPillKind( current, verdict );
	if ( kind === current || ! mislabels?.[ kind ] ) {
		return null;
	}
	const title = kindOf( kind ).title;
	return sourceKind === 'c2pa'
		? sprintf(
				/* translators:because word order varies, %s holds the Label name */
				__(
					'C2PA names an AI generator, which contradicts %s.',
					'hypertyr'
				),
				title
		  )
		: sprintf(
				/* translators:because word order varies, %s holds the Label name */
				__(
					'Embedded provenance points to AI, which contradicts %s.',
					'hypertyr'
				),
				title
		  );
};
