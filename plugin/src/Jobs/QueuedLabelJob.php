<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Label\LabelKind;
use Hypertyr\Media\RenderVersion;

final class QueuedLabelJob {

	public const LABEL  = 'label';
	public const REMOVE = 'remove';

	public static function of( int $attachment_id ): ?string {
		$version = RenderVersion::get( $attachment_id );
		if ( as_has_scheduled_action( Jobs::REMOVE, array( $attachment_id, $version ), Jobs::GROUP ) ) {
			return self::REMOVE;
		}
		return self::has_label_job( $attachment_id, $version ) ? self::LABEL : self::running_kind( $attachment_id );
	}

	private static function has_label_job( int $attachment_id, string $version ): bool {
		foreach ( self::label_args( $attachment_id, $version ) as $args ) {
			if ( as_has_scheduled_action( Jobs::LABEL, $args, Jobs::GROUP ) ) {
				return true;
			}
		}
		return RenderJob::pending( Jobs::LABEL, RenderJob::label_key( $attachment_id, $version ) );
	}

	// Because a running worker can publish its new version before it exits.
	private static function running_kind( int $id ): ?string {
		if ( self::running( Jobs::REMOVE, $id ) ) {
			return self::REMOVE;
		}
		return self::running( Jobs::LABEL, $id ) ? self::LABEL : null;
	}

	private static function running( string $hook, int $id ): bool {
		$query = array(
			'hook'     => $hook,
			'status'   => \ActionScheduler_Store::STATUS_RUNNING,
			'group'    => Jobs::GROUP,
			'per_page' => -1,
		);
		foreach ( as_get_scheduled_actions( $query ) as $action ) {
			if ( ( $action->get_args()[0] ?? null ) === $id ) {
				return true;
			}
		}
		return false;
	}

	// Because Action Scheduler matches args only whole, every Label kind and relabel flag needs its own lookup.
	/**
	 * @return list<array{0: int, 1: string}|array{0: int, 1: string, 2: bool, 3: string|array<string, mixed>}>
	 */
	private static function label_args( int $attachment_id, string $version ): array {
		$all = array();
		foreach ( LabelKind::cases() as $kind ) {
			foreach ( array( false, true ) as $owner_relabel ) {
				$all[] = Jobs::label_args(
					$attachment_id,
					array(
						'kind'          => $kind->value,
						'owner_relabel' => $owner_relabel,
						'version'       => $version,
					)
				);
			}
		}
		return $all;
	}
}
