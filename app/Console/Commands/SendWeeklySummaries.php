<?php

namespace App\Console\Commands;

use App\Mail\WeeklySummaryMail;
use App\Models\House;
use App\Models\User;
use App\Services\RecurringEntryService;
use App\Services\WeeklySummaryBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Manda o resumo semanal para quem não desligou no perfil. */
class SendWeeklySummaries extends Command
{
    protected $signature = 'summary:weekly';

    protected $description = 'Envia por e-mail o resumo financeiro da semana de cada casa';

    public function handle(WeeklySummaryBuilder $builder, RecurringEntryService $recurring): int
    {
        $sent = 0;
        $failed = 0;

        House::query()->with('users')->each(function (House $house) use ($builder, $recurring, &$sent, &$failed) {
            $recipients = $house->users->filter(fn (User $user) => $user->weekly_summary);
            if ($recipients->isEmpty()) {
                return;
            }

            try {
                $recurring->generateForHouse($house);
                $summary = $builder->build($house);
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->warn("Falha ao montar o resumo da casa #{$house->id}: {$exception->getMessage()}");

                return;
            }
            if (! $builder->hasContent($summary)) {
                return;
            }

            foreach ($recipients as $user) {
                // Um e-mail com problema não pode impedir o resumo dos outros.
                try {
                    Mail::to($user)->send(new WeeklySummaryMail($summary, $user->name));
                    $sent++;
                } catch (Throwable $exception) {
                    $failed++;
                    report($exception);
                    $this->warn("Falha ao enviar para o usuário #{$user->id}: {$exception->getMessage()}");
                }
            }
        });

        $this->info("{$sent} resumo(s) enviado(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
