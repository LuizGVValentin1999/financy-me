<?php

namespace App\Http\Controllers;

use App\Services\PriceInsights;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Comparação de preços dos mercados a partir das compras da casa, com atalho
 * para o Menor Preço do Nota Paraná ver o preço de hoje na região.
 */
class PriceController extends Controller
{
    private const PERIODS = [3, 6, 12];

    public function index(Request $request, PriceInsights $insights): Response
    {
        $months = (int) $request->query('months', 6);
        if (! in_array($months, self::PERIODS, true)) {
            $months = 6;
        }

        return Inertia::render('Prices/Index', $insights->for($request->user()->getCurrentHouse(), $months));
    }
}
