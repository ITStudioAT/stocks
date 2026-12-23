<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use JsonException;
use stdClass;
use Throwable;

class BitstampClient
{
    private const string URL = 'https://www.bitstamp.net/api/v2/account_balances/';

    private const string HOST = 'www.bitstamp.net';

    private const string PATH = '/api/v2/account_balances/';

    private const string TICKERS_URL = 'https://www.bitstamp.net/api/v2/ticker/';

    private const int CONNECT_TIMEOUT = 5;

    private const int TIMEOUT = 15;

    /** @var list<string> */
    private const array ALLOWED_API_ERROR_CODES = [
        'API0001',
        'API0002',
        'API0003',
        'API0004',
        'API0005',
        'API0006',
        'API0007',
        'API0008',
        'API0009',
        'API0010',
        'API0017',
    ];

    /**
     * Fetch spot account balances for a separately keyed account ("main" or "sub").
     *
     * @return list<array{currency: string, total: string}>
     *
     * @throws BitstampException
     */
    public function balances(string $account): array
    {
        if ($account !== 'main' && $account !== 'sub') {
            throw new BitstampException('Unsupported Bitstamp account. Allowed accounts: main, sub.');
        }

        [$apiKey, $secret] = $this->credentials($account);

        $nonce = Str::uuid()->toString();
        $timestamp = (string) (int) floor(microtime(true) * 1000);

        $canonicalRequest = 'BITSTAMP '.$apiKey
            .'POST'
            .self::HOST
            .self::PATH
            .$nonce
            .$timestamp
            .'v2';

        $headers = [
            'X-Auth' => 'BITSTAMP '.$apiKey,
            'X-Auth-Signature' => hash_hmac('sha256', $canonicalRequest, $secret),
            'X-Auth-Nonce' => $nonce,
            'X-Auth-Timestamp' => $timestamp,
            'X-Auth-Version' => 'v2',
        ];

        try {
            $response = Http::withHeaders($headers)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withoutRedirecting()
                ->send('POST', self::URL, ['body' => '']);
        } catch (Throwable) {
            throw new BitstampException('Bitstamp API request failed due to a connection or timeout error.');
        }

        $status = $response->status();

        if ($status !== 200) {
            throw new BitstampException($this->httpErrorMessage($status, $response->body()));
        }

        $rawBody = $response->body();
        $contentType = $response->header('Content-Type');

        $this->verifyServerSignature($response->header('X-Server-Auth-Signature'), $contentType, $rawBody, $nonce, $timestamp, $secret);

        try {
            $decoded = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BitstampException('Bitstamp returned an invalid JSON response.');
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            $code = $this->extractAllowedErrorCode($decoded);

            if ($code !== null) {
                throw new BitstampException("Bitstamp API error (HTTP {$status}, code {$code}).");
            }

            throw new BitstampException('Bitstamp returned an invalid balance list response.');
        }

        $balances = [];

        foreach ($decoded as $entry) {
            if (! $entry instanceof stdClass
                || ! isset($entry->currency, $entry->total)
                || ! is_string($entry->currency)
                || trim($entry->currency) === ''
                || ! is_string($entry->total)
                || preg_match('/\A-?\d+(?:\.\d+)?\z/D', $entry->total) !== 1
            ) {
                throw new BitstampException('Bitstamp returned an invalid balance entry.');
            }

            $balances[] = [
                'currency' => $entry->currency,
                'total' => $entry->total,
            ];
        }

        return $balances;
    }

    /** @return array<string, BigDecimal> */
    public function spotPrices(): array
    {
        try {
            $response = Http::acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withoutRedirecting()
                ->get(self::TICKERS_URL);
        } catch (ConnectionException) {
            throw new BitstampException('Bitstamp spot tickers are unreachable.');
        }

        $tickers = $response->ok() ? $response->json() : null;

        if (! is_array($tickers) || ! array_is_list($tickers)) {
            throw new BitstampException('Bitstamp did not return a valid spot ticker list.');
        }

        $prices = [];

        foreach ($tickers as $ticker) {
            if (! is_array($ticker) || ($ticker['market_type'] ?? null) !== 'SPOT') {
                continue;
            }

            $pair = $ticker['pair'] ?? null;
            $last = $ticker['last'] ?? null;

            if (! is_string($pair) || preg_match('/\A[A-Za-z0-9]+\/[A-Za-z0-9]+\z/', $pair) !== 1
                || ! is_string($last) || preg_match('/\A\d+(?:\.\d+)?\z/', $last) !== 1) {
                continue;
            }

            $price = BigDecimal::of($last);

            if ($price->isPositive()) {
                $prices[strtoupper($pair)] = $price;
            }
        }

        return $prices;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function credentials(string $account): array
    {
        $key = config("services.bitstamp.{$account}.key");
        $secret = config("services.bitstamp.{$account}.secret");

        if (! is_string($key) || trim($key) === '' || ! is_string($secret) || trim($secret) === '') {
            throw new BitstampException("Bitstamp API credentials for account \"{$account}\" are missing or invalid.");
        }

        return [$key, $secret];
    }

    private function verifyServerSignature(string $signature, string $contentType, string $rawBody, string $nonce, string $timestamp, string $secret): void
    {
        if ($contentType === '' || preg_match('/\A[0-9a-fA-F]{64}\z/D', $signature) !== 1) {
            throw new BitstampException('Bitstamp server response signature is missing or malformed.');
        }

        $expectedSignature = hash_hmac('sha256', $nonce.$timestamp.$contentType.$rawBody, $secret);

        if (! hash_equals($expectedSignature, strtolower($signature))) {
            throw new BitstampException('Bitstamp server response signature verification failed.');
        }
    }

    private function httpErrorMessage(int $status, string $rawBody): string
    {
        $decoded = json_decode($rawBody, true);
        $code = $this->extractAllowedErrorCode($decoded);

        if ($code !== null) {
            return "Bitstamp API request failed (HTTP {$status}, code {$code}).";
        }

        return "Bitstamp API request failed (HTTP {$status}).";
    }

    private function extractAllowedErrorCode(mixed $payload): ?string
    {
        $code = is_array($payload)
            ? ($payload['code'] ?? null)
            : ($payload instanceof stdClass ? ($payload->code ?? null) : null);

        if (! is_string($code) || ! in_array($code, self::ALLOWED_API_ERROR_CODES, true)) {
            return null;
        }

        return $code;
    }
}
