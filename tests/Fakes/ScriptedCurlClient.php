<?php

namespace Linups\OntraportLaravel\Tests\Fakes;

use Linups\OntraportLaravel\Support\CurlClient;

/**
 * The package's real cURL client with the network and sleep() replaced: each send returns the
 * next scripted response, and waits are recorded instead of slept.
 */
class ScriptedCurlClient extends CurlClient
{
    /** @var array<int, array{0: int, 1: array<string, string>, 2: string}> */
    private array $responses = [];

    /** @var array<int, int> */
    public array $waits = [];

    public int $sends = 0;

    /** @param array<string, string> $headers */
    public function respond(int $status, string $body, array $headers = []): self
    {
        $this->responses[] = [$status, $headers, $body];

        return $this;
    }

    protected function execute($curlHandle, array &$headers)
    {
        if ($this->responses === []) {
            throw new \LogicException('Unexpected request (no scripted response)');
        }

        [$status, $headers, $body] = array_shift($this->responses);
        $this->sends++;
        $this->setLastStatusCode($status);

        return $body;
    }

    protected function wait(int $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
