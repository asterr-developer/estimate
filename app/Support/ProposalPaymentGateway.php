<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class ProposalPaymentGateway
{
    public static function enabled(): bool
    {
        return filled(config('services.yookassa_test.shop'))
            && str_starts_with((string) config('services.yookassa_test.key'), 'test_');
    }

    public function create(object $attempt, object $proposal): array
    {
        return $this->request()->withHeader('Idempotence-Key', $attempt->id)->post('payments', [
            'amount' => ['value' => self::rubles((int) $attempt->amount), 'currency' => 'RUB'],
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => rtrim(config('app.url'), '/').'/p/'.$proposal->share_token.'?payment='.$attempt->id],
            'description' => 'Тестовый платёж по смете '.$proposal->id,
            'metadata' => ['attempt_id' => $attempt->id],
        ])->throw()->json();
    }

    public function fetch(string $externalId): array
    {
        return $this->request()->get('payments/'.$externalId)->throw()->json();
    }

    public static function matches(object $attempt, array $payment): bool
    {
        return ($payment['test'] ?? false) === true
            && ($payment['metadata']['attempt_id'] ?? null) === $attempt->id
            && ($payment['amount']['currency'] ?? null) === 'RUB'
            && ($payment['amount']['value'] ?? null) === self::rubles((int) $attempt->amount);
    }

    private static function rubles(int $amount): string
    {
        return sprintf('%d.%02d', intdiv($amount, 100), $amount % 100);
    }

    private function request(): PendingRequest
    {
        abort_unless(self::enabled(), 503, 'Тестовый магазин ЮKassa не настроен.');

        return Http::baseUrl('https://api.yookassa.ru/v3')->acceptJson()->asJson()->timeout(10)
            ->withBasicAuth(config('services.yookassa_test.shop'), config('services.yookassa_test.key'));
    }
}
