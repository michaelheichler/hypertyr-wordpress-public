/* Proprietary, all rights reserved, not under the GPL. See LICENSE-PROPRIETARY. */
export default function PinMark( { className = 'hypertyr-pin__mark' } ) {
	return (
		<svg
			className={ className }
			viewBox="480 450 1040 1100"
			aria-hidden="true"
			focusable="false"
		>
			<g fill="var(--htyr-brand, #04c654)">
				<polygon points="505.42,948.81 683.54,869.47 683.54,965.1 564.8,1017.64" />
				<polygon points="1494.58,948.81 1316.46,869.47 1316.46,965.1 1435.2,1017.64" />
				<polygon points="1142.76,791.64 1142.76,888.07 1045.92,845.07 1045.92,1476.19 1000.84,1529.21 954.93,1475.36 954.93,844.66 857.67,888.07 857.67,791.64 1000,728.2 1000.84,728.2" />
			</g>
			<g fill="currentColor">
				<polygon points="828.9,470.79 828.9,1327.82 712.36,1191.15 712.36,522.67" />
				<polygon points="1288.45,522.67 1288.45,1191.15 1171.92,1327.82 1171.92,471.18" />
			</g>
		</svg>
	);
}
