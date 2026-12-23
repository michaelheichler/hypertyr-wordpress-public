<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Authorship\Authorship;
use Hypertyr\Config\Config;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionState;
use Hypertyr\Inspection\CaptureHint;
use Hypertyr\Inspection\Provenance;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\QueuedLabelJob;
use Hypertyr\Jobs\StepFailures;
use Hypertyr\Label\LabelState;
use Hypertyr\Label\Placement;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\CheckSubmission;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckVerdict;
use Hypertyr\Support\Settings;

final class AttachmentState {

	public const LABEL_META       = '_hypertyr_label';
	public const TEST_META        = '_hypertyr_test';
	public const ATTEMPT_META     = '_hypertyr_attempt';
	public const PROVENANCE_META  = '_hypertyr_provenance';
	public const CREDENTIALS_META = '_hypertyr_credentials';
	public const AI_SIGNAL_META   = '_hypertyr_ai_signal';
	public const MISLABEL_META    = '_hypertyr_mislabel';
	public const MIMES            = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * @return array<int|string, mixed>
	 */
	public static function label( int $attachment_id ): array {
		return self::meta( $attachment_id, self::LABEL_META );
	}

	public static function label_state( int $attachment_id ): ?LabelState {
		$label = self::label( $attachment_id );
		if ( array() === $label ) {
			return null;
		}
		[ $signed, $mark ] = IssuedCredentials::download_layers( $attachment_id );
		return LabelState::from_array( $label, $mark, $signed );
	}

	/**
	 * @return array{metadata: bool, watermark: bool, c2pa: bool}
	 */
	public static function badge_layers( int $attachment_id ): array {
		$layers = self::label_state( $attachment_id )?->badge_layers();
		return array(
			'metadata'  => ! empty( $layers['metadata'] ),
			'watermark' => ! empty( $layers['watermark'] ),
			'c2pa'      => ! empty( $layers['c2pa'] ),
		);
	}

	// Because another request may have written the meta since this process cached it.
	public static function forget_cached_meta( int $attachment_id ): void {
		wp_cache_delete( $attachment_id, 'post_meta' );
	}

	public static function fresh_label_state( int $attachment_id ): ?LabelState {
		self::forget_cached_meta( $attachment_id );
		return self::label_state( $attachment_id );
	}

	public static function save_label( int $attachment_id, LabelState $state ): void {
		update_post_meta( $attachment_id, self::LABEL_META, $state->to_array() );
	}

