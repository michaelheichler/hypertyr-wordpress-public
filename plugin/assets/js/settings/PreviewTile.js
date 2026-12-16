/* SPDX-License-Identifier: GPL-2.0-or-later */
import BadgeSvgPreview from '../components/BadgeSvgPreview';
import { boot } from '../lib/boot';
import { badgeDimensions } from '../lib/badgeSize';
import { kindOf } from '../lib/labels';

const PORTRAIT_GALLERY_TILE = { width: 202, height: 359 };

export default function PreviewTile( {
	height,
	opacity,
	corner,
	kind,
	variant,
	layers = { metadata: true, c2pa: false, watermark: false },
} ) {
	const mark = badgeDimensions( PORTRAIT_GALLERY_TILE.width, height );
	const compact = mark.tile === 'micro';
	const form = compact ? 'badge-mark' : 'badge';
	return (
		<div
			className="hypertyr-preview__tile"
			data-testid="hypertyr-preview-tile"
			style={ {
				width: PORTRAIT_GALLERY_TILE.width,
				height: PORTRAIT_GALLERY_TILE.height,
				'--opacity': opacity / 100,
			} }
		>
			<img src={ boot().preview } alt="" crossOrigin="anonymous" />
			<span
				key={ `${ kind }-${ variant }-${ form }` }
				data-testid="hypertyr-preview-badge"
				className={ `hypertyr-preview__mark is-${ form } is-${ corner }` }
				style={ {
					width: mark.height,
					height: mark.height,
					'--inset': `${ mark.inset }px`,
				} }
				role="img"
				aria-label={ kindOf( kind ).title }
			>
				<BadgeSvgPreview
					kind={ kind }
					tone="declared"
					variant={ variant }
					layers={ layers }
					compact={ compact }
				/>
			</span>
		</div>
	);
}
