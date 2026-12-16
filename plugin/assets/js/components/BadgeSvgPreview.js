/* Proprietary, all rights reserved, not under the GPL. See LICENSE-PROPRIETARY. */

const MARK_GREEN = [
	'505.42,948.81 683.54,869.47 683.54,965.1 564.8,1017.64',
	'1494.58,948.81 1316.46,869.47 1316.46,965.1 1435.2,1017.64',
	'1142.76,791.64 1142.76,888.07 1045.92,845.07 1045.92,1476.19 1000.84,1529.21 954.93,1475.36 954.93,844.66 857.67,888.07 857.67,791.64 1000,728.2 1000.84,728.2',
];

const MARK_PILLARS = [
	'828.9,470.79 828.9,1327.82 712.36,1191.15 712.36,522.67',
	'1288.45,522.67 1288.45,1191.15 1171.92,1327.82 1171.92,471.18',
];

const TONE_COLORS = {
	authentic: { ring: '#10707C', pill: '#10707C' },
	leaning_authentic: { ring: '#3E97A0', pill: '#2E7178' },
	diffuse: { ring: '#7A8280', pill: '#636968' },
	leaning_synthetic: { ring: '#7C6BB0', pill: '#6F5CA8' },
	synthetic: { ring: '#53409B', pill: '#53409B' },
};

const WORD_FOR = {
	human_generated: 'HUMAN',
	ai_generated: 'AI',
	ai_modified: 'AI EDIT',
};

const CAPSULE_WIDTHS = {
	HUMAN: 316,
	AI: 172,
	'AI EDIT': 356,
};

function MarkGroup( { ty, scale, green, fg } ) {
	const tx = ( 133.5 - 520 * scale ).toFixed( 2 );
	return (
		<g
			transform={ `translate(${ tx },${ ty }) scale(${ scale }) translate(-480,-450)` }
		>
			<g fill={ green }>
				{ MARK_GREEN.map( ( points, idx ) => (
					<polygon key={ idx } points={ points } />
				) ) }
			</g>
			<g fill={ fg }>
				{ MARK_PILLARS.map( ( points, idx ) => (
					<polygon key={ idx } points={ points } />
				) ) }
			</g>
		</g>
	);
}

const R_OUTER = 133.5;
const R_RING = 121.48;
const RING_STROKE = 24.03;

function badgePalette( variant ) {
	const dark = ! String( variant ).startsWith( 'white' );
	return {
		dark,
		fill: dark ? '#181611' : '#FFFDF7',
		fg: dark ? '#FFFDF7' : '#181611',
		green: dark ? '#04C654' : '#039640',
		dim: dark ? 'rgba(255,253,247,0.24)' : 'rgba(24,22,17,0.18)',
		edgeRim: dark ? 'rgba(255,253,247,0.22)' : 'rgba(24,22,17,0.16)',
	};
}

function BadgeRing( { normalized, layers, green, dim } ) {
	if ( normalized !== 'declared' ) {
		return (
			<circle
				cx="133.5"
				cy="133.5"
				r={ R_RING }
				fill="none"
				stroke={ TONE_COLORS[ normalized ].ring }
				strokeWidth={ RING_STROKE }
				data-ring="solid"
			/>
		);
	}
	const lit = [ !! layers.metadata, !! layers.c2pa, !! layers.watermark ];
	const circumference = 2 * Math.PI * R_RING;
	const gap = circumference * 0.04;
	const arc = circumference / 3 - gap;
	return lit.map( ( isLit, idx ) => {
		const offset =
			-( ( idx * circumference ) / 3 ) + circumference / 4 - gap / 2;
		return (
			<circle
				key={ idx }
				cx="133.5"
				cy="133.5"
				r={ R_RING }
				fill="none"
				stroke={ isLit ? green : dim }
				strokeWidth={ RING_STROKE }
				strokeDasharray={ `${ arc.toFixed( 2 ) } ${ (
					circumference - arc
				).toFixed( 2 ) }` }
				strokeDashoffset={ offset.toFixed( 2 ) }
				data-arc={ idx + 1 }
				data-lit={ isLit ? '1' : '0' }
			/>
		);
	} );
}

function BadgeCapsule( { word, normalized, fill, fg, plate } ) {
	const plateFill =
		normalized === 'declared' ? fg : TONE_COLORS[ normalized ].pill;
	const plateText = normalized === 'declared' ? fill : '#FFFDF7';
	return (
		<>
			<rect
				x={ plate.x.toFixed( 2 ) }
				y={ plate.y }
				width={ plate.width }
				height={ plate.height }
				rx="45.39"
				ry="45.39"
				fill={ plateFill }
				stroke={ fill }
				strokeWidth="6.8"
			/>
			<text
				x="133.5"
				y="246.5"
				textAnchor="middle"
				fontFamily="Fira Sans, system-ui, sans-serif"
				fontWeight="800"
				fontSize="56"
				letterSpacing="3.2"
				fill={ plateText }
			>
				{ word }
			</text>
		</>
	);
}

function fullPlateLayout( word ) {
	const width = CAPSULE_WIDTHS[ word ] ?? 316;
	const height = 90.78;
	const x = 133.5 - width / 2;
	const y = 184.23;
	const vbLeft = Math.min( -6, x - 6 );
	const vbRight = Math.max( 273, x + width + 6 );
	return {
		width,
		height,
		x,
		y,
		viewBox: `${ vbLeft.toFixed( 2 ) } -6 ${ ( vbRight - vbLeft ).toFixed(
			2
		) } 287`,
	};
}

// Mirrors plugin/src/Frontend/BadgeSvg.php so wp-admin previews match live frontend Medals.
export default function BadgeSvgPreview( {
	kind = 'human_generated',
	tone = 'declared',
	variant = 'black',
	layers = { metadata: true, c2pa: false, watermark: false },
	compact = false,
	className = '',
} ) {
	const word = WORD_FOR[ kind ] ?? 'HUMAN';
	const normalized = TONE_COLORS[ tone ] ? tone : 'declared';
	const { dark, fill, fg, green, dim, edgeRim } = badgePalette( variant );
	const plate = compact ? null : fullPlateLayout( word );
	const mode = compact ? 'compact' : 'full';
	const mark = compact
		? { ty: 73, scale: 0.118 }
		: { ty: 56.07, scale: 0.1068 };

	return (
		<svg
			className={ `hypertyr-badge-svg hypertyr-badge-svg--${ mode } ${ className }`.trim() }
			viewBox={ compact ? '-6 -6 279 279' : plate.viewBox }
			aria-hidden="true"
			focusable="false"
			data-variant={ dark ? 'dark' : 'light' }
			data-tone={ normalized }
			data-kind={ kind }
		>
			<circle
				cx="133.5"
				cy="133.5"
				r={ R_OUTER }
				fill={ fill }
				stroke={ edgeRim }
				strokeWidth="4"
			/>
			<BadgeRing
				normalized={ normalized }
				layers={ layers }
				green={ green }
				dim={ dim }
			/>
			<MarkGroup
				ty={ mark.ty }
				scale={ mark.scale }
				green={ green }
				fg={ fg }
			/>
			{ plate && (
				<BadgeCapsule
					word={ word }
					normalized={ normalized }
					fill={ fill }
					fg={ fg }
					plate={ plate }
				/>
			) }
		</svg>
	);
}
