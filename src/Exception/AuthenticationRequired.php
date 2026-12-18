<?php

namespace App\Common\Exception;

use RuntimeException;

/** An expected missing browser login, handled as a sign-in prompt rather than a system failure. */
final class AuthenticationRequired extends RuntimeException {

	/** Shared warning for expired logins, revoked sessions and protected browser actions without a login. */
	public const ALERT = [
		'icon' => 'lock-alt',
		'title' => 'Login required',
		'message' => 'Your session has ended. Please log in again.',
		'log' => false,
	];

	/** @var array<string,mixed>|null Explicit host-supplied view route; rejected action inputs are never replayed. */
	public readonly ?array $return_to;

	/** Create an expected authentication failure with an optional safe return route and no error logging. */
	public function __construct(?array $return_to = NULL)
	{
		$this->return_to = $return_to;
		parent::__construct(self::ALERT['message'], 401);
	}
}