	public static function forget_label( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::LABEL_META );
	}

	/**
	 * @return array<int|string, mixed>
	 */
	public static function attempt( int $attachment_id ): array {
		return self::meta( $attachment_id, self::ATTEMPT_META );
	}

	/**
	 * @param array<int|string, mixed> $attempt
	 */
	public static function save_attempt( int $attachment_id, array $attempt ): void {
		update_post_meta( $attachment_id, self::ATTEMPT_META, $attempt );
	}

	public static function forget_attempt( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::ATTEMPT_META );
	}

	/**
	 * @return array<int|string, mixed>|null
	 */
	public static function mislabel( int $attachment_id ): ?array {
		$reasons = get_post_meta( $attachment_id, self::MISLABEL_META, true );
		return is_array( $reasons ) ? $reasons : null;
	}

	/**
	 * @param array<int|string, mixed> $reasons
	 */
	public static function save_mislabel( int $attachment_id, array $reasons ): void {
		update_post_meta( $attachment_id, self::MISLABEL_META, $reasons );
	}

	public static function forget_mislabel( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::MISLABEL_META );
	}

	/**
	 * @return array<int|string, mixed>
	 */
	public static function test( int $attachment_id ): array {
		return self::meta( $attachment_id, self::TEST_META );
	}

	public static function forget_test( int $attachment_id ): void {
		\Hypertyr\Label\AttachmentWrite::locked( $attachment_id, static fn () => delete_post_meta( $attachment_id, self::TEST_META ) );
	}

	public static function provenance( int $attachment_id ): Provenance {
		return Provenance::from_array( self::meta( $attachment_id, self::PROVENANCE_META ) );
	}

	public static function save_provenance( int $attachment_id, Provenance $provenance ): void {
		update_post_meta( $attachment_id, self::PROVENANCE_META, $provenance->to_array() );
		if ( $provenance->has_ai_signal() ) {
			update_post_meta( $attachment_id, self::AI_SIGNAL_META, 1 );
		} else {
			delete_post_meta( $attachment_id, self::AI_SIGNAL_META );
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function credentials( int $attachment_id ): array {
		$raw = self::meta( $attachment_id, self::CREDENTIALS_META );
		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$item = array();
			foreach ( $entry as $key => $value ) {
				if ( is_string( $key ) ) {
					$item[ $key ] = $value;
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * @param array<int|string, array<string, mixed>> $credentials
	 */
	public static function save_credentials( int $attachment_id, array $credentials ): void {
		update_post_meta( $attachment_id, self::CREDENTIALS_META, array_values( $credentials ) );
	}

	public static function forget_credentials( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::CREDENTIALS_META );
	}

	/**
	 * @return array<int|string, mixed>
	 */
	private static function meta( int $attachment_id, string $key ): array {
		$value = get_post_meta( $attachment_id, $key, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	public static function save_test( int $attachment_id, array $test ): void {
		\Hypertyr\Label\AttachmentWrite::locked( $attachment_id, static fn () => \Hypertyr\Label\AttachmentWrite::store_check( $attachment_id, $test ) );
	}

	/**
	 * @param array<int|string, mixed> $expected
	 * @param array<int|string, mixed> $replacement
	 */
	public static function replace_test( int $id, array $expected, array $replacement ): bool {
		return true === \Hypertyr\Label\AttachmentWrite::locked( $id, static fn (): bool => self::compare_test( $id, $expected, $replacement ) );
	}

	/**
	 * @param array<int|string, mixed> $expected
	 * @param array<int|string, mixed> $replacement
	 */
	private static function compare_test( int $id, array $expected, array $replacement ): bool {
		if ( $expected === $replacement ) {
			return self::test( $id ) === $expected;
		}
		global $wpdb;
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s',
				$wpdb->postmeta,
				maybe_serialize( $replacement ),
				$id,
				self::TEST_META,
				maybe_serialize( $expected )
			)
		);
		self::forget_cached_meta( $id );
		return 1 === $changed;
	}

	public static function latest_preview_url(): ?string {
		$latest = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => implode( ',', self::MIMES ),
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => self::LABEL_META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		$url    = $latest && current_user_can( 'edit_post', (int) $latest[0] ) ? wp_get_attachment_image_url( (int) $latest[0], 'large' ) : false;
		return $url ? $url : null;
	}

	public static function is_supported_image( int $attachment_id ): bool {
		return in_array( get_post_mime_type( $attachment_id ), self::MIMES, true );
	}

	public static function is_labellable( int $attachment_id ): bool {
		return self::is_supported_image( $attachment_id );
	}

	public static function applied_kind( int $attachment_id ): ?string {
		return self::label_state( $attachment_id )?->kind->value;
	}

	public static function verdict( int $attachment_id ): ?string {
		$test = self::test( $attachment_id );
		return isset( $test['verdict'] ) && is_string( $test['verdict'] ) ? $test['verdict'] : null;
	}

	// Because a stale Result offers no choices, though test_view keeps its tier.
	public static function result_tier( int $attachment_id ): ?ResultTier {
		$test = self::test( $attachment_id );
		return empty( $test['stale'] ) ? ResultTier::of( $test ) : null;
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array<string, mixed>|null
	 */
	private static function result_view( int $attachment_id, array $test ): ?array {
		$tier = empty( $test['stale'] ) ? ResultTier::of( $test ) : null;
		$open = ResultTier::Diffuse === $tier;
		return null === $tier ? null : array(
			'tier'                => $tier->value,
			'certainty'           => $tier->certainty(),
			'choices'             => ResultTier::choices_for( $test ),
			'cause'               => $open ? ( $test['cause'] ?? null ) : null,
			'declared'            => $open ? ( $test['chosen_label'] ?? null ) : null,
			'owner_override'      => ! empty( $test['owner_override'] ),
			'public_certificate'  => Certificates::wants_publication( $attachment_id ),
			'file_journey'        => is_array( $test['file_journey'] ?? null ) ? $test['file_journey'] : null,
			'verdict_compass'     => is_array( $test['verdict_compass'] ?? null ) ? $test['verdict_compass'] : null,
			'passport'            => is_array( $test['passport'] ?? null ) ? $test['passport'] : null,
			'zero_retention_mode' => is_string( $test['zero_retention_mode'] ?? null ) ? $test['zero_retention_mode'] : null,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function editor_view( int $attachment_id ): array {
		$state   = self::label_state( $attachment_id );
		$attempt = self::attempt( $attachment_id );
		$test    = CheckSubmission::for_display( $attachment_id );
		$failure = StepFailures::get( $attachment_id );
		if ( ! isset( $test['id'] ) && 'queued' === ( $test['status'] ?? null ) && 'test' === ( $failure['kind'] ?? null ) ) {
			$failure = null;
		}
		$provenance = self::provenance( $attachment_id );
		return array(
			'id'                  => $attachment_id,
			'check_id'            => $test['id'] ?? null,
			'supported'           => self::is_labellable( $attachment_id ),
			'render_version'      => RenderVersion::get( $attachment_id ),
			'label'               => null === $state ? null : self::editor_label( $state ),
			'authorship'          => Authorship::editor_view( $attachment_id ),
			'mislabel'            => null !== $state ? self::mislabel( $attachment_id ) : null,
			'suggested'           => CaptureHint::suggested( $attachment_id, $provenance )?->value,
			'signal'              => $provenance->suggested_kind()?->value,
			'hint'                => CaptureHint::for_image( $attachment_id, $provenance )?->to_view(),
			'source'              => $provenance->source(),
			'source_kind'         => $provenance->source_kind(),
			'source_provenance'   => $provenance->source_provenance(),
			'issued_credentials'  => IssuedCredentials::public_summary( $attachment_id ),
			'mislabels_by_kind'   => $provenance->mislabels(),
			'attempt'             => $attempt ? array_intersect_key( $attempt, array_flip( array( 'status', 'kind', 'reasons', 'at' ) ) ) : null,
			'test'                => $test ? self::test_view( $attachment_id, $test ) : null,
			'result'              => self::result_view( $attachment_id, $test ),
			'step_failure'        => $failure,
			'queued_label_job'    => QueuedLabelJob::of( $attachment_id ),
			'declaration_pending' => self::declaration_pending( $attachment_id, $state, $provenance ),
		);
	}

	private static function declaration_pending( int $id, ?LabelState $state, Provenance $provenance ): bool {
		return null !== $state
			&& Settings::get( 'signed_c2pa_declaration' )
			&& ConnectionState::Disconnected === Connection::state()
			&& ! $state->badge_layers()['c2pa']
			&& ! ( $state->kind->is_human() && $provenance->has_ai_signal() )
			&& ! Placement::from_array( array( 'kind' => $state->kind->value ) + $state->placement )->is_checked()
			&& as_has_scheduled_action( Jobs::RETRY_WATERMARK, array( $id ), Jobs::GROUP );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function editor_label( LabelState $state ): array {
		return array(
			'badge_layers'    => $state->badge_layers(),
			'kind'            => $state->kind->value,
			'placement'       => $state->placement,
			'metadata'        => $state->metadata,
			'applied_at'      => $state->applied_at,
			'watermark'       => $state->watermark->status->value,
			'mark_id'         => $state->watermark->mark_id,
			'watermark_error' => $state->watermark->error,
		);
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array<int|string, mixed>
	 */
	private static function test_view( int $attachment_id, array $test ): array {
		$view = array_intersect_key( $test, array_flip( self::editor_test_keys( $attachment_id ) ) );
		return $view + array( 'tier' => ResultTier::of( $test )?->value );
	}

	// Because a private Certificate URL answers 404 to everyone else.
	/**
	 * @return list<string>
	 */
	private static function editor_test_keys( int $attachment_id ): array {
		$keys    = array( 'status', 'verdict', 'started_at', 'finished_at', 'stale', 'withdrawal', 'chosen_label' );
		$visible = Certificates::label_matches( $attachment_id ) && null !== ( Certificates::active_id( $attachment_id ) ?? Certificates::linked_id( $attachment_id ) );
		return $visible ? array_merge( $keys, array( 'certificate_url' ) ) : $keys;
	}

	/**
	 * @return array{label: ?array<string, mixed>, verified: ?array{verdict: string, certificate_url: string}}
	 */
	public static function public_view( int $attachment_id ): array {
		$state = self::label_state( $attachment_id );
		$test  = self::test( $attachment_id );
		$view  = array(
			'label'    => null,
			'verified' => null,
		);
		if ( null !== $state ) {
			$view['label'] = array(
				'kind'       => $state->kind->value,
				'disclosure' => Config::text( $state->kind->disclosure_key() ),
				'mark_id'    => $state->watermark->mark_id,
				'corner'     => is_string( $state->placement['corner'] ?? null ) ? $state->placement['corner'] : Placement::CORNER_DEFAULT,
				'variant'    => is_string( $state->placement['variant'] ?? null ) ? $state->placement['variant'] : 'black',
				'size'       => is_numeric( $state->placement['size'] ?? null ) ? (int) $state->placement['size'] : Placement::SIZE_DEFAULT,
				'box'        => is_array( $state->placement['box'] ?? null ) ? $state->placement['box'] : null,
				'credit_box' => is_array( $state->placement['credit_box'] ?? null ) ? $state->placement['credit_box'] : null,
			);
		}
		$verdict = CheckVerdict::of( $test );
		$bound   = ! empty( $test['file_hash'] ) && empty( $test['stale'] );
		$cert    = $test['certificate_url'] ?? null;
		if ( null !== $verdict && $bound && Certificates::label_matches( $attachment_id ) && null !== Certificates::active_id( $attachment_id ) && is_string( $cert ) && '' !== $cert ) {
			$view['verified'] = array(
				'verdict'         => $verdict->value,
				'certificate_url' => $cert,
			);
		}
		return $view;
	}
}
