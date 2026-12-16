/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody, ToggleControl } from '@wordpress/components';
import { boot } from '../lib/boot';
import { hasExtendedCert } from './planSummary';
import SaveBar from './SaveBar';
import StatusBadge from './StatusBadge';
import useSettingsDraft from './useSettingsDraft';

const KEYS = [ 'qr', 'popover_items' ];

function certTierLabel( hasCerts, extendedIncluded ) {
	if ( ! hasCerts ) {
		return __( 'Not included', 'hypertyr' );
	}
	return extendedIncluded
		? __( 'Extended included', 'hypertyr' )
		: __( 'CERT Light', 'hypertyr' );
}

function CertTierSummary( { hasCerts, extendedIncluded } ) {
	return (
		<div className="hypertyr-feature-block">
			<div className="hypertyr-feature-block__head">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'Certificates', 'hypertyr' ) }
				</h3>
				<StatusBadge
					state={ hasCerts ? 'included' : 'not-included' }
					label={ certTierLabel( hasCerts, extendedIncluded ) }
				/>
			</div>
			{ ! hasCerts && (
				<p className="hypertyr-muted" data-cert-locked>
					{ __(
						'Certificates require a connected hypertyr plan.',
						'hypertyr'
					) }
				</p>
			) }
		</div>
	);
}

function CertDisplayControls( {
	qrOn,
	onToggleQr,
	canToggleCertLink,
	certInPopover,
	onToggleCertLink,
} ) {
	return (
		<div className="hypertyr-feature-block hypertyr-feature-block--divided">
			<h3 className="hypertyr-feature-block__title">
				{ __( 'Display on this site', 'hypertyr' ) }
			</h3>
			<div className="hypertyr-cert-card__controls">
				<ToggleControl
					label={ __( 'QR code in downloaded images', 'hypertyr' ) }
					help={ __(
						'Appears on checked downloads when the image is large enough to scan.',
						'hypertyr'
					) }
					checked={ qrOn }
					onChange={ onToggleQr }
					__nextHasNoMarginBottom
				/>
				{ canToggleCertLink && (
					<ToggleControl
						label={ __(
							'Certificate link in popover',
							'hypertyr'
						) }
						help={ __(
							'Shows the certificate number and verification link in the image popover.',
							'hypertyr'
						) }
						checked={ certInPopover }
						onChange={ onToggleCertLink }
						__nextHasNoMarginBottom
					/>
				) }
			</div>
		</div>
	);
}

export default function CertCard() {
	const state = boot() ?? {};
	const capabilities = state.capabilities ?? {};
	const hasCerts = Boolean( capabilities.qr );
	const extendedIncluded = hasExtendedCert( state );
	const { settings, status, change, save, reset } = useSettingsDraft( KEYS );
	const popoverItems = Array.isArray( settings.popover_items )
		? settings.popover_items
		: [];
	const allowedPopover = Array.isArray( capabilities.popover )
		? capabilities.popover
		: [];
	const toggleCertLink = ( on ) => {
		const next = on
			? [ ...new Set( [ ...popoverItems, 'certificate' ] ) ]
			: popoverItems.filter( ( item ) => item !== 'certificate' );
		change( 'popover_items' )( next );
	};

	return (
		<Card
			className={ `hypertyr-card hypertyr-cert-card${
				hasCerts ? '' : ' is-locked'
			}` }
		>
			<CardBody>
				<CertTierSummary
					hasCerts={ hasCerts }
					extendedIncluded={ extendedIncluded }
				/>
				{ hasCerts && (
					<CertDisplayControls
						qrOn={ Boolean( settings.qr ) }
						onToggleQr={ change( 'qr' ) }
						canToggleCertLink={ allowedPopover.includes(
							'certificate'
						) }
						certInPopover={ popoverItems.includes( 'certificate' ) }
						onToggleCertLink={ toggleCertLink }
					/>
				) }
				{ hasCerts && (
					<SaveBar
						status={ status }
						onSave={ () => save() }
						onDiscard={ reset }
						label={ __( 'Save certificate settings', 'hypertyr' ) }
						errorTitle={ __(
							'Could not save hypertyr CERT',
							'hypertyr'
						) }
						savedText={ __(
							'The certificate settings are saved.',
							'hypertyr'
						) }
					/>
				) }
			</CardBody>
		</Card>
	);
}
