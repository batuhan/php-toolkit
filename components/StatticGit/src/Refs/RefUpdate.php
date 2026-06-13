<?php
declare( strict_types = 1 );

namespace Stattic\Git\Refs;

final class RefUpdate {
	public function __construct(
		public readonly string $ref,
		public readonly string $oldOid,
		public readonly string $newOid
	) {
		RefName::assertValid( $ref );
	}
}
