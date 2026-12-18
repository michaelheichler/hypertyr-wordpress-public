<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

// Because the option never autoloads, ordinary page loads never read the log.
/**
 * @phpstan-import-type Record from FailureRecord
 * @phpstan-type Stored array{records: list<Record>, attempted_at: int}
 */
final class ErrorLog {

	public const OPTION      = 'hypertyr_error_log';
	public const MAX_RECORDS = 50;
	public const MAX_AGE     = 7 * DAY_IN_SECONDS;

	/** @param Record $record */
	public static function add( array $record, int $now = 0 ): void {
		$stored  = self::stored( $now );
		$records = $stored['records'];
		$last    = array_key_last( $records );
		if ( null !== $last && FailureRecord::repeats( $records[ $last ], $record ) ) {
			$record['attempts']  = min( 1000, $records[ $last ]['attempts'] + $record['attempts'] );
			$record['local_ref'] = $records[ $last ]['local_ref'];
			array_pop( $records );
		}
		$records[]         = $record;
		$stored['records'] = array_slice( $records, -self::MAX_RECORDS );
		self::save( $stored );
	}

	/** @return list<Record> */
	public static function records( int $now = 0 ): array {
		return self::stored( $now )['records'];
	}

	public static function count( int $now = 0 ): int {
		return count( self::records( $now ) );
	}

	/** @param list<string> $local_refs */
	public static function forget( array $local_refs ): void {
		$stored            = self::stored();
		$stored['records'] = array_values(
			array_filter(
				$stored['records'],
				static fn ( array $record ): bool => ! in_array( $record['local_ref'], $local_refs, true )
			)
		);
		self::save( $stored );
	}

	public static function attempted_at(): int {
		return self::stored()['attempted_at'];
	}

	public static function mark_attempt( int $now = 0 ): void {
		$stored                 = self::stored( $now );
		$stored['attempted_at'] = $now > 0 ? $now : time();
		self::save( $stored );
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/** @return Stored */
	private static function stored( int $now = 0 ): array {
		$raw     = get_option( self::OPTION, array() );
		$raw     = is_array( $raw ) ? $raw : array();
		$oldest  = ( $now > 0 ? $now : time() ) - self::MAX_AGE;
		$records = array();
		foreach ( is_array( $raw['records'] ?? null ) ? $raw['records'] : array() as $entry ) {
			$record = is_array( $entry ) ? FailureRecord::clean( $entry ) : null;
			if ( null !== $record && FailureRecord::logged_at( $record ) >= $oldest ) {
				$records[] = $record;
			}
		}
		return array(
			'records'      => array_slice( $records, -self::MAX_RECORDS ),
			'attempted_at' => is_int( $raw['attempted_at'] ?? null ) ? $raw['attempted_at'] : 0,
		);
	}

	/** @param Stored $stored */
	private static function save( array $stored ): void {
		if ( array() === $stored['records'] && 0 === $stored['attempted_at'] ) {
			self::clear();
			return;
		}
		update_option( self::OPTION, $stored, false );
	}
}
