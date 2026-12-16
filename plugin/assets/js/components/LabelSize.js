/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { RangeControl } from '@wordpress/components';
import { boot } from '../lib/boot';

// Because a size reaches the image only through the panel Save, the slider holds a draft.
export default function LabelSize( { value, disabled, onChange } ) {
	const limits = boot()?.limits ?? {};
	return (
		<div className="hypertyr-label-size">
			<RangeControl
				label={ __( 'Size, percent of the image width', 'hypertyr' ) }
				value={ value }
				onChange={ ( next ) =>
					typeof next === 'number' && onChange( next )
				}
				min={ limits.sizeMin }
				max={ limits.sizeMax }
				disabled={ disabled }
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
		</div>
	);
}
