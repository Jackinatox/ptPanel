<?php

namespace Pterodactyl\Tests\Integration\Api\Application\Servers;

use Illuminate\Http\Response;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\ServerVariable;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Services\Servers\ServerPortConfigurationService;
use Pterodactyl\Exceptions\Service\Allocation\NoFreePortsAvailableException;
use Pterodactyl\Tests\Integration\Api\Application\ApplicationApiIntegrationTestCase;

class ServerPortsControllerTest extends ApplicationApiIntegrationTestCase
{
    private const IP = '10.0.0.1';

    /**
     * Creates a server whose primary allocation is on self::IP at the given port.
     */
    private function server(int $primaryPort, array $attributes = []): Server
    {
        $node = \Pterodactyl\Models\Node::factory()->create([
            'location_id' => \Pterodactyl\Models\Location::factory()->create()->id,
        ]);

        $primary = Allocation::factory()->create(['node_id' => $node->id, 'ip' => self::IP, 'port' => $primaryPort]);

        return $this->createServerModel(array_merge(['node_id' => $node->id, 'allocation_id' => $primary->id], $attributes));
    }

    private function free(Server $server, int ...$ports): void
    {
        foreach ($ports as $port) {
            Allocation::factory()->create(['node_id' => $server->node_id, 'ip' => self::IP, 'port' => $port]);
        }
    }

    private function expectSync(int $times = 1): void
    {
        $repository = \Mockery::mock(DaemonServerRepository::class);
        $this->app->instance(DaemonServerRepository::class, $repository);

        $repository->expects('setServer')->times($times)->andReturnSelf();
        $repository->expects('sync')->times($times)->andReturnUndefined();
    }

    private function ports(Server $server): array
    {
        return Allocation::query()->where('server_id', $server->id)->orderBy('port')->pluck('port')->all();
    }

    /**
     * Works while the server is installing, which is when the client API answers with a 409.
     */
    public function testPortsAreAssignedLabelledAndWrittenToTheEnvironmentWhileInstalling()
    {
        $server = $this->server(25565, ['status' => Server::STATUS_INSTALLING, 'allocation_limit' => 1]);
        $this->free($server, 30000);
        EggVariable::factory()->create(['egg_id' => $server->egg_id, 'env_variable' => 'RELIABLE_PORT']);
        $this->expectSync();

        $this->postJson("/api/application/servers/$server->id/ports", [
            'count' => 2,
            'primary_notes' => 'Primary Game Port',
            'ports' => [['notes' => 'Reliable Port', 'env_variable' => 'RELIABLE_PORT']],
        ])
            ->assertOk()
            ->assertJsonPath('object', 'server_ports')
            ->assertJsonPath('attributes.allocation_limit', 2)
            ->assertJsonPath('attributes.environment.RELIABLE_PORT', '30000')
            ->assertJsonPath('attributes.allocations.0.port', 25565)
            ->assertJsonPath('attributes.allocations.0.is_default', true)
            ->assertJsonPath('attributes.allocations.0.notes', 'Primary Game Port')
            ->assertJsonPath('attributes.allocations.1.port', 30000)
            ->assertJsonPath('attributes.allocations.1.notes', 'Reliable Port');

        $variable = EggVariable::query()->where('egg_id', $server->egg_id)->where('env_variable', 'RELIABLE_PORT')->firstOrFail();
        $this->assertSame('30000', ServerVariable::query()
            ->where('server_id', $server->id)->where('variable_id', $variable->id)->value('variable_value'));
    }

    /**
     * Extra ports the tier allows are kept, and labels from a previous game are cleared.
     */
    public function testExistingExtraPortsAreKeptAndStaleNotesAreCleared()
    {
        $server = $this->server(25565, ['allocation_limit' => 3]);
        Allocation::factory()->create(['node_id' => $server->node_id, 'ip' => self::IP, 'port' => 26000, 'server_id' => $server->id, 'notes' => 'Old Game Port']);
        Allocation::factory()->create(['node_id' => $server->node_id, 'ip' => self::IP, 'port' => 27000, 'server_id' => $server->id]);
        $this->expectSync();

        $this->postJson("/api/application/servers/$server->id/ports", ['count' => 1])
            ->assertOk()
            ->assertJsonPath('attributes.allocation_limit', 3)
            ->assertJsonPath('attributes.allocations.1.notes', null);

        $this->assertSame([25565, 26000, 27000], $this->ports($server));
    }

    /**
     * If primary + 1 is free it is added and the primary port stays the same.
     */
    public function testConsecutivePortIsAddedNextToTheCurrentPrimary()
    {
        $server = $this->server(2456);
        $this->free($server, 2457, 5000);
        $this->expectSync();

        $this->postJson("/api/application/servers/$server->id/ports", ['count' => 2, 'consecutive' => true])->assertOk();

        $this->assertSame([2456, 2457], $this->ports($server));
        $this->assertSame(2456, $server->refresh()->allocation->port);
    }

