<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActiveProposalListBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_list_with_and_without_archive_index(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $owner = User::factory()->create();
        $this->actingAs($owner);

        DB::statement("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100000)
            INSERT INTO proposals (id, owner, share_token, snapshot, created_at, archived_at)
            SELECT i, ?, printf('%064x', i), ?, '2026-08-01', CASE WHEN i > 5000 THEN '2026-08-15' END FROM n",
            ['user:'.$owner->id, json_encode(['title' => 'Смета', 'client' => 'Клиент', 'total' => 10000], JSON_THROW_ON_ERROR)]);

        $index = require database_path('migrations/2026_11_29_000108_index_active_proposal_listing.php');
        $index->down();
        [$before, $original] = $this->measure();
        $index->up();
        [$after, $current] = $this->measure();

        $this->assertSame($original, $current);
        $this->assertCount(25, $current['items']);
        $this->assertSame(5000, $current['items'][0]['id']);
        $this->assertTrue($current['has_next']);
        printf("\nActive list p50 %.3f -> %.3f ms, p95 %.3f -> %.3f ms\n",
            ($before[14] + $before[15]) / 2, ($after[14] + $after[15]) / 2, $before[28], $after[28]);
    }

    private function measure(): array
    {
        $samples = [];
        for ($i = 0; $i < 35; $i++) {
            $start = hrtime(true);
            $response = $this->getJson('/api/proposal-list');
            $elapsed = (hrtime(true) - $start) / 1e6;
            $response->assertOk();
            if ($i >= 5) {
                $samples[] = $elapsed;
            }
        }
        sort($samples);

        return [$samples, $response->json()];
    }
}
