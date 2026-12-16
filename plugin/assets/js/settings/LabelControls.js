/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { RangeControl, SelectControl } from '@wordpress/components';
import CornerPicker from './CornerPicker';
import WordingPicker from './WordingPicker';

const VARIANTS = [
	{ value: 'auto', label: __( 'Auto, by corner brightness', 'hypertyr' ) },
	{ value: 'black', label: __( 'Black', 'hypertyr' ) },
	{ value: 'white', label: __( 'White', 'hypertyr' ) },
	{ value: 'black-50', label: __( 'Black, 50 percent', 'hypertyr' ) },
	{ value: 'white-50', label: __( 'White, 50 percent', 'hypertyr' ) },
];

function Placement( { settings, change, limits } ) {
	return (
		<>
			<CornerPicker
				value={ settings.corner }
				onChange={ change( 'corner' ) }
			/>
			<RangeControl
				label={ __( 'Size, percent of the image width', 'hypertyr' ) }
				value={ settings.size }
				onChange={ change( 'size' ) }
				min={ limits.sizeMin }
				max={ limits.sizeMax }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<RangeControl
				label={ __( 'Opacity, percent', 'hypertyr' ) }
				value={ settings.opacity }
				onChange={ change( 'opacity' ) }
				min={ limits.opacityMin }
				max={ 100 }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<SelectControl
				label={ __( 'Colour', 'hypertyr' ) }
				value={ settings.variant }
				options={ VARIANTS }
				onChange={ change( 'variant' ) }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
		</>
	);
}

export default function LabelControls( { settings, change, limits, checks } ) {
	return (
		<div className="hypertyr-defaults__controls">
			<Placement
				settings={ settings }
				change={ change }
				limits={ limits }
			/>
			{ checks && (
				<WordingPicker
					value={ settings.pill_wording }
					onChange={ change( 'pill_wording' ) }
				/>
			) }
		</div>
	);
}
