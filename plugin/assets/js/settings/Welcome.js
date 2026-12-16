/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import BadgeSvgPreview from '../components/BadgeSvgPreview';
import { boot } from '../lib/boot';
import { KINDS } from '../lib/labels';
import PinMark from '../pin/PinMark';

export const WELCOME_PARAM = 'hypertyr_welcome';

export const wantsWelcome = ( search ) =>
	new URLSearchParams( search ).get( WELCOME_PARAM ) === '1';

const forgetParam = () => {
	const url = new URL( window.location.href );
	url.searchParams.delete( WELCOME_PARAM );
	window.history.replaceState( null, '', url );
};

function WelcomePills() {
	return (
		<ul className="hypertyr-welcome__pills" aria-hidden="true">
			{ KINDS.map( ( kind ) => (
				<li key={ kind.value } className="hypertyr-welcome__pill">
					<BadgeSvgPreview
						kind={ kind.value }
						tone="declared"
						variant="white"
						layers={ {
							metadata: true,
							c2pa: true,
							watermark: true,
						} }
					/>
				</li>
			) ) }
		</ul>
	);
}

function WelcomeCloseButton( { onClose } ) {
	return (
		<button
			type="button"
			className="hypertyr-welcome__close"
			onClick={ onClose }
			aria-label={ __( 'Close welcome', 'hypertyr' ) }
		>
			<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
				<path
					d="M6 6l12 12M18 6L6 18"
					stroke="currentColor"
					strokeWidth="2"
					strokeLinecap="round"
				/>
			</svg>
		</button>
	);
}

// Because the first minute decides, the welcome shows working Labels at once.
export default function Welcome( { connection } ) {
	const [ open, setOpen ] = useState( () =>
		wantsWelcome( window.location.search )
	);
	if ( ! open ) {
		return null;
	}
	const { urls, canManage } = boot();
	const close = () => {
		forgetParam();
		setOpen( false );
	};
	return (
		<section
			className="hypertyr-welcome"
			aria-labelledby="hypertyr-welcome-title"
		>
			<div className="hypertyr-welcome__copy">
				<span className="hypertyr-welcome__mark" aria-hidden="true">
					<PinMark className="hypertyr-welcome__pin" />
				</span>
				<h2
					id="hypertyr-welcome-title"
					className="hypertyr-welcome__title"
				>
					{ createInterpolateElement(
						/* translators:because tags style the words, keep act and count */
						__(
							'No worries about the <act>EU AI Act</act>, more time for <count>the work that matters</count>',
							'hypertyr'
						),
						{
							act: <span className="hypertyr-welcome__term" />,
							count: <span className="hypertyr-welcome__count" />,
						}
					) }
				</h2>
				<div className="hypertyr-welcome__actions">
					<a
						href={ urls.upload }
						className="components-button is-primary is-next-40px-default-size"
						data-hypertyr-track="welcome.upload"
					>
						{ __( 'Label the first image', 'hypertyr' ) }
					</a>
					{ canManage && connection.state === 'disconnected' && (
						<a
							href={ urls.connect }
							className="components-button is-secondary is-next-40px-default-size hypertyr-welcome__connect"
							data-hypertyr-track="welcome.connect"
						>
							{ __( 'Connect with hypertyr', 'hypertyr' ) }
						</a>
					) }
				</div>
			</div>
			<WelcomePills />
			<WelcomeCloseButton onClose={ close } />
		</section>
	);
}
