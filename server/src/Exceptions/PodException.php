<?php

namespace Fleetbase\Solid\Exceptions;

/**
 * A pod operation that failed for a reason the user can act on.
 *
 * The message is written for the console and the code is the HTTP status the API answers with.
 * `$reason` is a stable machine-readable tag (`solid_unauthenticated` when the Solid session is
 * gone and the user has to sign in to Solid again).
 */
class PodException extends \RuntimeException
{
    public function __construct(string $message, int $status = 422, public readonly ?string $reason = null)
    {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        $status = $this->getCode();

        return $status >= 400 && $status < 600 ? $status : 422;
    }
}