    /**
     * If primary + 1 is taken the server moves to the lowest free pair, gives up its old
     * primary and keeps the same number of ports.
     */
    public function testServerMovesToAFreeConsecutivePairWhenTheNextPortIsTaken()
    {
        $server = $this->server(2456);
        $other = $this->createServerModel(['node_id' => $server->node_id]);
        Allocation::factory()->create(['node_id' => $server->node_id, 'ip' => self::IP, 'port' => 2457, 'server_id' => $other->id]);
        Allocation::factory()->create(['node_id' => $server->node_id, 'ip' => self::IP, 'port' => 4000, 'server_id' => $server->id]);
        $this->free($server, 3000, 3002, 3003, 3004);
        $this->expectSync();

        $this->postJson("/api/application/servers/$server->id/ports", [
            'count' => 2,
            'consecutive' => true,
            'ports' => [['notes' => 'Reliable Valheim port']],
        ])
            ->assertOk()
            ->assertJsonPath('attributes.allocations.0.port', 3002)
            ->assertJsonPath('attributes.allocations.0.is_default', true)
            ->assertJsonPath('attributes.allocations.1.port', 3003)
            ->assertJsonPath('attributes.allocations.1.notes', 'Reliable Valheim port');

        $this->assertSame([3002, 3003], $this->ports($server));
        $this->assertNull(Allocation::query()->where('ip', self::IP)->where('port', 2456)->value('server_id'));
    }

    /**
     * The panel's exception handler rolls back every open transaction when it renders an error,
     * including the test's own, so rollback is checked by calling the service directly.
     */
    public function testNothingChangesWhenThereAreNotEnoughFreePorts()
    {
        $server = $this->server(25565, ['allocation_limit' => 1]);
        $this->free($server, 30000);
        $this->expectSync(0);

        try {
            $this->app->make(ServerPortConfigurationService::class)->handle($server, 3);
            $this->fail('Expected a NoFreePortsAvailableException.');
        } catch (NoFreePortsAvailableException $exception) {
            $this->assertStringContainsString('has 1 free ports on 10.0.0.1', $exception->getMessage());
            $this->assertStringContainsString('needs 2 more to reach 3', $exception->getMessage());
        }

        $this->assertSame([25565], $this->ports($server));
        $this->assertSame(1, $server->refresh()->allocation_limit);
    }

    public function testNothingChangesWhenAnEnvironmentVariableDoesNotExistOnTheEgg()
    {
        $server = $this->server(25565);
        $this->free($server, 30000);
        $this->expectSync(0);

        try {
            $this->app->make(ServerPortConfigurationService::class)
                ->handle($server, 2, false, [['env_variable' => 'DOES_NOT_EXIST']]);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ports.0.env_variable', $exception->errors());
        }

        $this->assertSame([25565], $this->ports($server));
    }

    /**
     * A node that is out of ports is an infrastructure problem, not a bad request.
     */
    public function testMissingPortsAreReportedAsServiceUnavailable()
    {
        $server = $this->server(25565);
        $this->expectSync(0);

        $this->postJson("/api/application/servers/$server->id/ports", ['count' => 3])
            ->assertStatus(Response::HTTP_SERVICE_UNAVAILABLE)
            ->assertJsonPath('errors.0.code', 'NoFreePortsAvailableException')
            ->assertJsonPath('errors.0.status', '503')
            ->assertJsonPath('errors.0.detail', sprintf(
                'Node "%s" (id %d) has 0 free ports on 10.0.0.1, but server %s needs 2 more to reach 3.',
                $server->node->name,
                $server->node_id,
                $server->uuidShort,
            ));
    }

    public function testMissingConsecutivePortsAreReportedAsServiceUnavailable()
    {
        $server = $this->server(2456);
        $this->free($server, 3000, 3002);
        $this->expectSync(0);

        $this->postJson("/api/application/servers/$server->id/ports", ['count' => 2, 'consecutive' => true])
            ->assertStatus(Response::HTTP_SERVICE_UNAVAILABLE)
            ->assertJsonPath('errors.0.code', 'NoFreePortsAvailableException')
            ->assertJsonPath('errors.0.detail', sprintf(
                'Node "%s" (id %d) has no two consecutive free ports on 10.0.0.1 (port 2457 next to the current primary is not free, 2 free ports in total), so server %s cannot get consecutive ports.',
                $server->node->name,
                $server->node_id,
                $server->uuidShort,
            ));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRequestDataProvider')]
    public function testRequestIsValidated(array $body)
    {
        $server = $this->server(25565);
        $this->expectSync(0);

        $this->postJson("/api/application/servers/$server->id/ports", $body)
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function invalidRequestDataProvider(): array
    {
        return [
            'missing count' => [[]],
            'consecutive with one port' => [['count' => 1, 'consecutive' => true]],
            'more labels than secondaries' => [['count' => 1, 'ports' => [['notes' => 'x']]]],
            'duplicate variables' => [['count' => 3, 'ports' => [['env_variable' => 'A'], ['env_variable' => 'A']]]],
        ];
    }
}
