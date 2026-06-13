<?php

namespace WordPress\PhpGitServer;

class RefUpdateError extends ApiError {
	public $status;
	public $reason;
	public $ref_update;

	public function __construct( $message, $status, $reason, $ref_update = array() ) {
		parent::__construct( $message, 409, array( 'ref_update' => $ref_update ) );
		$this->status     = $status;
		$this->reason     = $reason;
		$this->ref_update = $ref_update;
	}
}
