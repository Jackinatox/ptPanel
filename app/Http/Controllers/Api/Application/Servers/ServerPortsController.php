<?php

namespace Pterodactyl\Http\Controllers\Api\Application\Servers;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Services\Servers\ServerPortConfigurationService;
use Pterodactyl\Http\Controllers\Api\Application\ApplicationApiController;
use Pterodactyl\Http\Requests\Api\Application\Servers\ConfigureServerPortsRequest;

class ServerPortsController extends ApplicationApiController
{
    public function __construct(private ServerPortConfigurationService $service)
    {
        parent::__construct();
    }

    /**
     * Give a server the ports its game needs: allocations, notes and the startup variables
     * that hold the port numbers. Works while the server is still installing.
     *
     * @throws \Throwable
     */
    public function store(ConfigureServerPortsRequest $request, Server $server): array
    {
        $result = $this->service->handle(
            $server,
            (int) $request->input('count'),
            $request->boolean('consecutive'),
            array_values($request->input('ports', [])),
            $request->input('primary_notes'),
            $request->has('primary_notes'),
        );

        $server = $result['server'];

        return [
            'object' => 'server_ports',
            'attributes' => [
                'allocation_limit' => $server->allocation_limit,
                'allocations' => $server->allocations()->orderBy('port')->get()->map(fn (Allocation $a) => [
                    'id' => $a->id,
                    'ip' => $a->ip,
                    'ip_alias' => $a->ip_alias,
                    'port' => $a->port,
                    'notes' => $a->notes,
                    'is_default' => $a->id === $server->allocation_id,
                ])->all(),
                'environment' => (object) $result['environment'],
            ],
        ];
    }
}
