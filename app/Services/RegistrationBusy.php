<?php

namespace App\Services;

use RuntimeException;

/**
 * Thrown when a section stays locked by other enrollments for too long (registration rush).
 * The student is asked to try again instead of waiting, so a PHP worker is not held for 50 s.
 */
final class RegistrationBusy extends RuntimeException
{
    /**
     * Seconds the client should wait before trying again (sent as the Retry-After header).
     */
    public const int RETRY_AFTER_SECONDS = 5;
}
