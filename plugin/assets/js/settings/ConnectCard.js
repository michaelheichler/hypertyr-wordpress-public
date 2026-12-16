/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	Notice,
	TextControl,
} from '@wordpress/components';
import { connectWithKey } from '../lib/api';
import { boot, updateBoot } from '../lib/boot';

const BETA_REQUEST_URL = 'https://get.hypertyr.de/#beta';
const SAMPLE_ID = 'hypertyr-sample-certificate';

function SampleCertificatePreview() {
	const checks = [
		__( 'Sensor signature', 'hypertyr' ),
		__( 'Compression history', 'hypertyr' ),
		__( 'Edge & pixel coherence', 'hypertyr' ),
		__( 'Lighting & shadows', 'hypertyr' ),
		__( 'Fine texture traces', 'hypertyr' ),
		__( 'File origin & credentials', 'hypertyr' ),
	];
	return (
		<div
			className="hypertyr-sample-cert"
			role="group"
			id={ SAMPLE_ID }
			aria-label={ __(
				'Sample verified Certificate preview',
				'hypertyr'
			) }
		>
			<div className="hypertyr-sample-cert__head">
				<span className="hypertyr-chip hypertyr-chip--is-authentic">
					{ __( 'Sample', 'hypertyr' ) }
				</span>
				<strong>{ __( 'Authentic', 'hypertyr' ) }</strong>
				<span className="hypertyr-muted">
					{ __( 'Signal strength High', 'hypertyr' ) }
				</span>
			</div>
			<div className="hypertyr-sample-cert__compass" aria-hidden="true">
				<span className="is-synthetic" />
				<span className="is-leaning_synthetic" />
				<span className="is-diffuse" />
				<span className="is-leaning_authentic" />
				<span className="is-authentic is-on" />
			</div>
			<p className="hypertyr-sample-cert__summary">
				{ __(
					'Consistent camera capture traces are present across the image, with no synthetic generation patterns detected.',
					'hypertyr'
				) }
			</p>
			<ul className="hypertyr-sample-cert__checks">
				{ checks.map( ( label ) => (
					<li key={ label }>
						<span>{ label }</span>
						<span className="hypertyr-sample-cert__state is-natural">
							{ __( 'Natural', 'hypertyr' ) }
						</span>
					</li>
				) ) }
			</ul>
		</div>
	);
}

function KeyForm( { visible } ) {
	const [ key, setKey ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const submitKey = async ( event ) => {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		try {
			updateBoot( await connectWithKey( key ) );
		} catch ( failure ) {
			setError( failure.message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			{ visible && (
				<form className="hypertyr-connect__key" onSubmit={ submitKey }>
					<TextControl
						label={ __( 'Site key', 'hypertyr' ) }
						help={ __(
							'The hypertyr app creates a site key under Connected Sites and it starts with htyr_live_. WordPress Standalone accounts connect directly via Connect with hypertyr.',
							'hypertyr'
						) }
						value={ key }
						onChange={ setKey }
						type="password"
						autoComplete="off"
						spellCheck={ false }
						className="hypertyr-mono"
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<Button
						variant="secondary"
						type="submit"
						isBusy={ busy }
						disabled={ busy || key.length < 12 }
						__next40pxDefaultSize
					>
						{ __( 'Connect with key', 'hypertyr' ) }
					</Button>
				</form>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
		</>
	);
}

function Registration() {
	const { config = {} } = boot();
	const [ showSample, setShowSample ] = useState( false );
	const support = config.links?.support_email;
	return (
		<>
			<div className="hypertyr-connect__register">
				<Button
					variant="secondary"
					href={ BETA_REQUEST_URL }
					target="_blank"
					rel="noopener noreferrer"
					__next40pxDefaultSize
				>
					{ __( 'Request beta access', 'hypertyr' ) } (
					{ __( 'opens in a new tab', 'hypertyr' ) })
				</Button>
				<Button
					variant="tertiary"
					aria-expanded={ showSample }
					aria-controls={ showSample ? SAMPLE_ID : undefined }
					onClick={ () => setShowSample( ! showSample ) }
					__next40pxDefaultSize
				>
					{ showSample
						? __( 'Hide sample Certificate', 'hypertyr' )
						: __( 'Preview sample Certificate', 'hypertyr' ) }
				</Button>
				<p id="hypertyr-register-note">
					{ createInterpolateElement(
						sprintf(
							/* translators: Keep %s because it inserts the support email link. */
							__(
								'Until public registration opens, contact %s with questions.',
								'hypertyr'
							),
							'<mail/>'
						),
						{
							mail: (
								<a href={ `mailto:${ support }` }>
									{ support }
								</a>
							),
						}
					) }
				</p>
			</div>
			{ showSample && <SampleCertificatePreview /> }
		</>
	);
}

export default function ConnectCard( { reconnect = false } ) {
	const { urls } = boot();
	const [ showKey, setShowKey ] = useState( false );

	return (
		<Card className="hypertyr-card hypertyr-connect">
			<CardBody>
				<h2 className="hypertyr-card__title">
					{ reconnect
						? __( 'Connect this site again', 'hypertyr' )
						: __( 'Connect this site to hypertyr', 'hypertyr' ) }
				</h2>
				<p className="hypertyr-lede">
					{ __(
						'Labels and local C2PA provenance checks work without an Account. Paid DETECT Checks and signed Certificates run through a hypertyr Account.',
						'hypertyr'
					) }
				</p>
				<div className="hypertyr-connect__actions">
					<Button
						variant="primary"
						href={ urls.connect }
						className="hypertyr-connect__primary"
						data-hypertyr-track="connect.oauth"
						__next40pxDefaultSize
					>
						{ __( 'Connect with hypertyr', 'hypertyr' ) }
					</Button>
					<Button
						variant="tertiary"
						aria-expanded={ showKey }
						onClick={ () => setShowKey( ! showKey ) }
						__next40pxDefaultSize
					>
						{ __( 'Use an API key instead', 'hypertyr' ) }
					</Button>
				</div>
				<KeyForm visible={ showKey } />
				<Registration />
			</CardBody>
		</Card>
	);
}
