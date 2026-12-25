<?php

namespace App\Http\Controllers;

use App\Services\CashFlowService;
use App\Services\InvestmentInsights;
use App\Services\Pluggy\PluggyClient;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Investimentos vindos do Open Finance: posição, distribuição, vencimentos,
 * proventos e alertas (FGC, IR, concentração). Só leitura.
 */
class InvestmentController extends Controller
{
    public function index(
        Request $request,
        InvestmentInsights $insights,
        CashFlowService $cashFlow,
        PluggyClient $client,
    ): Response {
        $house = $request->user()->getCurrentHouse();
        $data = $insights->for($house);
        $accountsBalance = round(array_sum($cashFlow->accountBalances($house)), 2);

        return Inertia::render('Investments/Index', [
            ...$data,
            'net_worth' => [
                'accounts' => $accountsBalance,
                'investments' => $data['summary']['net'],
                'total' => round($accountsBalance + $data['summary']['net'], 2),
            ],
            'configured' => $client->isConfigured(),
            'connections' => $house->bankConnections()
                ->orderBy('name')
                ->get(['id', 'name', 'item_id', 'last_synced_at', 'last_error'])
                ->map(fn ($connection) => [
                    'id' => $connection->id,
                    'name' => $connection->name ?? 'Banco',
                    'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
                    'last_error' => $connection->last_error,
                ]),
        ]);
    }
}
