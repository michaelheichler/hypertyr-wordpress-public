/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import BadgeSvgPreview from '../components/BadgeSvgPreview';
import { adminLocale, boot, siteZone } from '../lib/boot';
import { namesImageCreator } from '../lib/credit';
import { platformDate } from '../lib/dates';
import {
	verifiedPillTitle,
	certaintyName,
	RESULT_WORDS,
	siteWording,
	tierName,
} from '../lib/labels';

const SAMPLE_DATE = Date.UTC( 2026, 9, 12, 12, 30 );

const CHECK_ITEMS = [ 'verdict', 'signal', 'tested_at', 'certificate' ];

const sampleRows = () => [
	{
		item: 'origin',
		label: __( 'C2PA (origin)', 'hypertyr' ),
		value: 'Leica M11',
	},
	{
		item: 'date',
		label: __( 'Labelled on', 'hypertyr' ),
		value: platformDate( SAMPLE_DATE, adminLocale(), siteZone() ),
	},
	{
		item: 'verdict',
		label: __( 'Result', 'hypertyr' ),
		value: tierName( 'authentic' ),
	},
	{
		item: 'signal',
		label: __( 'Signal strength', 'hypertyr' ),
		value: certaintyName( 'high' ),
	},
	{
		item: 'tested_at',
		label: __( 'Checked on', 'hypertyr' ),
		value: platformDate( SAMPLE_DATE, adminLocale(), siteZone() ),
	},
	{
		item: 'certificate',
		label: __( 'Certificate number', 'hypertyr' ),
		value: 'HTYR-7F3K-2Q9M',
	},
];

const QR_SAMPLE = [
	'1111111010101111111',
	'1000001001101000001',
	'1011101010001011101',
	'1011101011101011101',
	'1011101000101011101',
	'1000001010101000001',
	'1111111010101111111',
	'0000000011010000000',
	'1101011100110110100',
	'0110100101011001011',
	'1011011010100110110',
	'0000000010110101010',
	'1111111001010011001',
	'1000001011101100110',
	'1011101001010101011',
	'1011101011100110100',
	'1011101010011001011',
	'1000001001101010110',
	'1111111011010101101',
];

function QrPreview() {
	const d = QR_SAMPLE.flatMap( ( row, y ) =>
		[ ...row ].map( ( bit, x ) =>
			bit === '1' ? `M${ x + 2 } ${ y + 2 }h1v1h-1z` : ''
		)
	).join( '' );
	return (
		<svg
			className="hypertyr-ppv__qr"
			viewBox="0 0 23 23"
			aria-hidden="true"
		>
			<path d={ d } />
		</svg>
	);
}

const LockIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true" className="hypertyr-ppv__icon">
		<path d="M4 7.5h8v6H4zM5.75 7.5V5.25a2.25 2.25 0 0 1 4.5 0V7.5" />
	</svg>
);

const DownloadIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true" className="hypertyr-ppv__icon">
		<path d="M8 2.5v7.5m0 0L5 7m3 3 3-3M3 13.5h10" />
	</svg>
);

const CREDIT_MAX_LENGTH = 160;

// Because the site stores a blank credit as no credit, the preview must too.
const cleaned = ( value ) =>
	( typeof value === 'string' ? value : '' )
		.trim()
		.slice( 0, CREDIT_MAX_LENGTH ) || null;

const siteCredit = () => ( {
	company: cleaned( boot().settings?.company ),
	creator: namesImageCreator( boot().settings )
		? cleaned( boot().authorship_suggestions?.creator )
		: null,
} );

const offersDownload = ( protection, { company } ) =>
	protection === 'open' || ( protection === 'credited' && !! company );

function PreviewCredit( { company, creator } ) {
	if ( ! company ) {
		return null;
	}
	return (
		<p className="hypertyr-ppv__credit">
			<b>{ company }</b>
			{ creator && (
				<span className="hypertyr-ppv__credit-who">{ `· ${ creator }` }</span>
			) }
		</p>
	);
}

