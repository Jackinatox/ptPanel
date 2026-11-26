<?php

namespace Pterodactyl\Exceptions\Service\Allocation;

use Illuminate\Http\Response;
use Pterodactyl\Exceptions\DisplayException;

/**
 * The server's node cannot supply the ports that were asked for. The request itself is valid,
 * the infrastructure just cannot serve it right now, so this is a 503 rather than the 400 that
 * DisplayException uses by default.
 */
class NoFreePortsAvailableException extends DisplayException
{
    public function getStatusCode(): int
    {
        return Response::HTTP_SERVICE_UNAVAILABLE;
    }
}
