/* SPDX-License-Identifier: GPL-2.0-or-later */
import { forwardRef } from '@wordpress/element';

export default forwardRef( function StepHeading( { children }, ref ) {
	return (
		<h2 ref={ ref } tabIndex={ -1 } className="hypertyr-wizard__heading">
			{ children }
		</h2>
	);
} );
