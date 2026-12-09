<?php

namespace Linups\OntraportLaravel\Tests\Fakes;

use Linups\OntraportLaravel\Support\CurlClient;

/**
 * The package's real cURL client with the network and sleep() replaced: each send returns the
 * next scripted response, and waits are recorded instead of slept.
 */
class ScriptedCurlClient extends CurlClient
{
    /** @var array<int, array{0: int, 1: array<string, string>, 2: string|false, 3: ?string}> */
    private array $responses = [];

    /** @var array<int, int> */
    public array $waits = [];

    public int $sends = 0;

    /** @param array<string, string> $headers */
    public function respond(int $status, string $body, array $headers = []): self
    {
        $this->responses[] = [$status, $headers, $body, null];

        return $this;
    }

    /** A transport failure: curl_exec() returns false, status 0. */
    public function failTransport(string $curlError): self
    {
        $this->responses[] = [0, [], false, $curlError];

        return $this;
    }

    protected function execute($curlHandle, array &$headers)
    {
        if ($this->responses === []) {
            throw new \LogicException('Unexpected request (no scripted response)');
        }

        [$status, $headers, $body, $curlError] = array_shift($this->responses);
        $this->sends++;
        $this->setLastStatusCode($status);
        $this->setLastCurlError($curlError);

        return $body;
    }

    protected function wait(int $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
