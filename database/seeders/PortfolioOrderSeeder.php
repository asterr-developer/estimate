<?php

namespace Database\Seeders;

use App\Http\Controllers\ProposalController;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PortfolioOrderSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new RuntimeException('Use a local portfolio workspace.');
        }

        $user = User::where('name', 'test')->sole();
        $title = 'Сайт студии «Точка света»';
        DB::transaction(function () use ($user, $title) {
            if (DB::table('proposals')->where('owner', 'user:'.$user->id)->where('snapshot->title', $title)->exists()) {
                return;
            }

            $controller = app(ProposalController::class);
            $payload = ['title' => $title, 'sender' => 'Студия Маяк', 'client' => 'Точка света', 'discount' => 0,
                'advance_percent' => 50];
            $publish = function (array $input, string $work, int $price, string $day) use ($controller, $user): array {
                $request = Request::create('/', 'POST', $input + ['lines' => [['name' => $work, 'price' => $price, 'quantity' => 1]]]);
                $request->setUserResolver(fn () => $user);
                $proposal = $controller->store($request)->getData(true);
                DB::table('proposals')->where('id', $proposal['id'])->update([
                    'created_at' => $day.' 10:00:00', 'accepted_at' => $day.' 14:30:00', 'accepted_by' => 'Анна Миронова',
                ]);
                return $proposal;
            };

            $first = $publish($payload, 'Проектирование и разработка сайта', 60000, '2026-08-05');
            DB::table('proposal_receipts')->insert(['proposal_id' => $first['id'], 'payment_index' => 0,
                'amount' => 3000000, 'paid_on' => '2026-08-06', 'reference' => 'Аванс по первой редакции',
                'request_id' => (string) Str::uuid(), 'created_at' => '2026-08-06 11:15:00']);
            $second = $publish($payload + ['revision_of' => $first['id']], 'Сайт с каталогом услуг', 72000, '2026-08-10');
            $publish(array_replace($payload, ['title' => 'Форма записи для «Точки света»', 'revision_of' => $second['id'],
                'change_type' => 'additional_work']), 'Форма записи и уведомление', 12000, '2026-08-19');
        }, 3);
    }
}
