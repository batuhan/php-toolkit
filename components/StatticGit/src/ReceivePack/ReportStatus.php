<?php
declare( strict_types = 1 );

namespace Stattic\Git\ReceivePack;

use InvalidArgumentException;
use Stattic\Git\Protocol\PktLine;

final class ReportStatus {
	public const REPORT_STATUS = 'report-status';
	public const REPORT_STATUS_V2 = 'report-status-v2';

	/** @param array<string,string|null> $refStatuses */
	public function encode( bool $unpackOk, array $refStatuses, string $format = self::REPORT_STATUS ): string {
		if ( ! in_array( $format, [ self::REPORT_STATUS, self::REPORT_STATUS_V2 ], true ) ) {
			throw new InvalidArgumentException( 'git_receive_report_status_format_invalid:' . $format );
		}

		$out = PktLine::encode( $unpackOk ? "unpack ok\n" : "unpack error\n" );
		foreach ( $refStatuses as $ref => $message ) {
			$out .= PktLine::encode( $message === null ? "ok {$ref}\n" : "ng {$ref} {$message}\n" );
		}
		return $out . PktLine::flush();
	}

	/**
	 * @param ReceiveCommand[] $commands
	 * @param array<string,string|null> $refStatuses
	 */
	public function encodeForCommands( array $commands, bool $unpackOk, array $refStatuses ): string {
		$status = $this->encode( $unpackOk, $refStatuses, $this->formatForCommands( $commands ) );
		if ( ! $this->usesSideband( $commands ) ) {
			return $status;
		}

		$out = '';
		foreach ( str_split( $status, 65515 ) as $chunk ) {
			$out .= PktLine::encode( "\1" . $chunk );
		}
		return $out . PktLine::flush();
	}

	/** @param ReceiveCommand[] $commands */
	public function formatForCommands( array $commands ): string {
		foreach ( $commands as $command ) {
			if ( in_array( self::REPORT_STATUS_V2, $command->capabilities, true ) ) {
				return self::REPORT_STATUS_V2;
			}
			if ( in_array( self::REPORT_STATUS, $command->capabilities, true ) ) {
				return self::REPORT_STATUS;
			}
		}

		return self::REPORT_STATUS;
	}

	/** @param ReceiveCommand[] $commands */
	private function usesSideband( array $commands ): bool {
		foreach ( $commands as $command ) {
			if ( in_array( 'side-band-64k', $command->capabilities, true ) ) {
				return true;
			}
		}

		return false;
	}
}
