/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import LabelPicker, { mislabelReasons } from '../components/LabelPicker';
import { CHECK, VERIFIED_PILL } from '../lib/labels';
import { checkCard, chosenKind, planChecks } from './checkPlan';
import { ChecksLeftLine, ledeText, ShortfallLine } from './DecideLines';
import { CheckingCard, ImageCard, shownCreator, siteRights } from './ImageCard';
import StepHeading from './StepHeading';

const sharedKinds = ( images ) =>
	images.reduce(
		( kinds, image ) =>
			kinds.filter( ( kind ) => image.choices.includes( kind ) ),
		images[ 0 ]?.choices ?? []
	);

const baseDecision = ( image, kind, publish ) => {
	if ( kind === CHECK ) {
		return { id: image.id, check: true, publish_certificate: publish };
	}
	if ( kind === VERIFIED_PILL ) {
		return { id: image.id, kind: null, verified_pill: true };
	}
	return {
		id: image.id,
		kind: kind || null,
		keep_mislabel: !! kind && !! mislabelReasons( image, kind ),
	};
};

const withRights = ( decision, rights ) => {
	const site = siteRights();
	return rights === undefined ||
		( rights.copyright === site.copyright &&
			rights.ai_training_optout === site.ai_training_optout )
		? decision
		: { ...decision, rights };
};

const decisionFor = (
	image,
	kind,
	publish = false,
	creator = undefined,
	rights = undefined
) => {
	// Because the server refuses a decision made on a Check that a newer one replaced.
	const decision = {
		...withRights( baseDecision( image, kind, publish ), rights ),
		check_id: image.check_id,
	};
	return creator === undefined || creator === shownCreator( image )
		? decision
		: { ...decision, creator };
};

const isChecking = ( image ) =>
	image.outcome === null && image.check === 'running';

const allCheck = ( images, checks ) => {
	if ( ! checks?.offered || ! images.every( ( image ) => image.checkable ) ) {
		return null;
	}
	const available = checks.remaining === null || checks.remaining >= 1;
	return { available, usedUp: ! available, reason: null };
};

function AllBar( { images, choice, checks, onPick, busy } ) {
	const kinds = sharedKinds( images );
	const values = images.map( choice );
	const common = values.every( ( value ) => value === values[ 0 ] )
		? values[ 0 ]
		: '';
	if ( ! kinds.length ) {
		return null;
	}
	return (
		<section className="hypertyr-wizard__all">
			<h3 className="hypertyr-wizard__all-title">
				{ __( 'Apply to all', 'hypertyr' ) }
			</h3>
			<LabelPicker
				name="hypertyr-wizard-all"
				value={ common }
				onChange={ onPick }
				disabled={ busy }
				label={ __( 'Label for all images', 'hypertyr' ) }
				kinds={ kinds }
				verifiedPill={ images[ 0 ].result?.verdict }
				check={ allCheck( images, checks ) }
			/>
		</section>
	);
}

function Footer( { open, choice, applying, onApply, onSkip } ) {
	const unlabelled = open.filter( ( image ) => ! choice( image ) ).length;
	return (
		<div className="hypertyr-wizard__footer">
			<p className="hypertyr-wizard__note" aria-live="polite">
				{ unlabelled > 0 &&
					sprintf(
						/* translators:because word order varies, %d holds the number of images */
						_n(
							'%d image stays Unlabelled.',
							'%d images stay Unlabelled.',
							unlabelled,
							'hypertyr'
						),
						unlabelled
					) }
			</p>
			<Button
				variant="tertiary"
				size="small"
				className="hypertyr-wizard__skip"
				onClick={ onSkip }
				disabled={ !! applying }
			>
				{ __( 'Do not label', 'hypertyr' ) }
			</Button>
			<Button
				variant="primary"
				onClick={ onApply }
				isBusy={ !! applying }
				disabled={ !! applying }
				__next40pxDefaultSize
			>
				{ __( 'Apply Labels', 'hypertyr' ) }
			</Button>
		</div>
	);
}

const isAutomatic = ( image ) =>
	image.needs_choice && image.result && image.choices.length === 1;

function useAutomaticLabels( images, applying, onDecide ) {
	const attempted = useRef( new Set() );
	useEffect( () => {
		if ( applying ) {
			return;
		}
		const waiting = images.filter( ( image ) => {
			const key = `${ image.id }:${ image.result.tier }`;
			return ! image.error && ! attempted.current.has( key );
		} );
		if ( ! waiting.length ) {
			return;
		}
		waiting.forEach( ( image ) =>
			attempted.current.add( `${ image.id }:${ image.result.tier }` )
		);
		onDecide(
			waiting.map( ( image ) => decisionFor( image, image.choices[ 0 ] ) )
		);
	}, [ images, applying, onDecide ] );
}

