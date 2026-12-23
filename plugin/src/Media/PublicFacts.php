<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Config\Config;
use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Label\Placement;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Protect\ProtectionService;
use Hypertyr\Support\Settings;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\UnisonoPassport;

final class PublicFacts {

	public const QUERY = 'fv';

	// Because the popover settings name the item group, not each line.
	private const GATES = array(
		'c2pa'               => 'origin',
		'c2pa_generator'     => 'origin',
		'source_provenance'  => 'origin',
		'issued_credentials' => 'origin',
		'result'             => 'verdict',
		'certainty'          => 'signal',
		'certificate_number' => 'certificate',
		'file_journey'       => 'verdict',
		'verdict_compass'    => 'verdict',
		'passport'           => 'verdict',
	);

	private const WITHDRAWN = 'withdrawn';

	private const NO_DOWNLOADS = array(
		'big'   => null,
		'small' => null,
	);

	public function __construct(
		private readonly Account $account,
		private readonly Certificates $certificates
	) {}

	public static function create(): self {
		return new self( Connection::effective_account(), Certificates::create() );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function for_attachment( int $attachment_id ): ?array {
		if ( ! self::can_view( $attachment_id ) ) {
			return null;
		}
		$account_items = array_values( array_filter( $this->account->popover_items(), 'is_string' ) );
		$configured    = Settings::get( 'popover_items' );
		$allowed       = is_array( $configured ) ? array_values( array_filter( $configured, 'is_string' ) ) : array();
		$shown         = array_values( array_intersect( $account_items, $allowed ) );
		// Skip flock here because public visitor reads must not contend on locks.
		$local = $this->local_facts( $attachment_id, $shown );
		if ( null === $local ) {
			return null;
		}
		[ $facts, $label, $verdict, $withdrawal ] = $local;

		$certificate = is_string( $verdict['certificate_number'] ?? null ) ? $verdict['certificate_number'] : null;
		if ( null !== $certificate && null === $withdrawal && Connection::is_usable() && 'local' !== $this->account->tier ) {
			$verdict = $this->public_certificate_items( $attachment_id, $certificate, $verdict );
		}
		$next_withdrawal = $verdict[ self::WITHDRAWN ] ?? null;
		$withdrawal      = is_array( $next_withdrawal ) ? $next_withdrawal : $withdrawal;
		unset( $verdict[ self::WITHDRAWN ] );
		$items = array();
		foreach ( array_merge( $label, $verdict ) as $name => $value ) {
			if ( in_array( self::GATES[ $name ] ?? $name, $shown, true ) && null !== $value && '' !== $value && array() !== $value ) {
				$items[ $name ] = $value;
			}
		}
		$facts['items'] = $items;
		return null === $withdrawal ? $facts : self::withdrawn( $facts, $withdrawal );
	}

	/**
	 * @param list<string> $shown
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: ?array<int|string, mixed>}|null
	 */
	private function local_facts( int $attachment_id, array $shown ): ?array {
		$state = AttachmentState::label_state( $attachment_id );
		if ( null === $state ) {
			return null;
		}
		[ $downloads, $restricted ] = self::downloads( $attachment_id );

		$popover       = Config::get()['popover'] ?? null;
		$texts         = is_array( $popover ) ? $popover : array();
		$verified_pill = $state->placement['verified_pill'] ?? null;
		$checked       = null !== $verified_pill || ! empty( $state->placement['detect'] );
		$detect_attr   = is_string( $texts['attribution_tyrdetect'] ?? null ) ? $texts['attribution_tyrdetect'] : '';
		$free_hint     = is_string( $texts['free_hint'] ?? null ) ? $texts['free_hint'] : '';
		$facts         = array(
			'kind'           => $state->kind->value,
			'verified'       => null !== $verified_pill,
			'checked'        => $checked,
			'wording'        => Placement::wording_of( $state->placement ),
			'verified_pill'  => in_array( self::GATES['result'], $shown, true ) ? $verified_pill : null,
			'attribution'    => $checked ? $detect_attr : Config::text( 'declared_by_creator' ),
			'items'          => array(),
			'downloads'      => $downloads,
			'download_names' => null === $downloads['big'] ? self::NO_DOWNLOADS : DownloadRendition::download_names( $state ),
			'credit'         => Authorship::credit( $attachment_id )?->to_array(),
			'protection'     => ProtectionMode::current()->value,
			'hint'           => $this->account->can( 'tests' ) ? '' : $free_hint,
			'render_version' => RenderVersion::get( $attachment_id ),
		);
		if ( null === $downloads['big'] && null !== $downloads['small'] ) {
			$facts['download_names']['small'] = DownloadRendition::download_names( $state )['small'];
		}
		if ( $restricted ) {
			$facts['download_restricted'] = true;
		}
		return array(
			$facts,
			$this->label_items( $attachment_id, $state->applied_at ),
			$this->verdict_items( $attachment_id ),
			self::rebuilt_withdrawal( $attachment_id ),
		);
	}

	/**
	 * @return array<int|string, mixed>|null
	 */
	private static function rebuilt_withdrawal( int $attachment_id ): ?array {
		$withdrawal = AttachmentState::test( $attachment_id )['withdrawal'] ?? null;
		return is_array( $withdrawal ) ? $withdrawal : null;
	}

	public static function facts_version(): string {
		$company = Settings::get( 'company' );
		$inputs  = array( ProtectionMode::current()->value, ProtectionService::current()['revision'] ?? '', is_string( $company ) ? $company : '' );
		return substr( hash( 'sha256', (string) wp_json_encode( $inputs ) ), 0, 12 );
	}

	/**
	 * @return array{array{big: ?string, small: ?string}, bool}
	 */
	private static function downloads( int $attachment_id ): array {
		if ( ! Authorship::downloadable( $attachment_id ) ) {
			return array( self::NO_DOWNLOADS, false );
		}
		if ( ! self::is_public( $attachment_id, require_unprotected: true ) ) {
			return array( self::NO_DOWNLOADS, true );
		}
		$downloads  = array(
			'big'   => DownloadRendition::url( $attachment_id ),
			'small' => DownloadRendition::small_url( $attachment_id ),
		);
		$restricted = null === $downloads['big'] && null !== DownloadRendition::path( $attachment_id );
		return array( $downloads, $restricted );
	}

	public static function can_view( int $attachment_id ): bool {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		$parent = wp_get_post_parent_id( $attachment_id );
		if ( post_password_required( $attachment_id ) || ( $parent && post_password_required( $parent ) ) ) {
			return false;
		}
		return self::is_public( $attachment_id, require_unprotected: false )
			|| ( current_user_can( 'edit_post', $attachment_id ) && ( ! $parent || current_user_can( 'edit_post', $parent ) ) );
	}

	// Because this public route must not reveal files or metadata that core media hides.
	public static function is_public( int $attachment_id, bool $require_unprotected = true ): bool {
		$parent = wp_get_post_parent_id( $attachment_id );
		if ( ! is_post_publicly_viewable( $attachment_id ) || ( $parent && ! is_post_publicly_viewable( $parent ) ) ) {
			return false;
		}
		// Protection rules and grants are independent of any visitor password cookie.
		return ! $require_unprotected || ( '' === get_post_field( 'post_password', $attachment_id, 'raw' )
			&& ( ! $parent || '' === get_post_field( 'post_password', $parent, 'raw' ) ) );
	}

	// Because a withdrawn Publication backs no Result, whatever the burned pill says.
	/**
	 * @param array<string, mixed>     $facts
	 * @param array<int|string, mixed> $withdrawal
	 * @return array<string, mixed>
	 */
	private static function withdrawn( array $facts, array $withdrawal ): array {
		unset( $facts['download_restricted'] );
		return array_merge(
			$facts,
			array(
				'verified'       => false,
				'checked'        => false,
				'verified_pill'  => null,
				'attribution'    => Config::text( 'declared_by_creator' ),
				'downloads'      => self::NO_DOWNLOADS,
				'download_names' => self::NO_DOWNLOADS,
				'withdrawn'      => $withdrawal,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function label_items( int $attachment_id, int $applied_at ): array {
		$provenance  = AttachmentState::provenance( $attachment_id );
		$credentials = IssuedCredentials::public_summary( $attachment_id );
		return array(
			'label'              => true,
			'c2pa'               => $provenance->c2pa_state(),
			'c2pa_generator'     => $provenance->c2pa_generator(),
			'source_provenance'  => $provenance->source_provenance(),
			'issued_credentials' => $credentials,
			'date'               => gmdate( 'c', $applied_at ),
		);
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function checked_at( array $test ): ?string {
		$finished = $test['finished_at'] ?? null;
		return is_int( $finished ) || is_numeric( $finished ) ? gmdate( 'c', (int) $finished ) : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function verdict_items( int $attachment_id ): array {
		$test        = AttachmentState::test( $attachment_id );
		$certificate = Certificates::active_id( $attachment_id ) ?? Certificates::linked_id( $attachment_id );
		$tier        = AttachmentState::result_tier( $attachment_id );
		if ( null === $tier || ! Certificates::label_matches( $attachment_id ) ) {
			return array();
		}
		return array(
			'result'             => ResultTier::Diffuse === $tier ? null : $tier->value,
			'certainty'          => $tier->certainty(),
			'tested_at'          => self::checked_at( $test ),
			'certificate'        => null === $certificate ? null : ( is_string( $test['certificate_url'] ?? null ) ? $test['certificate_url'] : '' ),
			'certificate_number' => $certificate,
			'file_journey'       => UnisonoPassport::sanitize_file_journey( $test['file_journey'] ?? null ),
			'verdict_compass'    => UnisonoPassport::sanitize_verdict_compass( $test['verdict_compass'] ?? null ),
			'passport'           => UnisonoPassport::sanitize_passport( $test['passport'] ?? null ),
		);
	}

	/**
	 * @param array<string, mixed> $items
	 * @return array<string, mixed>
	 */
	private function public_certificate_items( int $attachment_id, string $certificate, array $items ): array {
		try {
			$remote = $this->certificates->facts( $certificate );
		} catch ( ApiError ) {
			return $items;
		}
		$withdrawal = WithdrawnPills::withdrawal( $remote );
		if ( null !== $withdrawal ) {
			WithdrawnPills::queue( $attachment_id );
			return array(
				'certificate'        => $items['certificate'] ?? null,
				'certificate_number' => $certificate,
				self::WITHDRAWN      => $withdrawal,
			);
		}
		$items['qr'] = self::qr_rows( $remote );
		foreach ( UnisonoPassport::extract( $remote ) as $key => $value ) {
			if ( is_string( $key ) && null !== $value ) {
				$items[ $key ] = $value;
			}
		}
		return self::merge_remote_origin( $attachment_id, $remote, $items );
	}

	/**
	 * @param array<int|string, mixed> $remote
	 * @return list<string>|null
	 */
	private static function qr_rows( array $remote ): ?array {
		$qr_block = is_array( $remote['qr'] ?? null ) ? $remote['qr'] : null;
		$modules  = is_array( $qr_block['modules'] ?? null ) ? $qr_block['modules'] : null;
		if ( null === $modules ) {
			return null;
		}
		$rows = array();
		foreach ( $modules as $row ) {
			if ( is_string( $row ) ) {
				$rows[] = $row;
			} elseif ( is_int( $row ) || is_float( $row ) ) {
				$rows[] = (string) $row;
			}
		}
		return $rows;
	}

	/**
	 * @param array<int|string, mixed> $remote
	 * @param array<string, mixed>     $items
	 * @return array<string, mixed>
	 */
	private static function merge_remote_origin( int $attachment_id, array $remote, array $items ): array {
		$remote_origin = is_array( $remote['origin'] ?? null ) ? $remote['origin'] : null;
		$remote_c2pa   = is_array( $remote_origin['c2pa'] ?? null ) ? $remote_origin['c2pa'] : null;
		if ( null === $remote_c2pa ) {
			return $items;
		}
		$v_state = is_string( $remote_c2pa['validation_state'] ?? null ) ? $remote_c2pa['validation_state'] : '';
		if ( '' === $v_state && isset( $remote_c2pa['valid'] ) ) {
			$v_state = true === $remote_c2pa['valid'] ? 'valid' : 'invalid';
		}
		if ( '' === $v_state ) {
			return $items;
		}
		$merged                     = AttachmentState::provenance( $attachment_id )->with_validation(
			$v_state,
			is_array( $remote_c2pa['validation_codes'] ?? null ) ? $remote_c2pa['validation_codes'] : array(),
			is_string( $remote_c2pa['signer'] ?? null ) ? $remote_c2pa['signer'] : null,
			is_string( $remote_c2pa['active_generator'] ?? null ) ? $remote_c2pa['active_generator'] : ( is_string( $remote_c2pa['generator'] ?? null ) ? $remote_c2pa['generator'] : null ),
			is_numeric( $remote_c2pa['chain_length'] ?? null ) ? (int) $remote_c2pa['chain_length'] : null
		);
		$items['c2pa']              = $merged->c2pa_state();
		$items['c2pa_generator']    = $merged->c2pa_generator();
		$items['source_provenance'] = $merged->source_provenance();
		return $items;
	}
}
