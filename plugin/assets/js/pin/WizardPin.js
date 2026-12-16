/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, _n, sprintf } from '@wordpress/i18n';
import { fetchWizardPin } from '../lib/api';
import PinMark from './PinMark';
import { pollPin } from './poller';

const MOST_SHOWN = 99;

function usePin( initial ) {
	const [ pin, setPin ] = useState( initial );
	useEffect( () => pollPin( initial, fetchWizardPin, setPin ), [ initial ] );
	return pin;
}

// Because progress alone changes on every poll and would flood the reader.
function useAnnouncement( message ) {
	const previous = useRef( message );
	useEffect( () => {
		if ( message && message !== previous.current ) {
			speak( message );
		}
		previous.current = message;
	}, [ message ] );
}

const openText = ( open ) =>
	sprintf(
		/* translators:because word order varies, %d holds the number of images */
		_n(
			'%d image needs a Label.',
			'%d images need a Label.',
			open,
			'hypertyr'
		),
		open
	);

const processedText = ( processed, images ) =>
	sprintf(
		/* translators:because word order varies, %1$d processed images, %2$d all images */
		_n(
			'The Upload Wizard has processed %1$d of %2$d image.',
			'The Upload Wizard has processed %1$d of %2$d images.',
			images,
			'hypertyr'
		),
		processed,
		images
	);

const announcement = ( pin ) => {
	if ( ! pin.active ) {
		return __( 'The Upload Wizard is finished.', 'hypertyr' );
	}
	return pin.open > 0 ? openText( pin.open ) : '';
};

function ProgressRing( { share } ) {
	return (
		<svg
			className="hypertyr-pin__ring"
			viewBox="0 0 56 56"
			aria-hidden="true"
			focusable="false"
		>
			<circle
				className="hypertyr-pin__track"
				cx="28"
				cy="28"
				r="26"
				pathLength="100"
			/>
			<circle
				className="hypertyr-pin__progress"
				cx="28"
				cy="28"
				r="26"
				pathLength="100"
				strokeDashoffset={ 100 - Math.round( share * 100 ) }
			/>
		</svg>
	);
}

export default function WizardPin( { initial } ) {
	const pin = usePin( initial );
	useAnnouncement( announcement( pin ) );
	if ( ! pin.active ) {
		return null;
	}
	const processed = Math.max( 0, pin.images - pin.running );
	const share = pin.images > 0 ? Math.min( 1, processed / pin.images ) : 0;
	return (
		<a
			className={ `hypertyr-pin${
				pin.running > 0 ? ' is-running' : ''
			}` }
			href={ initial.wizard }
		>
			<span className="hypertyr-pin__disc" aria-hidden="true">
				<ProgressRing share={ share } />
				<PinMark />
				{ pin.open > 0 && (
					<span className="hypertyr-pin__count">
						{ pin.open > MOST_SHOWN
							? `${ MOST_SHOWN }+`
							: pin.open }
					</span>
				) }
			</span>
			<span className="hypertyr-pin__label">
				<span className="hypertyr-pin__title">
					{ __( 'Upload Wizard', 'hypertyr' ) }
				</span>{ ' ' }
				<span>{ processedText( processed, pin.images ) }</span>
				{ pin.open > 0 && <span> { openText( pin.open ) }</span> }
			</span>
		</a>
	);
}
