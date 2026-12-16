<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Traits\ActsAsAdmin;
use Tests\Traits\ActsAsUser;
use Tests\Traits\CreatesTestData;

uses(RefreshDatabase::class, CreatesTestData::class, ActsAsUser::class, ActsAsAdmin::class);

test('订单详情及批量刷新返回审核时间线候选标记', function (string $role, string $validation) {
    $user = $this->createTestUser();
    $product = $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => $validation]);
    $order = $this->createTestOrder($user, $product);
    $this->createTestCert($order);
    if ($role === 'admin') {
        $this->actingAsAdmin();
        $prefix = '/api/admin/order/';
        $batch = 'data.0.review_candidate';
    } else {
        $this->actingAsUser($user);
        $prefix = '/api/order/';
        $batch = 'data.items.0.review_candidate';
    }
    $this->getJson($prefix.$order->id)->assertJsonPath('data.review_candidate', $validation === 'ov');
    $this->getJson($prefix.'batch?ids[]='.$order->id)->assertJsonPath($batch, $validation === 'ov');
})->with(['user', 'admin'])->with(['dv', 'ov']);
