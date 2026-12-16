/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import HypertyrLogo from '../components/HypertyrLogo';
import DecideStep from './DecideStep';
import DoneStep from './DoneStep';
import SelectStep from './SelectStep';
import Stepper from './Stepper';
import UploadStep from './UploadStep';
import FailedUploads from './FailedUploads';
import { STEP } from './step';
import useWizard from './useWizard';

// Because an owner who decided nothing never passed through the decide step.
const skippedSteps = ( step, session ) =>
	step === STEP.done &&
	session.counts.labelled + session.counts.unlabelled === 0
		? [ STEP.decide ]
		: [];

function useStepFocus( step, ready ) {
	const heading = useRef( null );
	const previous = useRef( null );
	useEffect( () => {
		if ( ! ready ) {
			return;
		}
		if ( previous.current && previous.current !== step ) {
			heading.current?.focus();
		}
		previous.current = step;
	}, [ step, ready ] );
	return heading;
}

function Body( { wizard, heading, exit } ) {
	const { read, step, uploads, applying, select, decide, restart } = wizard;
	const session = read?.session;
	if ( step === STEP.upload ) {
		return (
			<UploadStep
				uploads={ uploads }
				images={ session?.images ?? [] }
				headingRef={ heading }
			/>
		);
	}
	if ( step === STEP.decide ) {
		return (
			<DecideStep
				images={ session.images }
				counts={ session.counts }
				checks={ read.checks }
				applying={ applying }
				onDecide={ decide }
				headingRef={ heading }
			/>
		);
	}
	if ( step === STEP.done ) {
		return (
			<DoneStep
				session={ session }
				onRestart={ restart }
				exit={ exit }
				headingRef={ heading }
			/>
		);
	}
	return <SelectStep onSelect={ select } headingRef={ heading } />;
}

export default function UploadWizard( { host } ) {
	const wizard = useWizard( host );
	const { read, step, failure } = wizard;
	const heading = useStepFocus( step, !! read );
	return (
		<section
			className="hypertyr-wizard"
			data-step={ step }
			aria-label={ __( 'hypertyr Upload Wizard', 'hypertyr' ) }
		>
			<header className="hypertyr-wizard__band">
				<HypertyrLogo className="hypertyr-wizard__logo" />
				<span className="hypertyr-wizard__product">
					{ __( 'Upload Wizard', 'hypertyr' ) }
				</span>
				{ host?.onClose && (
					<Button
						className="hypertyr-wizard__close"
						variant="tertiary"
						onClick={ host.onClose }
						__next40pxDefaultSize
					>
						{ __( 'Close', 'hypertyr' ) }
					</Button>
				) }
			</header>
			<Stepper
				current={ step }
				skipped={
					read?.session ? skippedSteps( step, read.session ) : []
				}
			/>
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure }
				</Notice>
			) }
			<div className="hypertyr-wizard__stage">
				{ read || failure ? (
					<Body
						wizard={ wizard }
						heading={ heading }
						exit={ host?.exit }
					/>
				) : (
					<Spinner />
				) }
				{ step !== STEP.upload && (
					<FailedUploads uploads={ wizard.uploads } />
				) }
			</div>
		</section>
	);
}
