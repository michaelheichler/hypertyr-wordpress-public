<?php

declare(strict_types=1);

namespace Hypertyr\Api;

final class Multipart {

	private string $boundary;
	private string $body = '';

	public function __construct() {
		$this->boundary = 'hypertyr-' . bin2hex( random_bytes( 12 ) );
	}

	public function field( string $name, string $value ): self {
		$this->body .= "--{$this->boundary}\r\nContent-Disposition: form-data; name=\"" . self::quoted( $name ) . "\"\r\n\r\n{$value}\r\n";
		return $this;
	}

	public function file( string $filename, string $contents, string $mime ): self {
		$this->body .= "--{$this->boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"" . self::quoted( $filename ) . "\"\r\nContent-Type: {$mime}\r\n\r\n{$contents}\r\n";
		return $this;
	}

	public function content_type(): string {
		return 'multipart/form-data; boundary=' . $this->boundary;
	}

	public function body(): string {
		return $this->body . "--{$this->boundary}--\r\n";
	}

	private static function quoted( string $value ): string {
		return str_replace( array( '"', "\r", "\n" ), array( '%22', '', '' ), $value );
	}
}
