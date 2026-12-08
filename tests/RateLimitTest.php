<?php

namespace Linups\OntraportLaravel\Tests;

use Linups\OntraportLaravel\Exceptions\OntraportException;
use Linups\OntraportLaravel\Ontraport;
use Linups\OntraportLaravel\Support\CurlClient;
use Linups\OntraportLaravel\Tests\Fakes\ScriptedCurlClient;
use OntraportAPI\Exceptions\HttpMethodException;
use OntraportAPI\Exceptions\RequiredParamsException;
use OntraportAPI\Exceptions\TypeException;

/**
 * v1.3.1: HTTP 429 handling. The upstream SDK crashed with "Undefined array key x-rate-limit-reset".
 */
class RateLimitTest extends TestCase
{
    private const URL = 'https://api.ontraport.com/1/objects/tag';

    private const TOO_MANY = '{"message":"Too many requests"}';

    protected function setUp(): void
    {
        parent::setUp();

        // Laravel turns warnings into ErrorException; do the same so a missing-key read fails the test.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        parent::tearDown();
    }

    public function test_ontraport_uses_the_package_client_with_credentials(): void
    {
        config(['ontraport.app_id' => 'cfg-id', 'ontraport.app_key' => 'cfg-key']);

        $client = $this->sdkClient(new Ontraport())->getHttpClient();

        $this->assertInstanceOf(CurlClient::class, $client);
        $this->assertInstanceOf(\OntraportAPI\CurlClient::class, $client);
        $this->assertSame('Api-key: cfg-key', $client->getRequestHeaders()['Api-key']);
        $this->assertSame('Api-Appid: cfg-id', $client->getRequestHeaders()['Api-Appid']);
    }

    public function test_429_without_reset_header_is_retried_instead_of_crashing(): void
    {
        $client = (new ScriptedCurlClient())
            ->respond(429, self::TOO_MANY)
            ->respond(200, '{"code":0}');

        $result = $client->httpRequest(['objectID' => 0], self::URL, 'delete', ['objectID'], []);

        $this->assertSame('{"code":0}', $result);
        $this->assertSame(200, $client->getLastStatusCode());
        $this->assertSame([1], $client->waits);
        $this->assertSame(2, $client->sends);
    }

    public function test_reset_header_sets_the_wait(): void
    {
        $client = (new ScriptedCurlClient())
            ->respond(429, self::TOO_MANY, ['x-rate-limit-reset' => '3'])
            ->respond(200, '{"code":0}');

        $client->httpRequest([], self::URL, 'get', [], []);

        $this->assertSame([3], $client->waits);
    }

    public function test_retry_after_header_is_used_when_reset_header_is_missing(): void
    {
        $client = (new ScriptedCurlClient())
            ->respond(429, self::TOO_MANY, ['retry-after' => '5'])
            ->respond(200, '{"code":0}');

        $client->httpRequest([], self::URL, 'get', [], []);

        $this->assertSame([5], $client->waits);
    }

    public function test_wait_is_clamped_and_garbage_falls_back_to_backoff(): void
    {
        $client = (new ScriptedCurlClient())
            ->respond(429, self::TOO_MANY, ['x-rate-limit-reset' => '3600'])
            ->respond(429, self::TOO_MANY, ['x-rate-limit-reset' => '0'])
            ->respond(429, self::TOO_MANY, ['x-rate-limit-reset' => 'soon'])
            ->respond(200, '{"code":0}');

        $client->httpRequest([], self::URL, 'get', [], []);

        $this->assertSame([CurlClient::MAX_WAIT, 1, 4], $client->waits);
    }

    public function test_persistent_429_gives_up_after_max_retries(): void
    {
        $client = new ScriptedCurlClient();
        for ($i = 0; $i <= CurlClient::MAX_RETRIES; $i++) {
            $client->respond(429, self::TOO_MANY);
        }

        $result = $client->httpRequest([], self::URL, 'get', [], []);

        $this->assertSame(self::TOO_MANY, $result);
        $this->assertSame(429, $client->getLastStatusCode());
        $this->assertSame([1, 2, 4], $client->waits);
        $this->assertSame(CurlClient::MAX_RETRIES + 1, $client->sends);
    }

    public function test_package_method_throws_ontraport_exception_when_still_rate_limited(): void
    {
        $ontraport = new Ontraport();
        $client = new ScriptedCurlClient();
        // The contact lookup and the addUser() fallback both stay rate-limited on every attempt.
        for ($i = 0; $i < 2 * (CurlClient::MAX_RETRIES + 1); $i++) {
            $client->respond(429, self::TOO_MANY);
        }
        $this->sdkClient($ontraport)->setHttpClient($client);

        $this->expectException(OntraportException::class);

        $ontraport->removeTagsByEmail('jane@example.com', [1]);
    }

    public function test_content_type_header_is_cleared_after_the_request(): void
    {
        $client = (new ScriptedCurlClient())->respond(200, '{"code":0}');

        $client->httpRequest(['a' => 1], self::URL, 'post', [], ['headers' => ['Content-Type' => 'application/json']]);

        $this->assertArrayNotHasKey('Content-Type', $client->getRequestHeaders());
    }

    public function test_validation_matches_the_sdk(): void
    {
        $client = new ScriptedCurlClient();

        try {
            $client->httpRequest([], self::URL, 'patch', [], []);
            $this->fail('Expected HttpMethodException');
        } catch (HttpMethodException) {
        }

        try {
            $client->httpRequest('raw', self::URL, 'get', [], []);
            $this->fail('Expected TypeException');
        } catch (TypeException) {
        }

        try {
            $client->httpRequest(['objectID' => 0], self::URL, 'delete', ['objectID', 'ids'], []);
            $this->fail('Expected RequiredParamsException');
        } catch (RequiredParamsException $e) {
            $this->assertStringContainsString('ids', $e->getMessage());
        }

        // group_ids stands in for ids, as in the SDK.
        $client->respond(200, '{"code":0}');
        $this->assertSame('{"code":0}', $client->httpRequest(['group_ids' => [1]], self::URL, 'delete', ['ids'], []));
        $this->assertSame(0, count($client->waits));
    }
}
