/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Modal, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import CheckOption from '../components/CheckOption';
import { fetchCheckPreview } from '../lib/api';
import { boot } from '../lib/boot';
import { QUOTA_MODE } from '../lib/quota';
import { creditsLeft, quotaName } from '../lib/quotaText';
import { LOCKED } from '../lib/services';
import { applyTheme } from '../lib/theme';
import { checkCard, planChecks } from './checkPlan';
import { DecisionImage, PublishCertificateField } from './ImageCard';
import { STEP } from './step';
import StepHeading from './StepHeading';
import WizardFrame from './WizardFrame';

function CheckDecision( { preview, onClose, onConfirm } ) {
	const { checks, session } = preview;
	const [ image ] = session.images;
	const [ publish, setPublish ] = useState( image.publish_certificate );
	const plan = planChecks( session.images, {}, checks );
	const check = checkCard( image, checks, plan );
	const available =
		!! check?.available &&
		plan.granted.has( image.id ) &&
		boot().capabilities?.tests === true &&
		! LOCKED.includes( checks.service );
	const submitted = useRef( false );
	const confirm = () => {
		if ( ! available || submitted.current ) {
			return;
		}
		submitted.current = true;
		onConfirm( {
			check_id: image.check_id,
			publish_certificate: publish,
		} );
	};

	return (
		<>
			<StepHeading>{ __( 'Run Check', 'hypertyr' ) }</StepHeading>
			<ul className="hypertyr-wizard__images">
				<DecisionImage image={ image }>
					{ check && (
						<CheckOption
							name={ `hypertyr-manual-${ image.id }` }
							check={ check }
							selected={ available }
							disabled={ ! available }
						/>
					) }
					<PublishCertificateField
						imageId={ `manual-${ image.id }` }
						publish={ publish }
						onPublish={ setPublish }
						busy={ ! available }
					/>
				</DecisionImage>
			</ul>
			<div className="hypertyr-wizard__footer">
				<p className="hypertyr-wizard__note" role="status">
					{ checks.remaining === null
						? quotaName( { mode: QUOTA_MODE.unlimited } )
						: creditsLeft( checks.remaining ) }
				</p>
				<Button
					variant="tertiary"
					onClick={ onClose }
					__next40pxDefaultSize
				>
					{ __( 'Cancel', 'hypertyr' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ confirm }
					disabled={ ! available }
					__next40pxDefaultSize
				>
					{ __( 'Run Check', 'hypertyr' ) }
				</Button>
			</div>
		</>
	);
}

const isPreviewFor = ( view, id ) => {
	const images = view?.session?.images;
	const image = images?.[ 0 ];
	const remaining = view?.checks?.remaining;
	return (
		view?.session?.step === STEP.decide &&
		images?.length === 1 &&
		image?.id === id &&
		( image.check_id === null || typeof image.check_id === 'string' ) &&
		typeof image.publish_certificate === 'boolean' &&
		( remaining === null || Number.isFinite( remaining ) )
	);
};

// Because an existing attachment must never join the active upload session.
export default function CheckDialog( { id, onClose, onConfirm } ) {
	const [ preview, setPreview ] = useState( null );
	const [ failure, setFailure ] = useState( '' );
	useEffect( () => {
		const modal = document.querySelector( '.hypertyr-check-dialog' );
		if ( modal ) {
			applyTheme( modal, modal );
		}
		let current = true;
		fetchCheckPreview( id )
			.then( ( view ) => {
				if ( ! current ) {
					return;
				}
				if ( ! isPreviewFor( view, id ) ) {
					setFailure(
						__( 'This image has no Check on offer.', 'hypertyr' )
					);
					return;
				}
				setPreview( view );
			} )
			.catch( ( error ) => {
				if ( current ) {
					setFailure(
						error?.message ||
							__(
								'The Quota could not be loaded. Checks were not started.',
								'hypertyr'
							)
					);
				}
			} );
		return () => {
			current = false;
		};
	}, [ id ] );

	return (
		<Modal
			className="hypertyr-root hypertyr-wizard-dialog hypertyr-check-dialog"
			overlayClassName="hypertyr-check-overlay"
			contentLabel={ __( 'hypertyr Upload Wizard', 'hypertyr' ) }
			onRequestClose={ onClose }
			size="large"
			__experimentalHideHeader
		>
			<WizardFrame
				step={ STEP.decide }
				skipped={ [ STEP.select, STEP.upload ] }
				onClose={ onClose }
				failure={ failure }
			>
				{ preview && (
					<CheckDecision
						preview={ preview }
						onClose={ onClose }
						onConfirm={ onConfirm }
					/>
				) }
				{ ! preview && ! failure && <Spinner /> }
			</WizardFrame>
		</Modal>
	);
}
