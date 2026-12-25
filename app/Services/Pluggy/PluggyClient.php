<?php

namespace App\Services\Pluggy;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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

    private const CATEGORY_NAMES_CACHE = 'pluggy:category_names';

    private const CATEGORY_NAMES_TTL_SECONDS = 30 * 24 * 3600;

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

    /**
     * Investimentos do item (renda fixa, fundos, ações, previdência...).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listInvestments(string $itemId): array
    {
        return $this->paged('/investments', ['itemId' => $itemId]);
    }

    /**
     * Movimentações de um investimento (aplicação, resgate, proventos...).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listInvestmentTransactions(string $investmentId, string $from): array
    {
        return $this->paged('/investments/'.rawurlencode($investmentId).'/transactions', ['from' => $from]);
    }

    /**
     * Endpoints com paginação por número de página (page/totalPages).
     *
     * @return array<int, array<string, mixed>>
     */
    private function paged(string $path, array $query): array
    {
        $results = [];

        for ($page = 1; $page <= self::MAX_TRANSACTION_PAGES; $page++) {
            $response = $this->get($path, [...$query, 'page' => $page, 'pageSize' => 500]);
            array_push($results, ...($response->json('results') ?? []));

            if ($page >= (int) ($response->json('totalPages') ?? 1)) {
                return $results;
            }
        }

        throw new PluggyException('O banco devolveu dados demais de uma vez. Tente sincronizar de novo mais tarde.');
    }

    /**
     * Nomes das categorias em português: o Pluggy manda a categoria da
     * transação em inglês ("Groceries") e traduz no /categories.
     * Buscado na sincronização; a tela só lê do cache.
     *
     * @return array<string, string> nome em inglês => nome em português
     */
    public function refreshCategoryNames(): array
    {
        return Cache::remember(self::CATEGORY_NAMES_CACHE, self::CATEGORY_NAMES_TTL_SECONDS, function () {
            return collect($this->get('/categories')->json('results') ?? [])
                ->filter(fn ($category) => is_string($category['description'] ?? null)
                    && is_string($category['descriptionTranslated'] ?? null)
                    && $category['descriptionTranslated'] !== '')
                ->mapWithKeys(fn ($category) => [$category['description'] => $category['descriptionTranslated']])
                ->all();
        });
    }

    /** @return array<string, string> */
    public function cachedCategoryNames(): array
    {
        $names = Cache::get(self::CATEGORY_NAMES_CACHE);

        return is_array($names) ? $names : [];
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
        // O detalhe vem em inglês: vai para o log, o usuário vê a mensagem em português.
        Log::warning('Pluggy respondeu com erro.', [
            'status' => $response->status(),
            'message' => $response->json('message'),
        ]);

        return match (true) {
            $response->status() === 404 => 'Conexão não encontrada no Pluggy. Confira o item ID.',
            $response->status() === 429 => 'O Pluggy recebeu pedidos demais. Tente de novo em alguns minutos.',
            $response->serverError() => 'O Pluggy está com instabilidade (HTTP '.$response->status().'). Tente de novo em alguns minutos.',
            default => 'O Pluggy recusou o pedido (HTTP '.$response->status().'). Confira a conexão e tente de novo.',
        };
    }
}
