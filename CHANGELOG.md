# Changelog

## v1.3.2

Backward compatible. The exception message keeps its format; two keys are added at the end.

### Added
- `OntraportException` context (and message) now includes `httpStatus` and `curlError` of the last
  request, so an empty response can be told apart: timeout or connection error (`curlError` set,
  `httpStatus` 0), server error (5xx) or rate limit (429).
- `Support\CurlClient::getLastCurlError()` returns e.g. `cURL error 28: Operation timed out ...`,
  or null when a response was received.

## v1.3.1

Backward compatible. Public method names, parameters and return shapes are unchanged.

### Fixed
- An HTTP 429 (rate limit) response without an `x-rate-limit-reset` header no longer crashes with
  `Undefined array key "x-rate-limit-reset"` (upstream `ontraport/sdk-php` `CurlClient.php:284`).
  This was a regression in v1.2.0, when the patched bundled SDK was dropped.
  The SDK now uses `Linups\OntraportLaravel\Support\CurlClient`, which extends the SDK's `CurlClient`.
  It builds and validates requests the same way. Differences:
  - The wait before a retry comes from `x-rate-limit-reset`, then `Retry-After`, then exponential
    backoff (1s, 2s, 4s). Each wait is clamped to 1–60 seconds.
  - Up to 3 retries instead of 1. If Ontraport still answers 429, its response is returned as before.
  - No `curl_close()` call, so no PHP 8.5 deprecation notice from the HTTP client.

## v1.3.0

Backward compatible.

### Added
- `getUserList($limit = 50, $offset = 0, $since = null)` pages through contacts (sorted by ID) and
  returns the decoded contact objects. `$since` is a unix timestamp in seconds; when given, only
  contacts created after it are returned. Throws `OntraportException` on an error response.
  This restores a method that was used by apps but had never been committed to the package.

## v1.2.2

No code changes.

### Changed
- Supports Laravel 10 and PHP 8.1 again: `composer.json` now declares `php ^8.1` and
  `illuminate/support ^10|^11|^12|^13`. Before, Laravel 10 projects silently stayed on v1.0.8.

## v1.2.1

Public method names, parameters and return shapes are unchanged.

### Fixed
- `addUser()` and `updateUser()` no longer send fields whose value is `''` or `null`. Before,
  passing e.g. `'firstname' => ''` cleared the contact's existing first name in Ontraport.
  `0`, `'0'` and `false` are still sent.

### Upgrade note
- Passing `''` or `null` to `addUser()`/`updateUser()` no longer clears a contact field.

## v1.2.0

Backward compatible. Public method names, parameters and return shapes are unchanged.

### Changed
- The Ontraport SDK is now the Composer dependency `ontraport/sdk-php` `^1.3` instead of a
  bundled, patched copy of v1.0.3. `lib/ontraport-sdk/` and `Support\SdkAutoloader` were removed.
  If your app also requires `ontraport/sdk-php`, Composer now resolves a single shared version.
- `logTransaction()` sends the same JSON body as before. The bundled raw-body patch was
  redundant because `processManual()` already JSON-encodes its parameters.

### Known issues
- Upstream `ontraport/sdk-php` 1.3.0 still triggers PHP 8.4/8.5 deprecation notices
  (implicitly nullable parameter, `curl_close()`). They are not errors, and Laravel sends them to the
  `deprecations` log channel.
- Upstream does not guard a missing `x-rate-limit-reset` header on HTTP 429 responses (fixed in v1.3.1).

## v1.1.0

Backward compatible. Public method names, parameters and return shapes are unchanged.
No action is needed when upgrading from 1.0.x.

### Fixed
- Credentials now work after `php artisan config:cache`. They are read from the new
  `config/ontraport.php`. The `ONTRAPORT_APP_ID`/`ONTRAPORT_APP_KEY` env vars and legacy
  top-level config keys keep working.
- The container binding is now registered in `register()` instead of `boot()`, so the
  service can be resolved from other providers.
- `chargeUser()` no longer crashes when Ontraport returns invalid JSON or no `chargeResult`.
  It returns a `status = "fail"` object instead.
- Bundled SDK exception classes (e.g. `RequiredParamsException`) can now be autoloaded.
- Removed PHP 8.4 and 8.5 deprecations:
  - implicitly nullable parameters
  - `curl_close()`
- The SDK rate-limit retry no longer warns when the `x-rate-limit-reset` header is missing.

### Security
- Card numbers, expiry dates and security codes are now redacted in exception messages.
- `chargeUser()` no longer e-mails failed-charge responses to a hard-coded address.

### Added
- `config/ontraport.php`, publishable with `--tag=ontraport-config`. It includes `chargeUser()`
  defaults (gateway, invoice template, trial and subscription settings).
- `Linups\OntraportLaravel\Events\ChargeFailed` event, plus an error log entry, on failed charges.
- `Linups\OntraportLaravel\Exceptions\OntraportException` (extends `\Exception`), with
  `getContext()` and `getMethodName()`.
- Test suite and README.

### Changed
- The bundled SDK moved from `src/vendor/` to `lib/ontraport-sdk/` and has its own autoloader.
- `composer.json` now declares `php ^8.2` and `illuminate/support ^11|^12|^13`.

## v1.0.8 and earlier

See the git history.