const setMapEntry = ( setter ) => ( id, value ) =>
	setter( ( current ) => ( { ...current, [ id ]: value } ) );

const buildOpenDecisions = ( open, choice, draft ) =>
	open.map( ( image ) =>
		decisionFor(
			image,
			choice( image ),
			draft.publishFor( image ),
			draft.creators[ image.id ],
			draft.rights[ image.id ]
		)
	);

function useDecideDraft( open ) {
	const [ picks, setPicks ] = useState( {} );
	const [ publications, setPublications ] = useState( {} );
	const [ creators, setCreators ] = useState( {} );
	const [ rights, setRights ] = useState( {} );
	const pickAll = ( kind ) =>
		setPicks( ( current ) =>
			open.reduce(
				( next, image ) => ( { ...next, [ image.id ]: kind } ),
				current
			)
		);
	const updateRights = ( id, changes ) =>
		setRights( ( current ) => ( {
			...current,
			[ id ]: { ...( current[ id ] ?? siteRights() ), ...changes },
		} ) );
	return {
		picks,
		publishFor: ( image ) =>
			publications[ image.id ] ?? image.publish_certificate ?? true,
		creators,
		rights,
		pick: setMapEntry( setPicks ),
		pickAll,
		setCreator: setMapEntry( setCreators ),
		setPublish: setMapEntry( setPublications ),
		updateRights,
	};
}

function DecideImageList( {
	open,
	automatic,
	checking,
	choice,
	checks,
	plan,
	applying,
	draft,
	onRetry,
} ) {
	return (
		<ul className="hypertyr-wizard__images">
			{ open.map( ( image ) => (
				<ImageCard
					key={ image.id }
					image={ image }
					kind={ choice( image ) }
					check={ checkCard( image, checks, plan ) }
					busy={ !! applying }
					saving={ applying === image.id }
					onPick={ ( kind ) => draft.pick( image.id, kind ) }
					publish={ draft.publishFor( image ) }
					creator={ draft.creators[ image.id ] }
					onCreator={ ( value ) =>
						draft.setCreator( image.id, value )
					}
					rights={ draft.rights[ image.id ] ?? siteRights() }
					onRights={ ( changes ) =>
						draft.updateRights( image.id, changes )
					}
					onPublish={ ( value ) =>
						draft.setPublish( image.id, value )
					}
				/>
			) ) }
			{ automatic.map( ( image ) => (
				<ImageCard
					key={ image.id }
					image={ image }
					automatic
					busy={ !! applying }
					onRetry={ () => onRetry( image ) }
				/>
			) ) }
			{ checking.map( ( image ) => (
				<CheckingCard key={ image.id } image={ image } />
			) ) }
		</ul>
	);
}

export default function DecideStep( {
	images,
	counts,
	checks,
	applying,
	onDecide,
	headingRef,
} ) {
	const open = images.filter(
		( image ) => image.needs_choice && ! isAutomatic( image )
	);
	const draft = useDecideDraft( open );
	const automatic = images.filter( isAutomatic );
	useAutomaticLabels( automatic, applying, onDecide );
	const checking = images.filter( isChecking );
	const plan = planChecks( open, draft.picks, checks );
	const choice = ( image ) => chosenKind( draft.picks, image, checks, plan );

	return (
		<>
			<StepHeading ref={ headingRef }>
				{ __( 'Choose Labels', 'hypertyr' ) }
			</StepHeading>
			{ ( open.length > 0 || ! checking.length ) && (
				<p className="hypertyr-wizard__lede">
					{ ledeText( open.length, automatic.length ) }
				</p>
			) }
			<ShortfallLine counts={ counts } checks={ checks } />
			<ChecksLeftLine plan={ plan } />
			{ open.length > 1 && (
				<AllBar
					images={ open }
					choice={ choice }
					checks={ checks }
					onPick={ draft.pickAll }
					busy={ !! applying }
				/>
			) }
			<DecideImageList
				open={ open }
				automatic={ automatic }
				checking={ checking }
				choice={ choice }
				checks={ checks }
				plan={ plan }
				applying={ applying }
				draft={ draft }
				onRetry={ ( image ) =>
					onDecide( [ decisionFor( image, image.choices[ 0 ] ) ] )
				}
			/>
			{ open.length > 0 && (
				<Footer
					open={ open }
					choice={ choice }
					applying={ applying }
					onApply={ () =>
						onDecide( buildOpenDecisions( open, choice, draft ) )
					}
					onSkip={ () =>
						onDecide(
							open.map( ( image ) => decisionFor( image, '' ) )
						)
					}
				/>
			) }
		</>
	);
}
