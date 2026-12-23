/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Button, Spinner } from '@wordpress/components';
import Switch from '../settings/Switch';
import { __ } from '@wordpress/i18n';
import CheckSteps from '../components/CheckSteps';
import { queueMessage } from '../lib/checkQueue';
import DuplicateNotice from '../components/DuplicateNotice';
import LabelPicker, { mislabelReasons } from '../components/LabelPicker';
import CheckResult from './CheckResult';
import { CHECK } from '../lib/labels';
import SuggestField from '../components/SuggestField';
import RightsSwitches from '../components/RightsSwitches';
import { boot } from '../lib/boot';
import { namesImageCreator } from '../lib/credit';
import { reserves } from '../lib/rights';

export const siteRights = () => ( {
	copyright: !! boot().settings?.copyright_notice,
	ai_training_optout:
		boot().capabilities?.protect === true &&
		reserves( boot().settings?.ai_protection ),
} );

export const shownCreator = ( image ) =>
	[ 'owner', 'image' ].includes( image.authorship?.source )
		? ( image.authorship.creator ?? '' )
		: '';

function ManualImageFields( {
	image,
	titleId,
	kind,
	check,
	busy,
	onPick,
	creator,
	onCreator,
	rights,
	onRights,
} ) {
	const suggestion = image.authorship?.suggestion;
	return (
		<>
			<LabelPicker
				name={ `hypertyr-wizard-${ image.id }` }
				value={ kind }
				onChange={ onPick }
				signal={ image.signal }
				hint={ image.hint }
				source={ image.source }
				sourceKind={ image.source_kind }
				reasons={ mislabelReasons( image, kind ) }
				disabled={ busy }
				labelledBy={ titleId }
				kinds={ image.choices }
				verifiedPill={ image.result?.verdict }
				check={ check }
			/>
			{ namesImageCreator( boot().settings ) && (
				<SuggestField
					id={ `hypertyr-wizard-creator-${ image.id }` }
					label={ __( 'Content Creator', 'hypertyr' ) }
					value={ creator ?? shownCreator( image ) }
					suggestion={ suggestion?.name }
					onChange={ ( value ) => onCreator?.( value ) }
				/>
			) }
			{ rights && (
				<RightsSwitches
					id={ image.id }
					rights={ rights }
					onChange={ ( changes ) => onRights?.( changes ) }
				/>
			) }
		</>
	);
}

export function PublishCertificateField( {
	imageId,
	publish,
	onPublish,
	busy,
} ) {
	return (
		<div className="hypertyr-wizard-image__publication">
			<Switch
				id={ `hypertyr-publish-${ imageId }` }
				label={ __( 'Publish Certificate', 'hypertyr' ) }
				help={ __(
					'With a public Certificate, the image popup shows a QR code and a Certificate link. With a private Certificate, the hypertyr Label stays on the image, and the popup shows neither QR code nor Certificate link.',
					'hypertyr'
				) }
				checked={ !! publish }
				onChange={ onPublish }
				disabled={ busy }
			/>
		</div>
	);
}

function ImageCardStatus( { image, automatic, busy, saving, onRetry } ) {
	return (
		<>
			{ automatic && image.error && (
				<Button
					variant="secondary"
					disabled={ busy }
					onClick={ onRetry }
					__next40pxDefaultSize
				>
					{ __( 'Retry DETECT Label', 'hypertyr' ) }
				</Button>
			) }
			{ ( saving || ( automatic && ! image.error ) ) && (
				<p className="hypertyr-wizard-image__state">
					<Spinner />
					{ __( 'Saving Label', 'hypertyr' ) }
				</p>
			) }
			{ image.error && (
				<p className="hypertyr-wizard-image__error" role="alert">
					{ image.error.message }
				</p>
			) }
		</>
	);
}

export function DecisionImage( { image, titleId, children } ) {
	return (
		<li className="hypertyr-wizard-image">
			<span className="hypertyr-wizard-image__thumb">
				{ image.thumb && <img src={ image.thumb } alt="" /> }
			</span>
			<div className="hypertyr-wizard-image__body">
				<h3 id={ titleId } className="hypertyr-wizard-image__title">
					{ image.title }
				</h3>
				{ children }
			</div>
		</li>
	);
}

export function ImageCard( {
	image,
	kind,
	check,
	busy,
	saving,
	onPick,
	publish,
	onPublish,
	automatic,
	onRetry,
	creator,
	onCreator,
	rights,
	onRights,
} ) {
	const titleId = `hypertyr-wizard-image-${ image.id }`;
	return (
		<DecisionImage image={ image } titleId={ titleId }>
			{ ! automatic && ! image.result && ! image.error && (
				<DuplicateNotice
					id={ image.id }
					data={ {
						supported: true,
						label: image.label,
						test: null,
						attempt: image.attempt,
					} }
				/>
			) }
			<CheckResult image={ image } />
			{ ! automatic && (
				<ManualImageFields
					image={ image }
					titleId={ titleId }
					kind={ kind }
					check={ check }
					busy={ busy }
					onPick={ onPick }
					creator={ creator }
					onCreator={ onCreator }
					rights={ rights }
					onRights={ onRights }
				/>
			) }
			{ kind === CHECK && (
				<PublishCertificateField
					imageId={ image.id }
					publish={ publish }
					onPublish={ onPublish }
					busy={ busy }
				/>
			) }
			<ImageCardStatus
				image={ image }
				automatic={ automatic }
				busy={ busy }
				saving={ saving }
				onRetry={ onRetry }
			/>
		</DecisionImage>
	);
}

export function CheckingCard( { image } ) {
	return (
		<li className="hypertyr-wizard-image is-checking">
			<span className="hypertyr-wizard-image__thumb">
				{ image.thumb && <img src={ image.thumb } alt="" /> }
			</span>
			<div className="hypertyr-wizard-image__body">
				<h3 className="hypertyr-wizard-image__title">
					{ image.title }
				</h3>
				<p className="hypertyr-wizard-image__state" role="status">
					{ ! image.test || image.test === 'queued'
						? queueMessage()
						: __( 'Check running', 'hypertyr' ) }
				</p>
				<CheckSteps status={ image.test } />
			</div>
		</li>
	);
}
