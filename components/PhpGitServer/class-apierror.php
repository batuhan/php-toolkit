<?php

namespace WordPress\PhpGitServer;

class ApiError extends PhpGitServerException {
	public $status_code;
	public $payload;

	public function __construct( $message, $status_code = 500, $payload = array() ) {
		parent::__construct( $message, $status_code );
		$this->status_code = $status_code;
		$this->payload      = $payload;
	}
}