function PreviewProof( { protection, credit, shown } ) {
	const showDownload = offersDownload( protection, credit );
	const showCertificate = shown.includes( 'certificate' );
	const showQr = shown.includes( 'qr' );
	return (
		<div className="hypertyr-ppv__proof">
			{ showQr && <QrPreview /> }
			{
				<div>
					{ showDownload && (
						<span className="hypertyr-ppv__downloads">
							<span className="hypertyr-ppv__download">
								<DownloadIcon />
								{ __( 'Big', 'hypertyr' ) }
							</span>
							<span className="hypertyr-ppv__download">
								<DownloadIcon />
								{ __( 'Small', 'hypertyr' ) }
							</span>
						</span>
					) }
					{ protection === 'blocked' && (
						<span className="hypertyr-ppv__blocked">
							<LockIcon />
							{ __(
								'The site offers no download of this image.',
								'hypertyr'
							) }
						</span>
					) }
					{ showCertificate && (
						<span className="hypertyr-ppv__link">
							{ __( 'View Certificate', 'hypertyr' ) }
						</span>
					) }
				</div>
			}
		</div>
	);
}

// Because Open burns no capsule, the stage mirrors the burned image per mode.
function PreviewStage( { protection, credit: { company, creator } } ) {
	const burnsCredit =
		protection !== 'open' &&
		!! company &&
		!! boot().settings?.copyright_notice;
	return (
		<div className="hypertyr-ppv__stage" aria-hidden="true">
			<img
				className="hypertyr-ppv__photo"
				src={ boot().preview }
				alt=""
			/>
			<div className="hypertyr-ppv__marks">
				{ burnsCredit && (
					<span className="hypertyr-ppv__capsule">
						<b>{ company }</b>
						{ creator && (
							<span className="hypertyr-ppv__capsule-who">
								{ `· ${ creator }` }
							</span>
						) }
					</span>
				) }
				<span className="hypertyr-ppv__medal">
					<BadgeSvgPreview
						kind="human_generated"
						tone="authentic"
						variant="black"
					/>
				</span>
			</div>
		</div>
	);
}

export default function PopoverPreview( { settings, allowed } ) {
	const credit = siteCredit();
	const homepage = boot().config?.links?.homepage;
	const shown = allowed.filter( ( item ) =>
		settings.popover_items.includes( item )
	);
	// Because a title in Result words already names the Result.
	const rows = sampleRows().filter(
		( row ) =>
			shown.includes( row.item ) &&
			! ( row.item === 'verdict' && siteWording() === RESULT_WORDS )
	);
	const groups = [
		rows.filter( ( row ) => CHECK_ITEMS.includes( row.item ) ),
		rows.filter( ( row ) => ! CHECK_ITEMS.includes( row.item ) ),
	].filter( ( group ) => group.length > 0 );
	return (
		<figure
			className="hypertyr-ppv"
			aria-label={ __( 'Popover preview', 'hypertyr' ) }
		>
			<PreviewStage
				protection={ settings.download_protection }
				credit={ credit }
			/>
			<div className="hypertyr-ppv__card">
				<p className="hypertyr-ppv__title">
					{ verifiedPillTitle( 'authentic' ) }
				</p>
				<PreviewCredit
					company={ credit.company }
					creator={ credit.creator }
				/>
				<p className="hypertyr-ppv__by">
					<img
						src={ `${ boot().urls.brand }hypertyr-mark.svg` }
						alt=""
					/>
					{ __( 'Checked by hypertyr', 'hypertyr' ) }
				</p>
				{ groups.map( ( group ) => (
					<dl className="hypertyr-ppv__facts" key={ group[ 0 ].item }>
						{ group.map( ( row ) => (
							<div key={ row.label }>
								<dt>{ row.label }</dt>
								<dd>{ row.value }</dd>
							</div>
						) ) }
					</dl>
				) ) }
				<PreviewProof
					protection={ settings.download_protection }
					credit={ credit }
					shown={ shown }
				/>
				{ homepage && (
					<p className="hypertyr-ppv__foot">
						<a
							href={ homepage }
							target="_blank"
							rel="noopener noreferrer"
						>
							hypertyr
							<span className="screen-reader-text">
								{ __( 'opens in a new tab', 'hypertyr' ) }
							</span>
						</a>
					</p>
				) }
			</div>
			<figcaption className="hypertyr-muted">
				{ __(
					'The preview shows a checked image. Hidden items stay hidden for every image.',
					'hypertyr'
				) }
			</figcaption>
		</figure>
	);
}
