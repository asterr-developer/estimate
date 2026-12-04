<!doctype html>
<html lang="ru">
<head><meta charset="utf-8"><style>
body { font-family: "DejaVu Sans"; font-size: 12px; color: #203530; margin: 28px; }
h1 { font-size: 19px; } dt { font-weight: bold; } dd { margin: 3px 0 12px; }
</style></head>
<body>
<h1>Платёж по КП № {{ $row->id }} / {{ $payment + 1 }}</h1>
<p>{{ $snapshot['title'] }}</p>
<dl>
<dt>Подрядчик</dt><dd>{{ $snapshot['sender'] }}</dd>
<dt>Реквизиты подрядчика</dt><dd>{!! nl2br(e($snapshot['sender_details'])) !!}</dd>
<dt>Заказчик</dt><dd>{{ $snapshot['client'] }}</dd>
<dt>Назначение</dt><dd>{{ $entry['label'] }} по КП № {{ $row->id }}</dd>
<dt>Остаток к оплате</dt><dd>{{ number_format($entry['remaining'] / 100, 2, ',', ' ') }} руб.</dd>
@if(!empty($entry['due_on']))
<dt>Оплатить до</dt><dd>{{ $entry['due_on'] }}</dd>
@endif
</dl>
<p>Проверьте реквизиты перед переводом.</p>
</body>
</html>
