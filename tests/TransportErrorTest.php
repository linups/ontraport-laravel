<?php

namespace Linups\OntraportLaravel\Tests;

use Linups\OntraportLaravel\Exceptions\OntraportException;
use Linups\OntraportLaravel\Ontraport;
use Linups\OntraportLaravel\Support\CurlClient;
use Linups\OntraportLaravel\Tests\Fakes\ScriptedCurlClient;

/**
 * Failed calls record the HTTP status and cURL error of the last request, so an empty
 * response (timeout, connection error, 5xx, 429) can be told apart.
 */
class TransportErrorTest extends TestCase
{
    public function test_empty_response_records_http_status(): void
    {
        [$ontraport, $http] = $this->ontraport();
        $http->statusCode = 502;
        $http->queue('');

        $e = $this->catchFailure(fn () => $ontraport->addUser(['email' => 'a@b.c']));

        $this->assertSame(502, $e->getContext()['httpStatus']);
        $this->assertNull($e->getContext()['curlError']);
        $this->assertStringContainsString('[httpStatus] => 502', $e->getMessage());
        // The new keys come after the existing ones, so the old message layout is unchanged.
        $this->assertStringStartsWith("<pre>Array\n(\n    [name] => addUser\n", $e->getMessage());
        $this->assertSame(
            ['name', 'postData', 'rawResponse', 'response', 'requestParams', 'mergedParams', 'httpStatus', 'curlError'],
            array_keys($e->getContext()),
        );
    }

    public function test_transport_failure_records_curl_error(): void
    {
        $ontraport = new Ontraport();
        $client = (new ScriptedCurlClient())->failTransport('cURL error 28: Operation timed out after 60000 milliseconds');
        $this->sdkClient($ontraport)->setHttpClient($client);

        $e = $this->catchFailure(fn () => $ontraport->addUser(['email' => 'a@b.c']));

        $this->assertSame(0, $e->getContext()['httpStatus']);
        $this->assertSame('cURL error 28: Operation timed out after 60000 milliseconds', $e->getContext()['curlError']);
        $this->assertFalse($e->getContext()['rawResponse']);
        $this->assertStringContainsString('[curlError] => cURL error 28: Operation timed out', $e->getMessage());
    }

    public function test_other_failing_methods_record_transport_details_too(): void
    {
        [$ontraport, $http] = $this->ontraport();
        $http->statusCode = 500;
        $http->queue('');

        $e = $this->catchFailure(fn () => $ontraport->getUserList());

        $this->assertSame('getUserList', $e->getMethodName());
        $this->assertSame(500, $e->getContext()['httpStatus']);
    }

    public function test_curl_client_records_connection_error(): void
    {
        $client = new CurlClient();
        $client->setExtraOpt(CURLOPT_CONNECTTIMEOUT, 5);

        // Nothing listens on port 1.
        $result = $client->httpRequest([], 'http://127.0.0.1:1/', 'get', [], []);

        $this->assertFalse($result);
        $this->assertSame(0, $client->getLastStatusCode());
        $this->assertStringStartsWith('cURL error 7: ', $client->getLastCurlError());
    }

    public function test_successful_response_has_no_curl_error(): void
    {
        $client = (new ScriptedCurlClient())
            ->failTransport('cURL error 7: Failed to connect')
            ->respond(200, '{"code":0}');

        $client->httpRequest([], 'https://api.ontraport.com/1/objects', 'get', [], []);
        $this->assertSame('cURL error 7: Failed to connect', $client->getLastCurlError());

        $client->httpRequest([], 'https://api.ontraport.com/1/objects', 'get', [], []);
        $this->assertNull($client->getLastCurlError());
    }

    private function catchFailure(callable $call): OntraportException
    {
        try {
            $call();
        } catch (OntraportException $e) {
            return $e;
        }

        $this->fail('OntraportException expected');
    }
}
