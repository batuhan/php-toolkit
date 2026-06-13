<?php
declare( strict_types = 1 );

namespace Stattic\Git\Refs;

final class RefTransaction {
	/** @param RefUpdate[] $updates */
	public function __construct(
		private readonly FileRefStore $store,
		private readonly array $updates
	) {}

	public function commit(): void {
		$this->store->applyTransaction( $this->updates );
	}
}
