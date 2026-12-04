<!doctype html>
<html lang="ru">
<head><meta charset="utf-8"><style>
@page { margin: 18mm; }
body { color: #203530; font-family: "DejaVu Sans"; font-size: 11px; }
h1 { margin: 4px 0 10px; font-size: 19px; }
h2 { margin: 18px 0 6px; font-size: 12px; }
p { margin: 4px 0; }
.meta { color: #45635a; }
table { width: 100%; margin-top: 8px; border-collapse: collapse; }
td, th { text-align: left; padding: 6px 8px; border-bottom: 1px solid #c7d7cc; overflow-wrap: break-word; }
th, .due td { background: #e7f0e9; }
thead { display: table-header-group; }
tr { page-break-inside: avoid; }
.numeric { text-align: right; white-space: nowrap; }
</style></head>
<body>
<p class="meta">Подготовлено {{ $issuedOn }} · КП № {{ $row->id }}</p>
<h1>{{ isset($number) ? 'Счёт на оплату № '.$number : 'Черновик счёта на оплату' }}</h1>
<p>{{ $snapshot['title'] }}</p>

<h2>Стороны</h2>
<p><strong>Подрядчик</strong> · {{ $snapshot['sender'] }}</p>
<p>{!! nl2br(e($snapshot['sender_details'])) !!}</p>
<p><strong>Заказчик</strong> · {{ $snapshot['client'] }}</p>
@if(!empty($snapshot['client_details']))
<p>{!! nl2br(e($snapshot['client_details'])) !!}</p>
@endif

<h2>Состав работ по согласованному предложению</h2>
<table>
<thead><tr><th>Работа или услуга</th><th class="numeric">Количество</th></tr></thead>
<tbody>
@foreach($snapshot['lines'] as $line)
<tr><td>{{ $line['name'] }}</td><td class="numeric">{{ $line['quantity'] }} {{ $line['unit'] ?? '' }}</td></tr>
@endforeach
</tbody>
</table>

<h2>Расчёт оплаты</h2>
<table>
<tr><td>Согласованная сумма</td><td class="numeric">{{ $rubles($snapshot['total']) }}</td></tr>
<tr><td>Учтено поступлений</td><td class="numeric">{{ $rubles($summary['paid']) }}</td></tr>
<tr class="due"><td><strong>К оплате</strong></td><td class="numeric"><strong>{{ $rubles($summary['remaining']) }}</strong></td></tr>
</table>
<p class="meta">{{ isset($number) ? 'Сумма зафиксирована на дату выставления.' : 'Остаток на дату подготовки. Перед выставлением проверьте реквизиты и поступления.' }}</p>
</body>
</html>
