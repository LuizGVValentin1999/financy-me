<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

class OperationsController extends Controller
{
    public function migrate(Request $request): JsonResponse
    {
        if ($response = $this->guard($request)) {
            return $response;
        }

        try {
            Artisan::call('migrate', [
                '--force' => true,
            ]);
        } catch (Throwable $exception) {
            Log::error('Falha na rota de operações: migrate --force.', [
                'exception' => $exception,
            ]);

            return response()->json([
                'ok' => false,
                'command' => 'migrate --force',
                'error' => class_basename($exception),
                'message' => 'O comando falhou. Veja os logs da aplicação.',
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'command' => 'migrate --force',
            'output' => trim(Artisan::output()),
        ]);
    }

    public function optimizeClear(Request $request): JsonResponse
    {
        if ($response = $this->guard($request)) {
            return $response;
        }

        try {
            Artisan::call('optimize:clear');
        } catch (Throwable $exception) {
            Log::error('Falha na rota de operações: optimize:clear.', [
                'exception' => $exception,
            ]);

            return response()->json([
                'ok' => false,
                'command' => 'optimize:clear',
                'error' => class_basename($exception),
                'message' => 'O comando falhou. Veja os logs da aplicação.',
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'command' => 'optimize:clear',
            'output' => trim(Artisan::output()),
        ]);
    }

    private function guard(Request $request): ?JsonResponse
    {
        if (! config('operations.route_enabled')) {
            return response()->json([
                'ok' => false,
                'message' => 'Não encontrado.',
            ], 404);
        }

        $configuredToken = (string) config('operations.route_token');
        // Somente via header: token na query string vaza em logs de acesso e historico.
        $requestToken = (string) $request->header('X-Deploy-Token');

        if ($configuredToken === '' || $requestToken === '' || ! hash_equals($configuredToken, $requestToken)) {
            return response()->json([
                'ok' => false,
                'message' => 'Não autorizado.',
            ], 403);
        }

        return null;
    }
}
