<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class AssetContentValidator {

	public function __construct(
		private readonly SvgValidator $svg_validator,
		private readonly RasterImageValidator $raster_validator,
		private readonly QrCellValidator $qr_cell_validator
	) {}

	public static function create(): self {
		return new self(
			new SvgValidator(),
			new RasterImageValidator(),
			new QrCellValidator()
		);
	}

	public function validate( AssetRecord $asset, string $bytes ): void {
		match ( $asset->variant ) {
			'svg'   => $this->svg_validator->validate( $bytes ),
			'png'   => $this->raster_validator->validate_png( $bytes ),
			'jpg'   => $this->raster_validator->validate_jpeg( $bytes ),
			'json'  => $this->qr_cell_validator->validate( $bytes ),
			default => throw new BrandVerificationException( 'invalid_asset_path', 'Asset variant is unsupported.' ),
		};
	}
}
