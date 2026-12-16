<?php

declare(strict_types=1);

namespace Hypertyr\Authorship;

use Hypertyr\Api\ApiError;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\CopyChanged;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelRequest;
use Hypertyr\Label\LabelService;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;

final class CreditRender {

	public const BATCH = 20;

	private const DERIVED = array( 'box', 'credit_box' );

	// Because a new name must reach the burned capsule and the metadata of every file.
	public static function rerender( int $id, ?LabelService $labels = null ): bool {
		try {
			return self::attempt( $id, $labels ?? LabelService::create() );
		} catch ( ApiError ) {
			return false;
		}
	}

	public static function attempt( int $id, LabelService $labels ): bool {
		AttachmentState::forget_cached_meta( $id );
		$state = AttachmentState::label_state( $id );
		if ( null === $state ) {
			return true;
		}
		$placement   = Placement::from_array( array_diff_key( $state->placement, array_flip( self::DERIVED ) ) );
		$mislabelled = null !== AttachmentState::mislabel( $id );
		$request     = ( new LabelRequest( $placement, $mislabelled ) )->as_refresh();
		return self::apply_refresh( $id, $request, $labels );
	}

	private static function apply_refresh( int $id, LabelRequest $request, LabelService $labels ): bool {
		try {
			$labels->apply( $id, $request, expected_version: RenderVersion::get( $id ) );
		} catch ( CopyChanged ) {
			return false;
		} catch ( LabelError $error ) {
			if ( 'missing_artwork' === $error->reason ) {
				throw $error;
			}
			return AttachmentWrite::BUSY !== $error->reason;
		}
		return true;
	}

	/** @return list<int> */
	public static function labelled_after( int $after ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND post_id > %d GROUP BY post_id ORDER BY post_id ASC LIMIT %d', $wpdb->postmeta, AttachmentState::LABEL_META, $after, self::BATCH ) );
		return array_values( array_map( 'intval', $ids ) );
	}
}
