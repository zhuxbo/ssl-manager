<?php

namespace Tests\Feature\Documents;

use App\Services\Order\Document\ReviewState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CertumReviewStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_instance_id_is_persistent_and_reading_it_does_not_establish_upstream_contact(): void
    {
        $first = ReviewState::instanceId();
        $this->assertSame($first, ReviewState::instanceId());
        $this->assertDatabaseCount('certum_review_state', 1);
        $this->assertDatabaseCount('certum_review_sources', 0);
    }
}
