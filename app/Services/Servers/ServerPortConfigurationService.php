<?php

namespace Pterodactyl\Services\Servers;

use Pterodactyl\Models\Server;
use Illuminate\Support\Collection;
use Pterodactyl\Models\Allocation;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\ServerVariable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Service\Allocation\NoFreePortsAvailableException;

/**
 * Gives a server the port layout its game needs, in a single locked transaction.
 *
 * Unlike the client API this is not blocked while the server is installing, and because the
 * free allocations are read with FOR UPDATE, two servers configured at the same time can never
 * be handed the same port.
 */
class ServerPortConfigurationService
{
    public function __construct(
        private ConnectionInterface $connection,
        private DaemonServerRepository $daemonServerRepository,
    ) {
    }

    /**
     * @param int $count total allocations the server needs, including its primary
     * @param bool $consecutive whether the first secondary port must be primary port + 1
     * @param array{notes?: string|null, env_variable?: string|null}[] $ports labels for the
     *                                                                        secondary allocations, in order
     * @param bool $setPrimaryNotes whether $primaryNotes should be applied (null clears the notes)
     *
     * @return array{server: Server, environment: array<string, string>}
     *
     * @throws \Throwable
     */
    public function handle(
        Server $server,
        int $count,
        bool $consecutive = false,
        array $ports = [],
        ?string $primaryNotes = null,
        bool $setPrimaryNotes = false,
    ): array {
        $environment = [];

        /** @var Server $server */
        $server = $this->connection->transaction(function () use ($server, $count, $consecutive, $ports, $primaryNotes, $setPrimaryNotes, &$environment) {
            // Locking the server serialises concurrent calls for the same server.
            /** @var Server $server */
            $server = Server::query()->lockForUpdate()->findOrFail($server->id);

            /** @var Allocation $primary */
            $primary = Allocation::query()->lockForUpdate()->findOrFail($server->allocation_id);

            $owned = Allocation::query()
                ->where('server_id', $server->id)
                ->orderBy('port')
                ->lockForUpdate()
                ->get();

            // Free ports on the primary's IP, locked until this transaction commits.
            $free = Allocation::query()
                ->where('node_id', $server->node_id)
                ->where('ip', $primary->ip)
                ->whereNull('server_id')
                ->orderBy('port')
                ->lockForUpdate()
                ->get()
                ->keyBy('port');

            // Never shrink a server below what it already had (extra ports from its tier).
            $target = max($count, $owned->count());
            $claim = new Collection();
            $release = new Collection();

            if ($consecutive && !$owned->contains(fn (Allocation $a) => $a->port === $primary->port + 1)) {
                if ($next = $free->get($primary->port + 1)) {
                    // The port right after the primary is free: keep the primary, add it.
                    $claim->push($next);
                    $free->forget($next->port);
                } else {
                    // Move to the lowest free pair and give up the old primary.
                    $base = $free->first(fn (Allocation $a) => $free->has($a->port + 1));
                    if (!$base) {
                        throw new NoFreePortsAvailableException(sprintf('Node %s has no two consecutive free ports on %s (port %d next to the current primary is not free, %d free ports in total), so server %s cannot get consecutive ports.', $this->describeNode($server), $primary->ip, $primary->port + 1, $free->count(), $server->uuidShort));
                    }

                    $pairNext = $free->get($base->port + 1);
                    $claim->push($base, $pairNext);
                    $free->forget([$base->port, $pairNext->port]);
                    $release->push($primary);

                    $server->allocation_id = $base->id;
                    $primary = $base;
                }
            }

            // Top up with random free ports, like the client API's auto-assign does.
            $missing = $target - ($owned->count() - $release->count() + $claim->count());
            if ($missing > $free->count()) {
                throw new NoFreePortsAvailableException(sprintf('Node %s has %d free ports on %s, but server %s needs %d more to reach %d.', $this->describeNode($server), $free->count(), $primary->ip, $server->uuidShort, $missing, $target));
            }
            if ($missing > 0) {
                $claim = $claim->merge($free->shuffle()->take($missing));
            }

            $isProtected = fn (Allocation $a) => $a->id === $primary->id
                || ($consecutive && $a->port === $primary->port + 1);

            // A consecutive move adds one more port than it gives up; hand back a surplus extra
            // so the server keeps the number of ports it had.
            $surplus = $owned->count() - $release->count() + $claim->count() - $target;
            if ($surplus > 0) {
                $release = $release->merge(
                    $owned->reject(fn (Allocation $a) => $isProtected($a) || $release->contains('id', $a->id))
                        ->sortByDesc('port')
                        ->take($surplus)
                );
            }

            if ($release->isNotEmpty()) {
                Allocation::query()->whereIn('id', $release->pluck('id'))->update(['server_id' => null, 'notes' => null]);
            }
            if ($claim->isNotEmpty()) {
                Allocation::query()->whereIn('id', $claim->pluck('id'))->update(['server_id' => $server->id, 'notes' => null]);
            }

            if ($server->allocation_limit !== null && $server->allocation_limit < $count) {
                $server->allocation_limit = $count;
            }
            $server->saveOrFail();

            // Label the ports: the primary, then the secondaries in order (primary + 1 first
            // for consecutive layouts). Unlabelled secondaries are cleared so a previous game's
            // labels do not linger.
            $allocations = Allocation::query()->where('server_id', $server->id)->orderBy('port')->get();
            $secondaries = $allocations->reject(fn (Allocation $a) => $a->id === $primary->id)
                ->sortBy(fn (Allocation $a) => [$consecutive && $a->port === $primary->port + 1 ? 0 : 1, $a->port])
                ->values();

            if ($setPrimaryNotes) {
                Allocation::query()->whereKey($primary->id)->update(['notes' => $primaryNotes]);
            }

            foreach ($secondaries as $index => $allocation) {
                $port = $ports[$index] ?? [];
                Allocation::query()->whereKey($allocation->id)->update(['notes' => $port['notes'] ?? null]);

                if (!empty($port['env_variable'])) {
                    $this->setVariable($server, $index, $port['env_variable'], (string) $allocation->port);
                    $environment[$port['env_variable']] = (string) $allocation->port;
                }
            }

            return $server->refresh();
        }, 3);

        // Wings re-fetches the configuration and recreates the container on every start, so a
        // failed sync only delays the change; log it like BuildModificationService does.
        try {
            $this->daemonServerRepository->setServer($server)->sync();
        } catch (DaemonConnectionException $exception) {
            Log::warning($exception, ['server_id' => $server->id]);
        }

        return ['server' => $server, 'environment' => $environment];
    }

    private function describeNode(Server $server): string
    {
        return sprintf('"%s" (id %d)', $server->node->name, $server->node_id);
    }

    /**
     * Sets an egg variable for the server. This is an admin action, so variables that users
     * cannot edit are allowed, but the variable has to exist on the server's egg.
     *
     * @throws ValidationException
     */
    private function setVariable(Server $server, int $index, string $name, string $value): void
    {
        $variable = EggVariable::query()
            ->where('egg_id', $server->egg_id)
            ->where('env_variable', $name)
            ->first();

        if (!$variable) {
            throw ValidationException::withMessages(["ports.$index.env_variable" => "The server's egg has no variable named $name."]);
        }

        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $variable->id],
            ['variable_value' => $value],
        );
    }
}
