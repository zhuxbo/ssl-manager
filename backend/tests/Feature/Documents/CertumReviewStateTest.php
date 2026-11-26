<?php

namespace Tests\Feature\Documents;

use App\Services\Order\Document\ReviewState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CertumReviewStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_by_default_and_instance_and_cutover_survive_reloads(): void
    {
        $this->assertFalse(ReviewState::enabled());
        $this->assertDatabaseCount('certum_review_state', 0);

        config(['certum-review.enabled' => true]);
        $first = ReviewState::activate();
        $this->assertSame($first->instance_id, ReviewState::activate()->instance_id);
        $this->assertSame($first->enabled_at, ReviewState::activate()->enabled_at);

        config(['certum-review.enabled' => false]);
        ReviewState::pause();
        $this->assertNull(DB::table('certum_review_state')->value('enabled_at'));

        $this->travel(2)->minutes();
        config(['certum-review.enabled' => true]);
        $next = ReviewState::activate();
        $this->assertSame($first->instance_id, $next->instance_id);
        $this->assertGreaterThan($first->enabled_at, $next->enabled_at);
    }
}
