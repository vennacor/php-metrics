<?php

namespace Vennacor\Metrics\Storage;

use Predis\Client;
use Predis\Pipeline\Pipeline;
use Prometheus\Storage\Predis;
use Prometheus\Storage\RedisClients\Predis as PredisClient;

/** @internal */
final class PredisStorage extends Predis implements Storage
{
    use ReplacesGauges;

    private Client|Pipeline $client;

    public static function fromConnection(Client $client): static
    {
        $storage = new self;
        $storage->client = $client;
        $storage->redis = new PredisClient($client);

        return $storage;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string|int|float>  $args
     */
    private function script(string $lua, array $keys, array $args): mixed
    {
        return $this->client->eval($lua, count($keys), ...$keys, ...array_map(strval(...), $args));
    }

    public function pipeline(\Closure $writes): array
    {
        $client = $this->client;

        try {
            return $client->pipeline(function (Pipeline $pipe) use ($writes) {
                $this->client = $pipe;
                $writes();
            });
        } finally {
            $this->client = $client;
        }
    }
}
