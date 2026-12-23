/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef } from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import DecideStep from './DecideStep';
import DoneStep from './DoneStep';
import SelectStep from './SelectStep';
import WizardFrame from './WizardFrame';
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
		<WizardFrame
			step={ step }
			skipped={ read?.session ? skippedSteps( step, read.session ) : [] }
			onClose={ host?.onClose }
			failure={ failure }
		>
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
		</WizardFrame>
	);
}
