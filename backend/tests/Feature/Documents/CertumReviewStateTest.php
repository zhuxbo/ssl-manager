<?php

namespace Tests\Feature\Documents;

use App\Services\Order\Document\ReviewState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CertumReviewStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_instance_id_is_persistent_and_reading_it_does_not_establish_upstream_contact(): void
    {
        DB::table('certum_review_state')->delete();
        DB::enableQueryLog();
        $first = ReviewState::instanceId();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertStringContainsString('for update', end($queries));

        $this->assertSame($first, ReviewState::instanceId());
        $this->assertDatabaseCount('certum_review_state', 1);
        $this->assertDatabaseCount('certum_review_sources', 0);
    }

    public function test_atomic_creation_takes_the_write_lock_before_reading_existing_values(): void
    {
        $cases = [
            ['certum_review_sources', ['source' => str_repeat('a', 64)], 'connected_at', ['connected_at' => '2026-11-27 00:00:00.000000']],
            ['certum_review_order_streams', ['order_id' => 7], 'through', []],
            ['certum_review_callback_slots', ['slot' => str_repeat('b', 64)], 'next_at', ['next_at' => '2026-11-27 00:00:10.000000']],
        ];
        foreach ($cases as [$table, $key, $column, $defaults]) {
            $created = ReviewState::lockedValue($table, $key, $column, $defaults);
            $this->assertDatabaseCount($table, 1);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $again = ReviewState::lockedValue($table, $key, $column, $defaults);
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            $this->assertEquals($created, $again);
            $this->assertCount(2, $queries);
            $this->assertStringContainsString('on duplicate key update', $queries[0]);
            $this->assertStringContainsString('for update', $queries[1]);
        }
        $this->assertSame('2026-11-27 00:00:00.000000', ReviewState::connectedAt(str_repeat('a', 64), '2030-01-01 00:00:00.000000'));
    }
}
