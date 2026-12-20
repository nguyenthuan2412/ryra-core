<?php

namespace Ryra\Core\Contracts\Session;

/**
 * A handler that is safe when requests of the same browser run at the same time.
 *
 * Optional: with other handlers, a request that saves while another one logs out can bring the session back.
 *
 * write() must return false, and store nothing, while the id is revoked.
 */
interface ConcurrentSessionHandler extends SessionHandler
{
    /**
     * How long a revoked id stays refused: enough for the requests that are saving or on their way.
     */
    public const int REVOKED_SECONDS = 60;

    /**
     * Mark a session as active without writing its data again. False when it is gone.
     */
    public function touch(string $sessionId): bool;

    /**
     * Delete a session for good: its id can be neither read nor written for REVOKED_SECONDS.
     */
    public function revoke(string $sessionId): bool;

    public function isRevoked(string $sessionId): bool;
}
