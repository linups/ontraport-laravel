<?php

namespace Linups\OntraportLaravel\Support;

use OntraportAPI\CurlClient as SdkCurlClient;
use OntraportAPI\Exceptions\HttpMethodException;
use OntraportAPI\Exceptions\RequiredParamsException;
use OntraportAPI\Exceptions\TypeException;

/**
 * Drop-in replacement for the SDK's cURL client (ontraport/sdk-php 1.3).
 *
 * Requests are built and validated exactly like upstream. The differences are in rate-limit handling:
 * - upstream reads `$headers['x-rate-limit-reset']` without checking it exists, so an HTTP 429 response
 *   without that header crashes with "Undefined array key". Here the wait comes from
 *   `x-rate-limit-reset`, then `retry-after`, then exponential backoff;
 * - upstream retries once; this client retries up to MAX_RETRIES times;
 * - no curl_close() (a no-op since PHP 8.0, deprecated in PHP 8.5).
 *
 * The client keeps its own state because the parent's properties are private.
 */
class CurlClient extends SdkCurlClient
{
    /** Retries after the first HTTP 429 response. */
    public const MAX_RETRIES = 3;

    /** Upper bound, in seconds, for a single wait between retries. */
    public const MAX_WAIT = 60;

    private const RETRY_AFTER = 'retry-after';

    /** @var array<string, string> */
    private array $requestHeaders = [];

    /** @var array<int, mixed> */
    private array $curlOptions = [];

    private $lastStatusCode;

    private ?string $lastCurlError = null;

    public function setRequestHeader($header, $value)
    {
        $this->requestHeaders[$header] = $header . ': ' . $value;
    }

    public function getRequestHeaders()
    {
        return $this->requestHeaders;
    }

    public function setExtraOpt($option, $value)
    {
        $this->curlOptions[$option] = $value;
    }

    public function getLastStatusCode()
    {
        return $this->lastStatusCode;
    }

    public function setLastStatusCode($statusCode)
    {
        $this->lastStatusCode = $statusCode;
    }

    /**
     * The transport error of the last request, e.g. "cURL error 28: Operation timed out ...",
     * or null when cURL got a response (whatever its HTTP status).
     */
    public function getLastCurlError(): ?string
    {
        return $this->lastCurlError;
    }

    public function setLastCurlError(?string $error): void
    {
        $this->lastCurlError = $error;
    }

    /**
     * @return string|false Raw response body, or false on a cURL failure.
     *
     * @throws TypeException
     * @throws RequiredParamsException
     * @throws HttpMethodException
     */
    public function httpRequest($requestParams, $url, $method, $requiredParams, $options)
    {
        $this->validateRequest($requestParams, $requiredParams, $method);

        if (is_array($options) && isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $header => $value) {
                $this->setRequestHeader($header, $value);
            }
        }

        if (($this->requestHeaders['Content-Type'] ?? null) === 'Content-Type: application/json') {
            $requestParams = json_encode($requestParams);
        }

        if (is_array($requestParams)) {
            $requestParams = http_build_query($requestParams);
        }

        $curlHandle = curl_init();
        $headers = [];

        curl_setopt_array($curlHandle, $this->curlOptions);

        switch (strtolower($method)) {
            case 'post':
                curl_setopt($curlHandle, CURLOPT_POST, 1);
                curl_setopt($curlHandle, CURLOPT_POSTFIELDS, $requestParams);
                break;

            case 'get':
                curl_setopt($curlHandle, CURLOPT_HTTPGET, 1);
                $url = $url . '?' . $requestParams;
                break;

            case 'put':
                curl_setopt($curlHandle, CURLOPT_CUSTOMREQUEST, 'PUT');
                curl_setopt($curlHandle, CURLOPT_POSTFIELDS, $requestParams);
                break;

            case 'delete':
                curl_setopt($curlHandle, CURLOPT_CUSTOMREQUEST, 'DELETE');
                if (($this->requestHeaders['Content-Type'] ?? null) === 'Content-Type: application/json') {
                    curl_setopt($curlHandle, CURLOPT_POSTFIELDS, $requestParams);
                } else {
                    $url = $url . '?' . $requestParams;
                }
                break;
        }

        curl_setopt($curlHandle, CURLOPT_URL, $url);
        curl_setopt($curlHandle, CURLOPT_HTTPHEADER, array_values($this->requestHeaders));
        curl_setopt($curlHandle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curlHandle, CURLOPT_HEADER, false);
        curl_setopt($curlHandle, CURLOPT_HEADERFUNCTION, function ($curl, $header) use (&$headers) {
            $length = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return $length;
        });
        curl_setopt($curlHandle, CURLOPT_TIMEOUT, 60);

        try {
            $result = $this->execute($curlHandle, $headers);

            for ($attempt = 1; $attempt <= self::MAX_RETRIES && $this->lastStatusCode == self::HTTP_RATE_LIMIT; $attempt++) {
                $this->wait($this->retryDelay($headers, $attempt));
                $result = $this->execute($curlHandle, $headers);
            }
        } finally {
            unset($this->requestHeaders['Content-Type']);
        }

        return $result;
    }

    /**
     * Kept for API compatibility with the SDK client: waits, then re-sends the request once.
     */
    public function retry($wait, $curlHandle)
    {
        $headers = [];
        $this->wait($this->clampWait($wait) ?? 1);

        return $this->execute($curlHandle, $headers);
    }

    /**
     * Send the prepared request and record its status code and cURL error. Clears `$headers`
     * first; the header callback fills it again from the response.
     *
     * @param array<string, string> $headers Response headers, keys lower-cased.
     * @return string|false
     */
    protected function execute($curlHandle, array &$headers)
    {
        $headers = [];
        $result = curl_exec($curlHandle);
        $this->lastStatusCode = curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
        $errno = curl_errno($curlHandle);
        $this->lastCurlError = $errno === 0 ? null : sprintf('cURL error %d: %s', $errno, curl_error($curlHandle));

        return $result;
    }

    protected function wait(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Seconds to wait before retry number `$attempt` (1-based).
     *
     * @param array<string, string> $headers
     */
    protected function retryDelay(array $headers, int $attempt): int
    {
        return $this->clampWait($headers[self::RATE_LIMIT_RESET] ?? null)
            ?? $this->clampWait($headers[self::RETRY_AFTER] ?? null)
            ?? min(2 ** ($attempt - 1), self::MAX_WAIT);
    }

    /** A whole number of seconds between 1 and MAX_WAIT, or null when the value is not numeric. */
    private function clampWait($value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max(1, min((int) ceil((float) $value), self::MAX_WAIT));
    }

    /**
     * Same checks as the SDK client, which keeps them private.
     *
     * @throws TypeException
     * @throws RequiredParamsException
     * @throws HttpMethodException
     */
    private function validateRequest($requestParams, $requiredParams, $method): void
    {
        if (! in_array($method, ['get', 'post', 'put', 'delete'], true)) {
            throw new HttpMethodException($method);
        }

        if ($requestParams && ! is_array($requestParams)) {
            throw new TypeException(gettype($requestParams));
        }

        $missing = [];
        if ($requiredParams && is_array($requiredParams)) {
            foreach ($requiredParams as $param) {
                if (array_key_exists($param, (array) $requestParams)) {
                    continue;
                }
                // Same special case as the SDK: group_ids can stand in for ids.
                if ($param === 'ids' && array_key_exists('group_ids', (array) $requestParams)) {
                    continue;
                }
                $missing[] = $param;
            }
        }

        if ($missing !== []) {
            throw new RequiredParamsException(implode(',', $missing));
        }
    }
}
