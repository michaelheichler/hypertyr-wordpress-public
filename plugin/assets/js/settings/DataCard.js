/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Card, CardBody, ToggleControl } from '@wordpress/components';
import { boot, updateBoot } from '../lib/boot';
import SaveBar from './SaveBar';
import useSettingsDraft from './useSettingsDraft';

const KEYS = [ 'analytics_site', 'analytics_interaction' ];

function PrivacyNotice( { privacy, guideUrl } ) {
	const [ copied, setCopied ] = useState( false );

	const copy = async () => {
		try {
			if ( window.navigator.clipboard?.writeText ) {
				await window.navigator.clipboard.writeText( privacy );
				setCopied( true );
				return;
			}
		} catch {
			// Keep execCommand fallback because HTTP pages block clipboard writes.
		}
		const area = document.createElement( 'textarea' );
		area.value = privacy;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.append( area );
		area.select();
		try {
			if ( document.execCommand( 'copy' ) ) {
				setCopied( true );
			}
		} finally {
			area.remove();
		}
	};

	return (
		<>
			<h2 className="hypertyr-card__title">
				{ __( 'Privacy notice', 'hypertyr' ) }
			</h2>
			<p className="hypertyr-muted">
				{ __(
					'Adapt this summary to the services you use before you add it to your privacy policy.',
					'hypertyr'
				) }
			</p>
			<div className="hypertyr-data__notice">
				{ privacy.split( '\n\n' ).map( ( paragraph ) => (
					<p key={ paragraph }>{ paragraph }</p>
				) ) }
			</div>
			<div className="hypertyr-data__actions">
				<Button
					variant="secondary"
					onClick={ copy }
					__next40pxDefaultSize
				>
					{ copied
						? __( 'Copied', 'hypertyr' )
						: __( 'Copy text', 'hypertyr' ) }
				</Button>
				<Button
					variant="tertiary"
					href={ guideUrl }
					__next40pxDefaultSize
				>
					{ __( 'Open the privacy policy guide', 'hypertyr' ) }
				</Button>
			</div>
		</>
	);
}

function Analytics( { settings, change, policyUrl } ) {
	const site = ( on ) => {
		change( 'analytics_site' )( on );
		if ( ! on ) {
			change( 'analytics_interaction' )( false );
		}
	};
	return (
		<>
			<h2 className="hypertyr-card__title hypertyr-data__analytics">
				{ __( 'Usage data', 'hypertyr' ) }
			</h2>
			<div className="hypertyr-data__switches">
				<ToggleControl
					label={ __(
						'Share usage totals with hypertyr',
						'hypertyr'
					) }
					checked={ !! settings.analytics_site }
					onChange={ site }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __(
						'Include counts of views and clicks on hypertyr screens',
						'hypertyr'
					) }
					checked={ !! settings.analytics_interaction }
					disabled={ ! settings.analytics_site }
					onChange={ change( 'analytics_interaction' ) }
					__nextHasNoMarginBottom
				/>
			</div>
			{ policyUrl && (
				<p className="hypertyr-data__policy">
					<Button
						variant="link"
						href={ policyUrl }
						target="_blank"
						rel="noreferrer"
					>
						{ __( 'Data protection at hypertyr', 'hypertyr' ) }
					</Button>
				</p>
			) }
		</>
	);
}

export default function DataCard() {
	const { privacy, urls, config } = boot();
	// Because no switch on this card may save on its own (owner ruling of 2026-11-23).
	const { settings, status, change, save, reset } = useSettingsDraft( KEYS );

	const persist = async () => {
		await save();
		updateBoot( {
			analytics: {
				...boot().analytics,
				interaction: !! boot().settings?.analytics_interaction,
			},
		} );
	};

	return (
		<Card className="hypertyr-card hypertyr-data">
			<CardBody>
				<PrivacyNotice
					privacy={ privacy }
					guideUrl={ urls.privacyPage }
				/>
				<Analytics
					settings={ settings }
					change={ change }
					policyUrl={ config.links?.privacy }
				/>
				<SaveBar
					status={ status }
					onSave={ persist }
					onDiscard={ reset }
					label={ __( 'Save privacy settings', 'hypertyr' ) }
					errorTitle={ __(
						'Could not save Privacy and data',
						'hypertyr'
					) }
					savedText={ __(
						'The privacy settings are saved.',
						'hypertyr'
					) }
				/>
			</CardBody>
		</Card>
	);
}
