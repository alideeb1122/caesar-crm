<?php

namespace App\Argo;

use RuntimeException;

/**
 * A mail step that did not complete, with a safe code only. uncertain is true when the step may have taken effect (the
 * server may hold the message); otherwise it certainly did not. The message never contains an address, a password, a
 * server reply or message content.
 */
final class ArgoMailFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $uncertain = false)
    {
        parent::__construct($reason);
    }
}
