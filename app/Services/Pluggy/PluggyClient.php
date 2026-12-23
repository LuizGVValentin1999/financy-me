<?php

namespace App\Services\Pluggy;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cliente da API do Pluggy para acesso pessoal (Meu Pluggy).
 *
 * Docs: https://docs.pluggy.ai e https://passport.pluggy.ai/en/api-guide
 * O acesso pessoal é gratuito só para ler os próprios dados.
 */
class PluggyClient
{
    private const MAX_TRANSACTION_PAGES = 500;

    private const API_KEY_CACHE = 'pluggy:api_key';

    // A doc não diz a validade da apiKey; renovamos antes de 1h e também ao receber 401/403.
    private const API_KEY_TTL_SECONDS = 50 * 60;

    public function isConfigured(): bool
    {
        return filled(config('services.pluggy.client_id'))
            && filled(config('services.pluggy.client_secret'));
    }

    /** @return array<string, mixed> */
    public function getItem(string $itemId): array
    {
        return $this->get('/items/'.rawurlencode($itemId))->json();
    }

    /** @return array<int, array<string, mixed>> */
    public function listAccounts(string $itemId): array
    {
        return $this->get('/accounts', ['itemId' => $itemId])->json('results') ?? [];
    }

    /**
     * Transações (v2, paginação por cursor). A v1 sai do ar em 2026-12-31.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTransactions(string $accountId, string $dateFrom): array
    {
        $query = ['accountId' => $accountId, 'dateFrom' => $dateFrom];
        $results = [];

        // Limite de páginas para não entrar em loop se a API devolver sempre o mesmo cursor.
        for ($page = 0; $page < self::MAX_TRANSACTION_PAGES; $page++) {
            $response = $this->get('/v2/transactions', $query);
            array_push($results, ...($response->json('results') ?? []));

            $next = $response->json('next');
            if (! is_string($next) || $next === '') {
                return $results;
            }

            // "next" vem como query string pronta ("?accountId=...&after=...").
            parse_str(ltrim($next, '?'), $query);
        }

        // Cortar em silêncio perderia transações: melhor falhar e tentar de novo.
        throw new PluggyException('O banco devolveu transações demais de uma vez. Tente sincronizar um período menor.');
    }

    private function get(string $path, array $query = []): Response
    {
        $response = $this->request()->get($path, $query);

        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::API_KEY_CACHE);
            $response = $this->request()->get($path, $query);
        }

        if ($response->failed()) {
            throw new PluggyException($this->errorMessage($response));
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) config('services.pluggy.base_url'))
            ->acceptJson()
            ->timeout(30)
            ->withHeaders(['X-API-KEY' => $this->apiKey()]);
    }

    private function apiKey(): string
    {
        if (! $this->isConfigured()) {
            throw new PluggyException('Configure PLUGGY_CLIENT_ID e PLUGGY_CLIENT_SECRET no .env.');
        }

        return Cache::remember(self::API_KEY_CACHE, self::API_KEY_TTL_SECONDS, function () {
            $response = Http::baseUrl((string) config('services.pluggy.base_url'))
                ->acceptJson()
                ->timeout(30)
                ->post('/auth', [
                    'clientId' => config('services.pluggy.client_id'),
                    'clientSecret' => config('services.pluggy.client_secret'),
                ]);

            $apiKey = $response->json('apiKey');
            if ($response->failed() || ! is_string($apiKey) || $apiKey === '') {
                throw new PluggyException('Não foi possível autenticar no Pluggy. Confira o client id e o secret.');
            }

            return $apiKey;
        });
    }

    private function errorMessage(Response $response): string
    {
        $detail = $response->json('message');

        return match ($response->status()) {
            404 => 'Conexão não encontrada no Pluggy. Confira o item ID.',
            default => 'Erro do Pluggy (HTTP '.$response->status().')'.(is_string($detail) ? ': '.$detail : '.'),
        };
    }
}
