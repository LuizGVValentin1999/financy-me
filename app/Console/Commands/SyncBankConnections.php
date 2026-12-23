<?php

namespace App\Console\Commands;

use App\Models\BankConnection;
use App\Services\HouseDataVersion;
use App\Services\Pluggy\BankSyncService;
use App\Services\Pluggy\PluggyClient;
use App\Services\Pluggy\PluggyException;
use Illuminate\Console\Command;

/**
 * Sincroniza todos os bancos conectados (Meu Pluggy) de todas as casas.
 * Agendado em routes/console.php.
 */
class SyncBankConnections extends Command
{
    protected $signature = 'bank:sync';

    protected $description = 'Traz as transações novas dos bancos conectados via Meu Pluggy';

    public function handle(BankSyncService $sync, PluggyClient $client, HouseDataVersion $versions): int
    {
        if (! $client->isConfigured()) {
            $this->warn('PLUGGY_CLIENT_ID/PLUGGY_CLIENT_SECRET não configurados; nada a sincronizar.');

            return self::SUCCESS;
        }

        // Sem usuário logado o escopo de casa não se aplica: pega as conexões de todas as casas.
        foreach (BankConnection::query()->orderBy('id')->get() as $connection) {
            try {
                $created = $sync->sync($connection);
                $this->info("Conexão {$connection->id} ({$connection->name}): {$created} novas.");
            } catch (PluggyException $exception) {
                $this->error("Conexão {$connection->id}: {$exception->getMessage()}");
            }

            $versions->bump((int) $connection->house_id);
        }

        return self::SUCCESS;
    }
}
