<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Счёт на оплату | Смета</title>
    <style>
        body { margin: 0; background: #e7efe8; color: #203b32; font: 16px/1.5 system-ui, sans-serif; }
        main { box-sizing: border-box; max-width: 42rem; margin: clamp(1rem, 7vw, 4rem) auto; padding: 1rem; }
        article { overflow-wrap: anywhere; background: #fff; padding: clamp(1.15rem, 5vw, 2rem); border: 1px solid #bfcec2; border-radius: 1rem; }
        h1 { margin: 0 0 .45rem; line-height: 1.15; font-size: clamp(1.6rem, 5vw, 2rem); }
        dl { padding: .8rem 1rem; border-radius: .65rem; background: #edf4ee; }
        dd { margin: 0 0 .6rem; font-weight: 720; font-variant-numeric: tabular-nums; }
        dd:last-child { margin-bottom: 0; }
        a { display: inline-block; padding: .7rem .95rem; border-radius: .55rem; background: #245849; color: #fff; font-weight: 700; }
        a:focus-visible { outline: 2px solid #245849; outline-offset: 3px; }
    </style>
</head>
<body>
<main><article>
    @if($unavailable)
        <h1>Счёт недоступен</h1>
        <p>{{ $unavailable }} Запросите актуальный счёт у подрядчика.</p>
    @else
        <h1>Счёт № {{ $number }}</h1>
        <p>{{ $title }} · от {{ $issuedOn }}</p>
        <dl>
            <dt>Выставлено по счёту</dt><dd>{{ $rubles($issuedAmount) }}</dd>
            <dt>Текущий остаток по смете</dt><dd>{{ $rubles($remaining) }}</dd>
        </dl>
        @if($remaining === 0)
            <p>По смете нет остатка к оплате.</p>
        @elseif($remaining !== $issuedAmount)
            <p>Остаток изменился после выставления счёта. Уточните сумму перевода у подрядчика.</p>
        @endif
        <a href="{{ $pdfPath }}">Скачать счёт PDF</a>
    @endif
</article></main>
</body>
</html>
