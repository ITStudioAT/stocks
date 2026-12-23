<?php

namespace Tests\Unit;

use App\Services\BitstampClient;
use App\Services\BitstampException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class BitstampClientTest extends TestCase
{
    private const string URL = 'https://www.bitstamp.net/api/v2/account_balances/';

    private const string MAIN_KEY = 'fake-main-key-1111';

    private const string MAIN_SECRET = 'fake-main-secret-aaaa1111bbbb';

    private const string SUB_KEY = 'fake-sub-key-2222';

    private const string SUB_SECRET = 'fake-sub-secret-cccc2222dddd';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_main_account_sends_signed_empty_post_and_returns_total_balances(): void
    {
        $this->configureCredentials();

        $body = json_encode([
            ['currency' => 'btc', 'total' => '1.25000000', 'available' => '0.10000000'],
            ['currency' => 'eur', 'total' => '4200.50', 'available' => '10.00'],
        ], JSON_THROW_ON_ERROR);

        Http::fake(function (Request $request) use ($body) {
            $nonce = $request->header('X-Auth-Nonce')[0] ?? '';
            $timestamp = $request->header('X-Auth-Timestamp')[0] ?? '';

            $this->assertSame('POST', $request->method());
            $this->assertSame(self::URL, $request->url());
            $this->assertSame('', $request->body());
            $this->assertFalse($request->hasHeader('Content-Type'));
            $this->assertSame('BITSTAMP '.self::MAIN_KEY, $request->header('X-Auth')[0] ?? null);
            $this->assertSame('v2', $request->header('X-Auth-Version')[0] ?? null);
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $nonce);
            $this->assertSame($nonce, strtolower($nonce));
            $this->assertMatchesRegularExpression('/\A\d{13}\z/D', $timestamp);
            $this->assertLessThan(60000, abs((int) $timestamp - (int) floor(microtime(true) * 1000)));

            $expectedCanonical = 'BITSTAMP '.self::MAIN_KEY
                .'POST'
                .'www.bitstamp.net'
                .'/api/v2/account_balances/'
                .$nonce
                .$timestamp
                .'v2';
            $expectedSignature = hash_hmac('sha256', $expectedCanonical, self::MAIN_SECRET);
            $sentSignature = $request->header('X-Auth-Signature')[0] ?? '';

            $this->assertTrue(hash_equals($expectedSignature, $sentSignature));

            return $this->signedResponse($body, self::MAIN_SECRET, $nonce, $timestamp);
        });

        $balances = (new BitstampClient)->balances('main');

        $this->assertSame([
            ['currency' => 'btc', 'total' => '1.25000000'],
            ['currency' => 'eur', 'total' => '4200.50'],
        ], $balances);

        Http::assertSentCount(1);
    }

    public function test_sub_account_uses_separate_sub_credentials(): void
    {
        $this->configureCredentials();

        $body = '[{"currency":"usd","total":"25.00000000"}]';

        Http::fake(function (Request $request) use ($body) {
            $this->assertSame('BITSTAMP '.self::SUB_KEY, $request->header('X-Auth')[0] ?? null);
            $this->assertStringNotContainsString(self::MAIN_KEY, $request->header('X-Auth')[0] ?? '');

            $sentNonce = $request->header('X-Auth-Nonce')[0] ?? '';
            $sentTimestamp = $request->header('X-Auth-Timestamp')[0] ?? '';
            $expectedSignature = hash_hmac(
                'sha256',
                'BITSTAMP '.self::SUB_KEY.'POSTwww.bitstamp.net/api/v2/account_balances/'.$sentNonce.$sentTimestamp.'v2',
                self::SUB_SECRET,
            );

            $this->assertTrue(hash_equals($expectedSignature, $request->header('X-Auth-Signature')[0] ?? ''));

            return $this->signedResponse($body, self::SUB_SECRET, $sentNonce, $sentTimestamp);
        });

        $this->assertSame(
            [['currency' => 'usd', 'total' => '25.00000000']],
            (new BitstampClient)->balances('sub'),
        );

        Http::assertSentCount(1);
    }

    public function test_empty_balance_list_and_custom_content_type_are_allowed(): void
    {
        $this->configureCredentials();

        $contentType = 'application/json; charset=utf-8';

        Http::fake(function (Request $request) use ($contentType) {
            return $this->signedResponse(
                '[]',
                self::MAIN_SECRET,
                $request->header('X-Auth-Nonce')[0] ?? '',
                $request->header('X-Auth-Timestamp')[0] ?? '',
                $contentType,
            );
        });

        $this->assertSame([], (new BitstampClient)->balances('main'));
    }

    public function test_server_signature_is_accepted_in_uppercase_hex(): void
    {
        $this->configureCredentials();

        Http::fake(function (Request $request) {
            $body = '[{"currency":"btc","total":"0"}]';
            $nonce = $request->header('X-Auth-Nonce')[0] ?? '';
            $timestamp = $request->header('X-Auth-Timestamp')[0] ?? '';
            $signature = strtoupper(hash_hmac('sha256', $nonce.$timestamp.'application/json'.$body, self::MAIN_SECRET));

            return Http::response($body, 200, [
                'Content-Type' => 'application/json',
                'X-Server-Auth-Signature' => $signature,
            ]);
        });

        $this->assertSame(
            [['currency' => 'btc', 'total' => '0']],
            (new BitstampClient)->balances('main'),
        );
    }

    public function test_rejects_unsupported_account_without_http_request(): void
    {
        $this->configureCredentials();
        Http::fake();

        foreach (['', 'MAIN', 'other', 'main/sub'] as $invalidAccount) {
            try {
                (new BitstampClient)->balances($invalidAccount);
                $this->fail("Expected BitstampException for account {$invalidAccount}.");
            } catch (BitstampException $exception) {
                $this->assertInstanceOf(RuntimeException::class, $exception);
                $this->assertNull($exception->getPrevious());
                $this->assertStringNotContainsString($invalidAccount !== '' ? $invalidAccount : '___empty___', $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_missing_or_invalid_credentials_throw_safe_exception_without_http_request(): void
    {
        $this->configureCredentials();
        config([
            'services.bitstamp.main.key' => '',
            'services.bitstamp.main.secret' => self::MAIN_SECRET,
            'services.bitstamp.sub.key' => self::SUB_KEY,
            'services.bitstamp.sub.secret' => null,
        ]);
        Http::fake();

        foreach (['main', 'sub'] as $account) {
            try {
                (new BitstampClient)->balances($account);
                $this->fail("Expected BitstampException for missing {$account} credentials.");
            } catch (BitstampException $exception) {
                $this->assertNull($exception->getPrevious());
                $this->assertStringNotContainsString(self::MAIN_SECRET, $exception->getMessage());
                $this->assertStringNotContainsString(self::SUB_KEY, $exception->getMessage());
            }
        }

        config(['services.bitstamp.main.key' => '   ', 'services.bitstamp.main.secret' => '   ']);

        try {
            (new BitstampClient)->balances('main');
            $this->fail('Expected BitstampException for blank credentials.');
        } catch (BitstampException $exception) {
            $this->assertNull($exception->getPrevious());
        }

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, string>|null  $overrideHeaders
     */
    #[DataProvider('invalidServerSignatureProvider')]
    public function test_rejects_missing_or_invalid_server_signature(?array $overrideHeaders, string $mode = 'default'): void
    {
        $this->configureCredentials();

        $body = '[{"currency":"btc","total":"1.00000000"}]';

        Http::fake(function (Request $request) use ($body, $overrideHeaders, $mode) {
            $nonce = $request->header('X-Auth-Nonce')[0] ?? '';
            $timestamp = $request->header('X-Auth-Timestamp')[0] ?? '';
            $secret = $mode === 'wrong_secret' ? self::SUB_SECRET : self::MAIN_SECRET;

            $signature = hash_hmac('sha256', $nonce.$timestamp.'application/json'.$body, $secret);

            if ($overrideHeaders === []) {
                $headers = ['Content-Type' => 'application/json'];
            } else {
                $headers = array_merge(['Content-Type' => 'application/json', 'X-Server-Auth-Signature' => $signature], $overrideHeaders ?? []);
            }

            if ($mode === 'tampered_body') {
                $body = str_replace('1.00000000', '9.00000000', $body);
            }

            return Http::response($body, 200, $headers);
        });

        $this->assertSafeException(fn () => (new BitstampClient)->balances('main'));
    }

    /**
     * @return array<string, array{0: array<string, string>|null, 1?: string}>
     */
    public static function invalidServerSignatureProvider(): array
    {
        return [
            'wrong_signature' => [['X-Server-Auth-Signature' => str_repeat('a', 64)]],
            'non_hex_signature' => [['X-Server-Auth-Signature' => str_repeat('z', 64)]],
            'short_signature' => [['X-Server-Auth-Signature' => 'abcd1234']],
            'missing_signature' => [[]],
            'wrong_secret' => [null, 'wrong_secret'],
            'tampered_body' => [null, 'tampered_body'],
        ];
    }

    #[DataProvider('invalidPayloadProvider')]
    public function test_rejects_invalid_signed_payloads_without_leaking_content(string $payload): void
    {
        $this->configureCredentials();

        Http::fake(function (Request $request) use ($payload) {
            return $this->signedResponse(
                $payload,
                self::MAIN_SECRET,
                $request->header('X-Auth-Nonce')[0] ?? '',
                $request->header('X-Auth-Timestamp')[0] ?? '',
            );
        });

        try {
            (new BitstampClient)->balances('main');
            $this->fail("Expected BitstampException for payload: {$payload}");
        } catch (BitstampException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('SECRETMARKER', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidPayloadProvider(): array
    {
        return [
            'empty_object' => ['{}'],
            'json_object' => ['{"currency":"btc","total":"1.0"}'],
            'numeric_keyed_object' => ['{"0":{"currency":"btc","total":"1.0"}}'],
            'null' => ['null'],
            'bool' => ['true'],
            'int' => ['123'],
            'string' => ['"btc"'],
            'malformed_json' => ['not-json-SECRETMARKER'],
            'missing_total' => ['[{"currency":"btc"}]'],
            'missing_currency' => ['[{"total":"1.0"}]'],
            'non_object_entry' => ['["not-an-object-SECRETMARKER"]'],
            'float_total' => ['[{"currency":"btc","total":1.5}]'],
            'non_decimal_total' => ['[{"currency":"btc","total":"SECRETMARKER"}]'],
            'exponential_total' => ['[{"currency":"btc","total":"1e-5"}]'],
            'empty_total' => ['[{"currency":"btc","total":""}]'],
            'numeric_currency' => ['[{"currency":123,"total":"1.0"}]'],
            'empty_currency' => ['[{"currency":"","total":"1.0"}]'],
        ];
    }

    /**
     * @param  list<string>  $forbiddenFragments
     */
    #[DataProvider('apiErrorProvider')]
    public function test_non_200_api_errors_report_only_status_and_allowlisted_code(int $status, string $body, ?string $expectedCode, array $forbiddenFragments): void
    {
        $this->configureCredentials();

        Http::fake(fn () => Http::response($body, $status, ['Content-Type' => 'application/json']));

        try {
            (new BitstampClient)->balances('main');
            $this->fail("Expected BitstampException for HTTP {$status}.");
        } catch (BitstampException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertStringContainsString((string) $status, $exception->getMessage());
            $this->assertStringNotContainsString(self::MAIN_SECRET, $exception->getMessage());
            $this->assertStringNotContainsString(self::SUB_SECRET, $exception->getMessage());
            $this->assertStringNotContainsString(self::MAIN_KEY, $exception->getMessage());

            if ($expectedCode !== null) {
                $this->assertStringContainsString($expectedCode, $exception->getMessage());
            } else {
                $this->assertStringNotContainsString('code', $exception->getMessage());
            }

            foreach ($forbiddenFragments as $fragment) {
                $this->assertStringNotContainsString($fragment, $exception->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string|null, 3: list<string>}>
     */
    public static function apiErrorProvider(): array
    {
        return [
            'ip_restriction' => [403, '{"code":"API0002","status":"error","message":"IP-forbidden-marker"}', 'API0002', ['IP-forbidden-marker']],
            'permission_denied' => [403, '{"code":"API0003","status":"error","message":"No permission"}', 'API0003', []],
            'invalid_timestamp_or_signature' => [401, '{"code":"API0005","message":"Signature mismatch"}', 'API0005', []],
            'html_server_error' => [500, '<html>Internal SECRETMARKER</html>', null, ['SECRETMARKER']],
            'unlisted_error_code' => [429, '{"code":"EVIL-UNLISTED-CODE"}', null, ['EVIL-UNLISTED-CODE']],
        ];
    }

    public function test_signed_200_api_error_object_is_rejected_safely(): void
    {
        $this->configureCredentials();

        Http::fake(function (Request $request) {
            $body = '{"code":"API0003","status":"error","message":"permission '.self::MAIN_SECRET.'"}';

            return $this->signedResponse(
                $body,
                self::MAIN_SECRET,
                $request->header('X-Auth-Nonce')[0] ?? '',
                $request->header('X-Auth-Timestamp')[0] ?? '',
            );
        });

        try {
            (new BitstampClient)->balances('main');
            $this->fail('Expected BitstampException for signed 200 API error object.');
        } catch (BitstampException $exception) {
            $this->assertStringContainsString('API0003', $exception->getMessage());
            $this->assertStringNotContainsString(self::MAIN_SECRET, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_connection_exceptions_are_wrapped_without_previous_or_secret_leak(): void
    {
        $this->configureCredentials();

        Http::fake(function () {
            throw new ConnectionException('cURL error 28: timeout on '.self::URL.'?key='.self::MAIN_SECRET);
        });

        try {
            (new BitstampClient)->balances('main');
            $this->fail('Expected BitstampException on connection failure.');
        } catch (BitstampException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString(self::MAIN_SECRET, $exception->getMessage());
            $this->assertStringNotContainsString('cURL error', $exception->getMessage());
        }
    }

    private function configureCredentials(): void
    {
        config([
            'services.bitstamp.main.key' => self::MAIN_KEY,
            'services.bitstamp.main.secret' => self::MAIN_SECRET,
            'services.bitstamp.sub.key' => self::SUB_KEY,
            'services.bitstamp.sub.secret' => self::SUB_SECRET,
        ]);
    }

    private function signedResponse(
        string $body,
        string $secret,
        string $nonce,
        string $timestamp,
        string $contentType = 'application/json',
    ): PromiseInterface {
        return Http::response($body, 200, [
            'Content-Type' => $contentType,
            'X-Server-Auth-Signature' => hash_hmac('sha256', $nonce.$timestamp.$contentType.$body, $secret),
        ]);
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function assertSafeException(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected BitstampException was not thrown.');
        } catch (BitstampException $exception) {
            $this->assertInstanceOf(RuntimeException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString(self::MAIN_SECRET, $exception->getMessage());
        }
    }
}
