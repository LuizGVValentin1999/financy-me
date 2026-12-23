@php
    $money = fn ($value) => 'R$ '.number_format((float) $value, 2, ',', '.');
@endphp
<x-mail::message>
# Olá, {{ $userName }}

Resumo da semana em **{{ $summary['house'] }}**.

<x-mail::table>
| | |
|:--|--:|
| Gastou nos últimos 7 dias | {{ $money($summary['spent_last_week']) }} |
| Recebeu nos últimos 7 dias | {{ $money($summary['received_last_week']) }} |
| Saldo hoje | {{ $money($summary['balance_today']) }} |
@if ($summary['projected_end_balance'] !== null)
| Previsão para o fim do mês | {{ $money($summary['projected_end_balance']) }} |
@endif
</x-mail::table>

@if ($summary['projected_end_balance'] !== null && $summary['projected_end_balance'] < 0)
**Atenção:** com o que ainda falta pagar, o saldo fica negativo no fim do mês.
@endif

@if (count($summary['overdue']) > 0)
## Atrasadas
@foreach ($summary['overdue'] as $entry)
- {{ $entry['description'] ?: 'Sem descrição' }}: {{ $money($entry['amount']) }} (venceu {{ \Carbon\Carbon::parse($entry['moved_at'])->format('d/m') }})
@endforeach
@endif

@if (count($summary['upcoming']) > 0)
## Próximos 7 dias
@foreach ($summary['upcoming'] as $entry)
- {{ $entry['date'] }} · {{ $entry['description'] }}: {{ $entry['direction'] === 'inflow' ? '+' : '-' }} {{ $money($entry['amount']) }}
@endforeach
@endif

@if (count($summary['budgets']) > 0)
## Orçamentos em alerta
@foreach ($summary['budgets'] as $budget)
- {{ $budget['category']['name'] }}: {{ $money($budget['spent']) }} de {{ $money($budget['budget']) }} ({{ $budget['percent'] }}%)
@endforeach
@endif

@if ($summary['pending_bank_transactions'] > 0)
Você tem **{{ $summary['pending_bank_transactions'] }}** transação(ões) do banco esperando conciliação: [conciliar agora]({{ $bankUrl }}).
@endif

<x-mail::button :url="$monthUrl">
Abrir meu mês
</x-mail::button>

<small>Não quer mais receber? Desligue em [Perfil]({{ $profileUrl }}).</small>
</x-mail::message>
