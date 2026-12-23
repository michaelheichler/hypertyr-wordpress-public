/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';

export const selectedImages = ( count ) =>
	sprintf(
		/* translators: Keep %d because it shows the number of selected images. */
		__( 'Selected images: %d', 'hypertyr' ),
		count
	);

export const excludedImages = ( count ) =>
	sprintf(
		/* translators: Keep %d because it shows the number of excluded images. */
		__( 'Excluded images: %d', 'hypertyr' ),
		count
	);

export const excludedImageReason = ( id, reason ) =>
	sprintf(
		/* translators: Keep both placeholders because %1$d identifies the image and %2$s explains the exclusion. */
		__( '#%1$d · %2$s', 'hypertyr' ),
		id,
		reason
	);
