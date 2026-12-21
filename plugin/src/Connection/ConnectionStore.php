<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

use Hypertyr\Support\Crypto;

final class ConnectionStore {

	public const OPTION = 'hypertyr_connection';

	/** @return array<string, mixed> */
	public function read(): array {
		$raw = get_option( self::OPTION, array() );
		return is_array( $raw ) ? array_filter( $raw, 'is_string', ARRAY_FILTER_USE_KEY ) : array();
	}

	/** @param array<string, mixed> $data */
	public function write( array $data ): void {
		update_option( self::OPTION, $data, false );
	}

	public function forget(): void {
		delete_option( self::OPTION );
	}

	public function key(): ?string {
		$sealed = $this->read()['key'] ?? '';
		return is_string( $sealed ) && '' !== $sealed ? Crypto::open( $sealed ) : null;
	}

	public function save_key( SiteKey $key, Account $account, ConnectionMethod $method ): void {
		$this->write(
			array(
				'key'          => Crypto::seal( $key->value ),
				'home'         => get_option( 'home' ),
				'site'         => $account->to_array(),
				'method'       => $method->value,
				'connected_at' => time(),
				'checked_at'   => time(),
			)
		);
	}
}
