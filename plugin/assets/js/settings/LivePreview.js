/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import BadgeSvgPreview from '../components/BadgeSvgPreview';
import { boot } from '../lib/boot';
import { DEFAULT_BADGE_PX } from '../lib/badgeSize';
import { namesImageCreator } from '../lib/credit';
import { creditLayout } from '../lib/creditLayout';
import { KINDS, kindOf } from '../lib/labels';
import { canSignDeclaration, hasMark } from '../lib/services';
import PreviewTile from './PreviewTile';

const CROSSOVER = 0.179;
const MAX_HEIGHT_SHARE = 0.2;
const linear = ( value ) =>
	value <= 10 ? value / 3295 : ( ( value / 255 + 0.055 ) / 1.055 ) ** 2.4;

const cornerLuminance = ( image, corner, size ) => {
	const canvas = document.createElement( 'canvas' );
	canvas.width = 24;
	canvas.height = 16;
	const context = canvas.getContext( '2d', { willReadFrequently: true } );
	const width = image.naturalWidth;
	const height = image.naturalHeight;
	const regionH = Math.max(
		1,
		Math.min( ( width * size ) / 100, height * MAX_HEIGHT_SHARE )
	);
	const regionW = Math.min( width, regionH * 5.4 );
	const left = corner.endsWith( 'right' )
		? width - regionW - regionH * 0.4
		: regionH * 0.4;
	const top = corner.startsWith( 'bottom' )
		? height - regionH * 1.4
		: regionH * 0.4;
	try {
		context.drawImage( image, left, top, regionW, regionH, 0, 0, 24, 16 );
		const pixels = context.getImageData( 0, 0, 24, 16 ).data;
		let total = 0;
		for ( let index = 0; index < pixels.length; index += 4 ) {
			total +=
				0.2126 * linear( pixels[ index ] ) +
				0.7152 * linear( pixels[ index + 1 ] ) +
				0.0722 * linear( pixels[ index + 2 ] );
		}
		return total / ( pixels.length / 4 );
	} catch {
		return 1;
	}
};

// Because D125 lets the C2PA arc light without a watermark, each arc follows its own signing step.
const previewLayers = ( connection, site ) => {
	const marked = hasMark( connection ) && !! site?.invisible_mark;
	return {
		metadata: true,
		c2pa:
			marked ||
			( canSignDeclaration( connection ) &&
				!! site?.signed_c2pa_declaration ),
		watermark: marked,
	};
};

// Because jsdom has no canvas, the fallback guesses about 0.55em per glyph.
const textMeasure = () => {
	const context = document.createElement( 'canvas' ).getContext?.( '2d' );
	return ( text, px, weight ) => {
		if ( ! context ) {
			return text.length * px * ( weight >= 600 ? 0.57 : 0.55 );
		}
		context.font = `${ weight } ${ px }px "Fira Sans", sans-serif`;
		return context.measureText( text ).width;
	};
};

// Because PHP sizes the pill from the image, this mirrors its geometry.
const pillHeightFor = ( width, height, size ) => {
	const chosen = Math.max(
		22,
		Math.min( ( width * size ) / 100, height * MAX_HEIGHT_SHARE )
	);
	return Math.min(
		chosen,
		( height * 0.9 ) / 1.04,
		( width * 0.9 ) / 4 / 1.04
	);
};

const CREDIT_CAPTIONS = {
	one_line: __( 'The credit fits on one line at this size.', 'hypertyr' ),
	two_lines: __( 'The credit takes two lines at this size.', 'hypertyr' ),
	none: __(
		'At this size, only the popover and the metadata carry the credit.',
		'hypertyr'
	),
};

function CreditCapsule( { layout, company, creator, corner } ) {
	if ( layout === 'none' ) {
		return null;
	}
	return (
		<span
			className={ `hypertyr-preview__credit is-${ corner } is-${ layout }` }
			aria-hidden="true"
		>
			<span className="hypertyr-preview__credit-lines">
				<b>{ company }</b>
				{ creator && layout === 'one_line' && (
					<span className="hypertyr-preview__credit-dot">·</span>
				) }
				{ creator && <span>{ creator }</span> }
			</span>
		</span>
	);
}

