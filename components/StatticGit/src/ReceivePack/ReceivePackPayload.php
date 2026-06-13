<?php
declare( strict_types = 1 );

namespace Stattic\Git\ReceivePack;

final class ReceivePackPayload {
	/** @param ReceiveCommand[] $commands */
	public function __construct(
		public readonly array $commands,
		public readonly string $packBytes
	) {}

	public function hasPack(): bool {
		return $this->packBytes !== '';
	}
}
