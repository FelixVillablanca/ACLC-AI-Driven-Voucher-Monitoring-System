<?php

namespace App\Domain\AI\Ml;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The one place that talks to the Python ML service (Phase 5, ml-service/). Plain HTTP with a short timeout:
 * if the service is slow or down, the caller gets an MlServiceException('unavailable') and carries on
 * without AI (vouchers never wait for it). Every call sends the shared secret ML_SERVICE_TOKEN.
 */
class MlClient
{
    public function configured(): bool
    {
        return filled(config('services.ml.url'));
    }

    /** Each company has its own models: the key is part of a file name on the ML side. */
    public static function modelKey(int $companyId): string
    {
        return 'company-'.$companyId;
    }

    /** @return array<array-key, mixed> the answer's `data`: named fields, or a list (e.g. /anomaly/score) */
    public function post(string $path, array $body, ?int $timeout = null): array
    {
        return $this->send(fn () => $this->http($timeout)->post($this->url($path), $body));
    }

    /** @return array<array-key, mixed> */
    public function get(string $path, ?int $timeout = null): array
    {
        return $this->send(fn () => $this->http($timeout)->get($this->url($path)));
    }

    private function http(?int $timeout)
    {
        return Http::acceptJson()
            ->withHeaders(['X-ML-Token' => (string) config('services.ml.token')])
            ->connectTimeout(2)
            ->timeout($timeout ?? (int) config('services.ml.timeout', 3));
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.ml.url'), '/').'/'.ltrim($path, '/');
    }

    private function send(callable $call): array
    {
        if (! $this->configured()) {
            throw new MlServiceException('not_configured', 'The ML service is not set up (no ML_SERVICE_URL).');
        }

        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException $e) {
            throw new MlServiceException('unavailable', 'The ML service did not answer: '.$e->getMessage());
        }

        if ($response->successful()) {
            return (array) $response->json('data', []);
        }

        $code = $response->json('detail.code');
        $message = (string) ($response->json('detail.message') ?? 'HTTP '.$response->status());

        throw new MlServiceException(match (true) {
            $code === 'MODEL_NOT_TRAINED' => 'not_trained',
            $code === 'NOT_ENOUGH_DATA' => 'not_enough_data',
            $response->serverError() => 'unavailable',
            default => 'error',
        }, $message);
    }
}