const previewCredit = ( state, photo, size ) => {
	const site = state.settings;
	const company =
		site?.download_protection === 'open' || ! site?.copyright_notice
			? ''
			: ( site?.company ?? '' ).trim();
	const creator = namesImageCreator( site )
		? ( state.authorship_suggestions?.creator ?? '' ).trim()
		: '';
	const layout =
		company && photo
			? creditLayout( {
					imageWidth: photo.width,
					imageHeight: photo.height,
					pillHeight: pillHeightFor(
						photo.width,
						photo.height,
						size
					),
					lines: creator ? [ company, creator ] : [ company ],
					measure: textMeasure(),
			  } )
			: null;
	return { company, creator, layout };
};

function PreviewViews( {
	settings,
	imageRef,
	previewUrl,
	onLoad,
	kind,
	variant,
	layers,
	credit,
} ) {
	const height = boot().badgeHeights?.[ settings.size ] ?? DEFAULT_BADGE_PX;
	return (
		<div className="hypertyr-preview__views">
			<figure
				className="hypertyr-preview__stage"
				style={ {
					'--badge-height': `${ height }px`,
					'--opacity': settings.opacity / 100,
				} }
			>
				<img
					ref={ imageRef }
					src={ previewUrl }
					alt=""
					onLoad={ onLoad }
					crossOrigin="anonymous"
				/>
				<span
					key={ `${ kind }-${ variant }` }
					className={ `hypertyr-preview__label hypertyr-preview__medal is-${ settings.corner }` }
					role="img"
					aria-label={ kindOf( kind ).title }
				>
					<BadgeSvgPreview
						kind={ kind }
						tone="declared"
						variant={ variant }
						layers={ layers }
					/>
				</span>
				{ credit.layout && (
					<CreditCapsule
						layout={ credit.layout }
						company={ credit.company }
						creator={ credit.creator }
						corner={ settings.corner }
					/>
				) }
			</figure>
			<PreviewTile
				height={ height }
				opacity={ settings.opacity }
				corner={ settings.corner }
				kind={ kind }
				variant={ variant }
				layers={ layers }
			/>
		</div>
	);
}

function PreviewCaptions( { variantSetting, autoVariant, layout } ) {
	return (
		<>
			<p className="hypertyr-preview__caption">
				{ variantSetting === 'auto'
					? sprintf(
							/* translators:because German inflects it, %s holds black or white */
							__(
								'Auto mode picks the %s badge by the brightness of this corner.',
								'hypertyr'
							),
							autoVariant === 'black'
								? __( 'black', 'hypertyr' )
								: __( 'white', 'hypertyr' )
					  )
					: __(
							'This colour variant stays fixed. Auto mode adjusts each corner by its brightness.',
							'hypertyr'
					  ) }
			</p>
			{ layout && (
				<p className="hypertyr-preview__caption hypertyr-preview__credit-caption">
					{ CREDIT_CAPTIONS[ layout ] }
				</p>
			) }
		</>
	);
}

export default function LivePreview( {
	settings,
	initialKind = 'ai_generated',
} ) {
	const [ kind, setKind ] = useState( initialKind );
	const [ autoVariant, setAutoVariant ] = useState( 'black' );
	const [ photo, setPhoto ] = useState( null );
	const image = useRef();
	const state = boot();
	const variant =
		settings.variant === 'auto' ? autoVariant : settings.variant;
	const layers = previewLayers( state.connection, state.settings );
	const credit = previewCredit( state, photo, settings.size );

	const measure = () => {
		if ( image.current?.complete && image.current.naturalWidth ) {
			setPhoto( {
				width: image.current.naturalWidth,
				height: image.current.naturalHeight,
			} );
			setAutoVariant(
				cornerLuminance(
					image.current,
					settings.corner,
					settings.size
				) > CROSSOVER
					? 'black'
					: 'white'
			);
		}
	};
	useEffect( measure, [ settings.corner, settings.size ] );

	return (
		<div className="hypertyr-preview">
			<div
				className="hypertyr-preview__kinds"
				role="group"
				aria-label={ __( 'Preview Label', 'hypertyr' ) }
			>
				{ KINDS.map( ( option ) => (
					<button
						type="button"
						key={ option.value }
						className="hypertyr-preview__kind"
						aria-pressed={ option.value === kind }
						onClick={ () => setKind( option.value ) }
					>
						{ option.title }
					</button>
				) ) }
			</div>
			<PreviewViews
				settings={ settings }
				imageRef={ image }
				previewUrl={ state.preview }
				onLoad={ measure }
				kind={ kind }
				variant={ variant }
				layers={ layers }
				credit={ credit }
			/>
			<PreviewCaptions
				variantSetting={ settings.variant }
				autoVariant={ autoVariant }
				layout={ credit.layout }
			/>
		</div>
	);
}
