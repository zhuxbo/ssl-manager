<?php

use App\Jobs\TaskJob;
use App\Models\Admin;
use App\Models\AutoDeployReport;
use App\Models\Cert;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Setting;
use App\Models\SettingGroup;
use App\Models\Task;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Notification\NotificationCenter;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use App\Services\Order\Utils\CsrUtil;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\ActsAsAdmin;
use Tests\Traits\CreatesTestData;
use Tests\Traits\MocksExternalApis;

uses(ActsAsAdmin::class);
uses(MocksExternalApis::class);
uses(CreatesTestData::class);
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = Admin::factory()->create();
    $this->user = User::factory()->create();
    $this->product = Product::factory()->create();
});

function createOrderWithCert(string $status = 'pending', array $orderOverrides = [], array $certOverrides = []): array
{
    $order = Order::factory()->create(array_merge([
        'user_id' => test()->user->id,
        'product_id' => test()->product->id,
    ], $orderOverrides));

    $cert = Cert::factory()->create(array_merge([
        'order_id' => $order->id,
        'status' => $status,
    ], $certOverrides));

    $order->update(['latest_cert_id' => $cert->id]);

    return [$order, $cert];
}

test('管理员可以获取订单列表', function () {
    [$order, $cert] = createOrderWithCert('pending');

    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order');

    $response->assertOk()->assertJson(['code' => 1]);
    $response->assertJsonStructure(['data' => ['items', 'total', 'pageSize', 'currentPage']]);
    expect($response->json('data.total'))->toBe(1);
    expect($response->json('data.items'))->toHaveCount(1);
    expect($response->json('data.items.0.id'))->toBe($order->id);
});

test('管理员可以筛选活动中的订单', function () {
    createOrderWithCert('active');
    createOrderWithCert('cancelled');

    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order?statusSet=activating');

    $response->assertOk()->assertJson(['code' => 1]);
    expect($response->json('data.total'))->toBe(1);
});

test('管理员可以筛选已存档的订单', function () {
    createOrderWithCert('active');
    createOrderWithCert('cancelled');

    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order?statusSet=archived');

    $response->assertOk()->assertJson(['code' => 1]);
    expect($response->json('data.total'))->toBe(1);
});

test('订单列表拒绝无意义的当前状态筛选', function (string $status) {
    $this->actingAsAdmin($this->admin)
        ->getJson("/api/admin/order?status=$status")
        ->assertOk()
        ->assertJson(['code' => 0])
        ->assertJsonValidationErrors('status');
})->with(['replaced', 'reissued']);

test('管理员可以通过快速搜索筛选订单', function () {
    [$order, $cert] = createOrderWithCert('pending', ['remark' => 'special order']);
    createOrderWithCert('pending');

    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order?quickSearch=special');

    $response->assertOk()->assertJson(['code' => 1]);
    expect($response->json('data.total'))->toBe(1);
    expect($response->json('data.items.0.id'))->toBe($order->id);
});

test('管理员可以按用户ID筛选订单', function () {
    createOrderWithCert('pending');
    $otherUser = User::factory()->create();
    $otherOrder = Order::factory()->create(['user_id' => $otherUser->id, 'product_id' => $this->product->id]);
    $otherCert = Cert::factory()->create(['order_id' => $otherOrder->id, 'status' => 'pending']);
    $otherOrder->update(['latest_cert_id' => $otherCert->id]);

    $response = $this->actingAsAdmin($this->admin)->getJson("/api/admin/order?user_id={$this->user->id}");

    $response->assertOk()->assertJson(['code' => 1]);
    expect($response->json('data.total'))->toBe(1);
    expect($response->json('data.items.0.user_id'))->toBe($this->user->id);
});

test('列表返回 period_from period_till 和证书时间字段', function () {
    [$order, $cert] = createOrderWithCert('active', [
        'period_from' => now(),
        'period_till' => now()->addYear(),
    ], [
        'issued_at' => now(),
        'expires_at' => now()->addYear(),
    ]);

    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order?statusSet=all');

    $response->assertOk()->assertJson(['code' => 1]);
    $item = collect($response->json('data.items'))->firstWhere('id', $order->id);
    expect($item)->not->toBeNull()
        ->and($item)->toHaveKeys(['period_from', 'period_till'])
        ->and($item['latest_cert'])->toHaveKeys(['issued_at', 'expires_at']);
});

test('列表支持按 period_till 排序', function () {
    [$olderOrder] = createOrderWithCert('active', ['period_till' => now()->addMonths(6)]);
    [$newerOrder] = createOrderWithCert('active', ['period_till' => now()->addYear()]);

    $response = $this->actingAsAdmin($this->admin)
        ->getJson('/api/admin/order?statusSet=all&sort_prop=period_till&sort_order=asc');

    $response->assertOk()->assertJson(['code' => 1]);
    $ids = collect($response->json('data.items'))->pluck('id')->all();
    expect(array_search($olderOrder->id, $ids))->toBeLessThan(array_search($newerOrder->id, $ids));
});

test('列表支持按 expires_at 排序', function () {
    [$olderOrder] = createOrderWithCert('active', [], ['expires_at' => now()->addMonths(6)]);
    [$newerOrder] = createOrderWithCert('active', [], ['expires_at' => now()->addYear()]);

    $response = $this->actingAsAdmin($this->admin)
        ->getJson('/api/admin/order?statusSet=all&sort_prop=expires_at&sort_order=asc');

    $response->assertOk()->assertJson(['code' => 1]);
    $ids = collect($response->json('data.items'))->pluck('id')->all();
    expect(array_search($olderOrder->id, $ids))->toBeLessThan(array_search($newerOrder->id, $ids));
});

test('管理员可以查看订单详情', function () {
    [$order] = createOrderWithCert('pending');
    AutoDeployReport::create([
        'order_id' => $order->id,
        'cert_id' => $order->latest_cert_id,
        'status' => 'failure',
        'ip' => '2001:db8::8',
        'message' => 'Connection refused',
    ]);

    $response = $this->actingAsAdmin($this->admin)->getJson("/api/admin/order/$order->id");

    $response->assertOk()->assertJson(['code' => 1]);
    $response->assertJsonPath('data.id', $order->id);
    expect($response->json('data'))->not->toHaveKey('auto_deploy_reports');
});

test('查看不存在的订单返回错误', function () {
    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order/99999');

    $response->assertOk()->assertJson(['code' => 0]);
});

test('管理员可以创建新订单', function () {
    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('new')
        ->once()
        ->withArgs(function (array $params): bool {
            return $params['action'] === 'new'
                && $params['channel'] === 'admin'
                && $params['user_id'] === test()->user->id
                && $params['product_id'] === test()->product->id
                && $params['period'] === 12
                && $params['common_name'] === 'test.com';
        });
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson('/api/admin/order/new', [
        'user_id' => $this->user->id,
        'product_id' => $this->product->id,
        'period' => 12,
        'common_name' => 'test.com',
        'dcv' => [['domain' => 'test.com', 'method' => 'txt']],
    ]);

    $response->assertOk();
});

test('管理员可以支付订单', function () {
    [$order, $cert] = createOrderWithCert('unpaid');

    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('pay')
        ->once()
        ->with($order->id, true, true);
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/pay/$order->id");

    $response->assertOk();
});

test('管理员可以提交订单', function () {
    [$order, $cert] = createOrderWithCert('pending');

    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('commit')
        ->once()
        ->with($order->id);
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/commit/$order->id");

    $response->assertOk();
});

test('管理员可以同步订单', function () {
    [$order, $cert] = createOrderWithCert('processing');

    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('sync')
        ->once()
        ->with($order->id);
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/sync/$order->id");

    $response->assertOk();
});

test('管理员可以提交取消订单', function () {
    [$order, $cert] = createOrderWithCert('active');

    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('commitCancel')
        ->once()
        ->with($order->id);
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/commit-cancel/$order->id");

    $response->assertOk();
});

// ==================== 真实接线 happy path（不 mock Action）====================
//
// 上面的 pay/commit/sync/commit-cancel 用例 mock 了 Action，只验证「控制器调到了
// Action 方法 + 入参对」。这里补一条端到端：不 mock Action，真实跑 charge → commit，
// 仅 mock 最底层上游 Api（Action::__construct 走 app(Api::class)，容器替身生效），
// 验证「pay/{id} → charge 真实扣费 + 锁内入账 → commit 真实写 api_id/status」整条接线。

/**
 * 造一个待扣费订单：unpaid 证书（action=new）+ 指定金额，挂上 latest_cert_id。
 * 建 ProductPrice 让 charge 组装交易备注走真实价格路径。
 */
function createAdminUnpaidOrder(User $user, Product $product, string $amount): array
{
    ProductPrice::firstOrCreate(
        ['product_id' => $product->id, 'level_code' => 'standard', 'period' => 12],
        ['price' => $amount, 'alternative_standard_price' => '10.00', 'alternative_wildcard_price' => '20.00'],
    );

    $order = Order::factory()->create([
        'user_id' => $user->id,
        'product_id' => $product->id,
        'period' => 12,
        'amount' => $amount,
    ]);

    $cert = Cert::factory()->create([
        'order_id' => $order->id,
        'status' => 'unpaid',
        'action' => 'new',
        'amount' => $amount,
        'standard_count' => 1,
        'wildcard_count' => 0,
    ]);

    $order->update(['latest_cert_id' => $cert->id]);
    $order->refresh();

    return [$order, $cert];
}

test('管理员 pay→commit 端到端：真实扣费 + 真实提交上游（不 mock Action）', function () {
    $user = $this->createTestUser(['balance' => '100.00']);
    $product = Product::factory()->create();
    [$order, $cert] = createAdminUnpaidOrder($user, $product, '100.00');

    // mock 最底层上游 Api（commit 内 $this->api->new($data)）：返回带 api_id 的成功响应
    $mockApi = Mockery::mock(Api::class);
    $mockApi->shouldReceive('new')
        ->once()
        ->andReturn([
            'code' => 1,
            'data' => [
                'api_id' => 'CA-ADMIN-123',
                'cert_apply_status' => 0,
                'dcv' => [['domain' => 'test.com', 'method' => 'txt']],
                'validation' => [],
            ],
        ]);
    $this->app->instance(Api::class, $mockApi);

    // issue_verify=false 跳过 DNS 网络校验；commit=true（默认）→ 扣费成功后立即提交
    $response = $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/pay/$order->id", [
        'issue_verify' => false,
    ]);

    $response->assertOk()->assertJson(['code' => 1]);

    // 真实扣费：余额 100 → 0，且产生一条 type=order 的扣费流水（-100）
    $user->refresh();
    expect((float) $user->balance)->toBe(0.0);
    $tx = Transaction::where('transaction_id', $order->id)->where('type', 'order')->get();
    expect($tx)->toHaveCount(1)
        ->and((float) $tx->first()->amount)->toBe(-100.0);

    // 真实提交：cert 写回上游 api_id，状态 unpaid → pending → processing
    $cert->refresh();
    expect($cert->status)->toBe('processing')
        ->and($cert->api_id)->toBe('CA-ADMIN-123');
});

test('管理员可以添加订单备注', function () {
    [$order, $cert] = createOrderWithCert('pending');

    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('remark')
        ->once()
        ->with($order->id, '测试备注', 'admin_remark');
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/remark/$order->id", [
        'remark' => '测试备注',
    ]);

    $response->assertOk();
});

test('管理员可以转移订单', function () {
    $mockAction = Mockery::mock(Action::class);
    $mockAction->shouldReceive('transfer')
        ->once()
        ->withArgs(function (array $params): bool {
            return $params['order_id'] === 1
                && $params['user_id'] === test()->user->id;
        });
    $this->app->instance(Action::class, $mockAction);

    $response = $this->actingAsAdmin($this->admin)->postJson('/api/admin/order/transfer', [
        'order_id' => 1,
        'user_id' => $this->user->id,
    ]);

    $response->assertOk();
});

test('管理员可以修改未支付订单价格', function () {
    [$order, $cert] = createOrderWithCert('unpaid');

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/amount/$order->id", [
        'amount' => '200.00',
    ]);

    $response->assertOk()->assertJson(['code' => 1]);

    $cert->refresh();
    expect($cert->amount)->toBe('200.00');
});

test('管理员修改零元订单价格受隐藏开关控制', function (bool $enabled) {
    $group = SettingGroup::firstOrCreate(
        ['name' => 'site'],
        ['title' => '站点设置', 'weight' => 1],
    );
    Setting::where('group_id', $group->id)->where('key', 'allowZeroAmountOrder')->delete();
    if ($enabled) {
        Setting::create([
            'group_id' => $group->id,
            'key' => 'allowZeroAmountOrder',
            'type' => 'boolean',
            'value' => true,
            'weight' => 0,
        ]);
    }
    Setting::clearGroupCache($group->id);
    [$order, $cert] = createOrderWithCert('unpaid', [], ['action' => 'new', 'amount' => '10.00']);

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/amount/$order->id", [
        'amount' => '0.00',
    ]);

    $response->assertOk()->assertJson(['code' => $enabled ? 1 : 0]);
    expect($cert->fresh()->amount)->toBe($enabled ? '0.00' : '10.00');
})->with([
    '默认关闭' => [false],
    '显式开启' => [true],
]);

test('管理员不能修改已支付订单价格', function () {
    [$order, $cert] = createOrderWithCert('active');

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/amount/$order->id", [
        'amount' => '200.00',
    ]);

    $response->assertOk()->assertJson(['code' => 0]);
    expect($cert->fresh()->amount)->not->toBe('200.00');
});

test('管理员可以修改未支付订单的申请信息快照', function () {
    [$order] = createOrderWithCert('unpaid', [
        'organization' => [
            'name' => '旧企业',
            'registration_number' => 'OLD-CODE',
            'phone' => '01012345678',
            'address' => '旧地址',
            'city' => '北京市',
            'state' => '北京市',
            'country' => 'CN',
            'postcode' => '100000',
        ],
        'contact' => [
            'first_name' => '三',
            'last_name' => '张',
            'title' => '经理',
            'email' => 'old@example.com',
            'phone' => '13800000000',
        ],
    ]);

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/applicant/$order->id", [
        'organization' => [
            'name' => '新企业',
            'registration_number' => 'NEW-CODE',
            'phone' => '01087654321',
            'address' => '新地址',
            'city' => '上海市',
            'state' => '上海市',
            'country' => 'CN',
            'postcode' => '200000',
        ],
        'contact' => [
            'first_name' => '四',
            'last_name' => '李',
            'title' => '负责人',
            'email' => 'new@example.com',
            'phone' => '13900000000',
        ],
    ]);

    $response->assertOk()
        ->assertJson(['code' => 1])
        ->assertJsonPath('data.organization.name', '新企业')
        ->assertJsonPath('data.contact.email', 'new@example.com');

    $order->refresh();
    expect($order->organization['name'])->toBe('新企业')
        ->and($order->contact['email'])->toBe('new@example.com');
});

test('管理员可以修改 pending 订单的申请信息快照', function () {
    [$order] = createOrderWithCert('pending', [
        'contact' => [
            'first_name' => '三',
            'last_name' => '张',
            'title' => '经理',
            'email' => 'old@example.com',
            'phone' => '13800000000',
        ],
    ]);

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/applicant/$order->id", [
        'contact' => [
            'first_name' => '四',
            'last_name' => '李',
            'title' => '负责人',
            'email' => 'new@example.com',
            'phone' => '13900000000',
        ],
    ]);

    $response->assertOk()
        ->assertJson(['code' => 1])
        ->assertJsonPath('data.contact.email', 'new@example.com');

    expect($order->fresh()->contact['email'])->toBe('new@example.com');
});

test('管理员修改申请信息时企业和联系人电话可以使用纯数字', function () {
    [$order] = createOrderWithCert('unpaid', [
        'organization' => [
            'name' => '旧企业',
            'registration_number' => 'OLD-CODE',
            'phone' => '01012345678',
            'address' => '旧地址',
            'city' => '北京市',
            'state' => '北京市',
            'country' => 'CN',
            'postcode' => '100000',
        ],
        'contact' => [
            'first_name' => '三',
            'last_name' => '张',
            'title' => '经理',
            'email' => 'old@example.com',
            'phone' => '13800000000',
        ],
    ]);

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/applicant/$order->id", [
        'organization' => [
            'name' => '新企业',
            'registration_number' => 'NEW-CODE',
            'phone' => 1087654321,
            'address' => '新地址',
            'city' => '上海市',
            'state' => '上海市',
            'country' => 'CN',
            'postcode' => '200000',
        ],
        'contact' => [
            'first_name' => '四',
            'last_name' => '李',
            'title' => '负责人',
            'email' => 'new@example.com',
            'phone' => 13900000000,
        ],
    ]);

    $response->assertOk()->assertJson(['code' => 1]);

    $order->refresh();
    expect($order->organization['phone'])->toBe(1087654321)
        ->and($order->contact['phone'])->toBe(13900000000);
});

test('管理员不能修改非未支付订单的申请信息快照', function () {
    [$order] = createOrderWithCert('active', [
        'contact' => [
            'first_name' => '三',
            'last_name' => '张',
            'title' => '经理',
            'email' => 'old@example.com',
            'phone' => '13800000000',
        ],
    ]);

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/applicant/$order->id", [
        'contact' => [
            'first_name' => '四',
            'last_name' => '李',
            'title' => '负责人',
            'email' => 'new@example.com',
            'phone' => '13900000000',
        ],
    ]);

    $response->assertOk()->assertJson(['code' => 0]);
    expect($order->fresh()->contact['email'])->toBe('old@example.com');
});

test('管理员不能为未支付订单新增原本不存在的申请信息快照', function () {
    [$order] = createOrderWithCert('unpaid', ['organization' => null]);

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/applicant/$order->id", [
        'organization' => [
            'name' => '新企业',
            'registration_number' => 'NEW-CODE',
            'phone' => '01087654321',
            'address' => '新地址',
            'city' => '上海市',
            'state' => '上海市',
            'country' => 'CN',
            'postcode' => '200000',
        ],
    ]);

    $response->assertOk()->assertJson(['code' => 0]);
    expect($order->fresh()->organization)->toBeNull();
});

test('管理员修改未支付订单申请信息时会校验字段', function () {
    [$order] = createOrderWithCert('unpaid', [
        'organization' => [
            'name' => '旧企业',
            'registration_number' => 'OLD-CODE',
            'phone' => '01012345678',
            'address' => '旧地址',
            'city' => '北京市',
            'state' => '北京市',
            'country' => 'CN',
            'postcode' => '100000',
        ],
        'contact' => [
            'first_name' => '三',
            'last_name' => '张',
            'title' => '经理',
            'email' => 'old@example.com',
            'phone' => '13800000000',
        ],
    ]);

    $validContact = [
        'first_name' => '四',
        'last_name' => '李',
        'title' => '负责人',
        'email' => 'new@example.com',
        'phone' => '13900000000',
    ];
    $validOrganization = [
        'name' => '新企业',
        'registration_number' => 'NEW-CODE',
        'phone' => '01087654321',
        'address' => '新地址',
        'city' => '上海市',
        'state' => '上海市',
        'country' => 'CN',
        'postcode' => '200000',
    ];
    $invalidPayloads = [
        ['contact' => array_replace($validContact, ['email' => 'invalid-email'])],
        ['contact' => array_replace($validContact, ['phone' => 'abcde'])],
        ['contact' => array_replace($validContact, ['phone' => 12345.6])],
        ['contact' => array_replace($validContact, ['first_name' => ['四']])],
        ['contact' => array_replace($validContact, ['first_name' => 123])],
        ['organization' => array_replace($validOrganization, ['country' => 'China'])],
        ['organization' => array_replace($validOrganization, ['phone' => 12345.6])],
        ['organization' => array_replace($validOrganization, ['name' => 123456])],
        ['organization' => array_replace($validOrganization, ['postcode' => ''])],
    ];

    foreach ($invalidPayloads as $payload) {
        $response = $this->actingAsAdmin($this->admin)->patchJson(
            "/api/admin/order/applicant/$order->id",
            $payload
        );

        $response->assertOk()->assertJson(['code' => 0]);
        expect($response->json('errors'))->not->toBeEmpty();
    }

    $order->refresh();
    expect($order->organization)->toMatchArray([
        'country' => 'CN',
        'postcode' => '100000',
    ])->and($order->contact)->toMatchArray([
        'email' => 'old@example.com',
        'phone' => '13800000000',
    ]);
});

test('管理员可以更新订单自动续费设置', function () {
    [$order, $cert] = createOrderWithCert('active');

    $response = $this->actingAsAdmin($this->admin)->patchJson("/api/admin/order/auto-settings/$order->id", [
        'auto_renew' => true,
        'auto_reissue' => false,
    ]);

    $response->assertOk()->assertJson(['code' => 1]);
    $response->assertJsonPath('data.auto_renew', true);
    $response->assertJsonPath('data.auto_reissue', false);

    $order->refresh();
    expect((bool) $order->auto_renew)->toBeTrue();
    expect((bool) $order->auto_reissue)->toBeFalse();
});

test('管理员可以批量获取订单', function () {
    [$order1, $cert1] = createOrderWithCert('pending');
    [$order2, $cert2] = createOrderWithCert('active');

    $response = $this->actingAsAdmin($this->admin)->getJson('/api/admin/order/batch?ids[]='.$order1->id.'&ids[]='.$order2->id);

    $response->assertOk()->assertJson(['code' => 1]);
    expect($response->json('data'))->toHaveCount(2);
    $returnedIds = array_column($response->json('data'), 'id');
    sort($returnedIds);
    $expectedIds = [$order1->id, $order2->id];
    sort($expectedIds);
    expect($returnedIds)->toBe($expectedIds);
});

test('未认证用户无法访问订单管理', function () {
    $response = $this->getJson('/api/admin/order');

    $response->assertUnauthorized();
});

// sendActive() 测试：路由由 GET 收紧为 POST，email 随之从 query 移到 body
test('管理员发送激活邮件：email 从请求体读取', function () {
    [$order] = createOrderWithCert('active');

    $captured = null;
    $mockCenter = Mockery::mock(NotificationCenter::class);
    $mockCenter->shouldReceive('dispatch')->once()
        ->andReturnUsing(function ($intent) use (&$captured) {
            $captured = $intent;
        });
    $this->app->instance(NotificationCenter::class, $mockCenter);

    $this->actingAsAdmin($this->admin)
        ->postJson("/api/admin/order/send-active/$order->id", ['email' => 'custom@example.com'])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect($captured)->not->toBeNull()
        ->and($captured->code)->toBe('cert_issued')
        ->and($captured->notifiableId)->toBe($this->user->id)
        ->and($captured->context['order_id'])->toBe($order->id)
        ->and($captured->context['email'])->toBe('custom@example.com');
});

test('管理员发送激活邮件：不传 email 回落订单用户邮箱', function () {
    [$order] = createOrderWithCert('active');

    $captured = null;
    $mockCenter = Mockery::mock(NotificationCenter::class);
    $mockCenter->shouldReceive('dispatch')->once()
        ->andReturnUsing(function ($intent) use (&$captured) {
            $captured = $intent;
        });
    $this->app->instance(NotificationCenter::class, $mockCenter);

    $this->actingAsAdmin($this->admin)
        ->postJson("/api/admin/order/send-active/$order->id")
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect($captured->context['email'])->toBe($this->user->email);
});

test('管理员发送激活邮件：订单不存在返回错误且不发通知', function () {
    $mockCenter = Mockery::mock(NotificationCenter::class);
    $mockCenter->shouldNotReceive('dispatch');
    $this->app->instance(NotificationCenter::class, $mockCenter);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/send-active/99999')
        ->assertOk()
        ->assertJson(['code' => 0]);
});

test('管理员不能为 CodeSign 或 DocSign 手工发送系统签发通知', function (string $productType) {
    $this->product->update(['product_type' => $productType]);
    [$order] = createOrderWithCert('active');
    $mockCenter = Mockery::mock(NotificationCenter::class);
    $mockCenter->shouldNotReceive('dispatch');
    $this->app->instance(NotificationCenter::class, $mockCenter);

    $this->actingAsAdmin($this->admin)
        ->postJson("/api/admin/order/send-active/$order->id")
        ->assertOk()
        ->assertJson([
            'code' => 0,
            'msg' => '代码签名和文档签名不发送签发通知',
        ]);
})->with([Product::TYPE_CODESIGN, Product::TYPE_DOCSIGN]);

test('管理员发送激活邮件：旧 GET 入口已下线（副作用端点不挂 GET）', function () {
    [$order] = createOrderWithCert('active');

    $this->actingAsAdmin($this->admin)
        ->getJson("/api/admin/order/send-active/$order->id")
        ->assertStatus(405);
});

test('管理员支持单笔和批量撤回超时取消订单', function () {
    Queue::fake();
    [$order, $cert] = createOrderWithCert('cancelling', [], ['updated_at' => now()->subMinutes(2)]);
    $this->actingAsAdmin($this->admin)->getJson('/api/admin/order')->assertOk()
        ->assertJsonPath('data.items.0.latest_cert.updated_at', $cert->toArray()['updated_at']);
    $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/revoke-cancel/$order->id")
        ->assertOk()->assertJson(['code' => 1]);
    expect($cert->fresh()->status)->toBe('approving');
    [$batch, $batchCert] = createOrderWithCert('cancelling', [], ['updated_at' => now()->subMinutes(2)]);
    $this->actingAsAdmin($this->admin)->postJson('/api/admin/order/batch-revoke-cancel', ['ids' => [$batch->id]])
        ->assertOk()->assertJson(['code' => 1]);
    expect($batchCert->fresh()->status)->toBe('approving');
});

test('管理员详情可重试取消并创建缺失任务', function () {
    Queue::fake();
    [$order] = createOrderWithCert('cancelling', [], ['updated_at' => now()->subMinutes(2)]);
    $this->actingAsAdmin($this->admin)->postJson("/api/admin/order/retry-cancel/$order->id")
        ->assertOk()->assertJson(['code' => 1]);
    expect(Task::where('order_id', $order->id)->where('action', 'cancel')->where('status', 'executing')->count())->toBe(1);
    Queue::assertPushed(TaskJob::class, 1);
});

test('管理员批量重签沿用原域名与验证方式，跳过不可重签订单', function () {
    ProductPrice::firstOrCreate(
        ['product_id' => $this->product->id, 'level_code' => 'standard', 'period' => 12],
        ['price' => '10.00', 'alternative_standard_price' => '10.00', 'alternative_wildcard_price' => '20.00'],
    );
    $this->mockSdk();

    [$order, $cert] = createOrderWithCert('active', [], [
        'alternative_names' => 'batch-reissue.example.com',
        'common_name' => 'batch-reissue.example.com',
        'dcv' => ['method' => 'http'],
    ]);
    [$pendingOrder, $pendingCert] = createOrderWithCert('pending');
    $noReissueProduct = Product::factory()->create(['reissue' => 0]);
    [$noReissueOrder, $noReissueCert] = createOrderWithCert('active', ['product_id' => $noReissueProduct->id]);

    $response = $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => [$order->id, $pendingOrder->id, $noReissueOrder->id]])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $order->refresh();
    $newCert = Cert::find($order->latest_cert_id);

    expect(array_map('intval', $response->json('data.succeeded')))->toBe([$order->id])
        ->and($response->json('data.failed'))->toBe([])
        ->and($cert->fresh()->status)->toBe('reissued')
        ->and($newCert->id)->not->toBe($cert->id)
        ->and($newCert->action)->toBe('reissue')
        ->and($newCert->channel)->toBe('admin')
        ->and($newCert->status)->toBe('pending')
        ->and($newCert->amount)->toBe('0.00')
        ->and($newCert->alternative_names)->toBe('batch-reissue.example.com')
        ->and($newCert->dcv['method'] ?? null)->toBe('http')
        ->and($pendingCert->fresh()->status)->toBe('pending')
        ->and($noReissueCert->fresh()->status)->toBe('active');
});

test('管理员批量重签单条失败不影响其他订单并返回失败明细', function () {
    ProductPrice::firstOrCreate(
        ['product_id' => $this->product->id, 'level_code' => 'standard', 'period' => 12],
        ['price' => '10.00', 'alternative_standard_price' => '10.00', 'alternative_wildcard_price' => '20.00'],
    );
    $this->mockSdk();

    [$okOrder, $okCert] = createOrderWithCert('active', [], ['alternative_names' => 'ok.example.com']);
    // 产品没有可用验证方式：重签参数校验必然失败
    $brokenProduct = Product::factory()->create(['validation_methods' => []]);
    [$badOrder, $badCert] = createOrderWithCert('active', ['product_id' => $brokenProduct->id]);

    $response = $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => [$okOrder->id, $badOrder->id]])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(array_map('intval', $response->json('data.succeeded')))->toBe([$okOrder->id])
        ->and((int) $response->json('data.failed.0.id'))->toBe($badOrder->id)
        ->and($response->json('data.failed.0.msg'))->toContain('验证方法')
        ->and($okCert->fresh()->status)->toBe('reissued')
        ->and($badCert->fresh()->status)->toBe('active');
});

test('管理员批量重签全部失败时返回具体错误', function () {
    $brokenProduct = Product::factory()->create(['validation_methods' => []]);
    [$order1] = createOrderWithCert('active', ['product_id' => $brokenProduct->id]);
    [$order2] = createOrderWithCert('active', ['product_id' => $brokenProduct->id]);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => [$order1->id]])
        ->assertOk()
        ->assertJson(['code' => 0])
        ->assertJsonPath('msg', fn (string $msg) => str_contains($msg, '验证方法'));

    $multiResponse = $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => [$order1->id, $order2->id]])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '全部订单重签失败']);

    expect($multiResponse->json('errors'))
        ->toBeArray()
        ->toHaveCount(2)
        ->and($multiResponse->json('errors.0'))->toContain("订单 #{$order1->id}：")
        ->and($multiResponse->json('errors.1'))->toContain("订单 #{$order2->id}：");
});

test('管理员批量重签复用 CSR 时保留原私钥，不可复用时重新生成', function () {
    $this->mockSdk();
    $pair = CsrUtil::generate([
        'domains' => 'reuse.example.com',
        'product' => ['product_type' => Product::TYPE_SSL],
    ]);

    $reuseProduct = Product::factory()->create(['reuse_csr' => 1]);
    [$reuseOrder, $reuseCert] = createOrderWithCert('active', ['product_id' => $reuseProduct->id], [
        'common_name' => 'reuse.example.com',
        'alternative_names' => 'reuse.example.com',
        'csr' => $pair['csr'],
        'private_key' => $pair['private_key'],
        'dcv' => ['method' => 'TXT'],
    ]);

    $freshProduct = Product::factory()->create(['reuse_csr' => 0]);
    [$freshOrder, $freshCert] = createOrderWithCert('active', ['product_id' => $freshProduct->id], [
        'common_name' => 'fresh.example.com',
        'alternative_names' => 'fresh.example.com',
        'csr' => $pair['csr'],
        'private_key' => $pair['private_key'],
        'dcv' => ['method' => 'txt'],
    ]);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => [$reuseOrder->id, $freshOrder->id]])
        ->assertOk()
        ->assertJson(['code' => 1]);

    $newReuseCert = Cert::find($reuseOrder->fresh()->latest_cert_id);
    $newFreshCert = Cert::find($freshOrder->fresh()->latest_cert_id);

    expect($newReuseCert->csr)->toBe($pair['csr'])
        ->and($newReuseCert->private_key)->toBe($pair['private_key'])
        ->and($newReuseCert->dcv['method'] ?? null)->toBe('txt')
        ->and($newFreshCert->csr)->not->toBe($pair['csr'])
        ->and($newFreshCert->private_key)->not->toBe($pair['private_key'])
        ->and($newFreshCert->private_key)->not->toBeNull();
});

test('管理员批量重签按域名类型安全回退验证方式并跳过非 SSL 产品', function () {
    $this->mockSdk();

    // IP 证书：产品支持 delegation/txt/http，原方式缺失时必须回退到 http
    $ipProduct = Product::factory()->create([
        'common_name_types' => ['ipv4'],
        'alternative_name_types' => ['ipv4'],
        'validation_methods' => ['delegation', 'txt', 'http'],
        'reuse_csr' => 0,
    ]);
    [$ipOrder] = createOrderWithCert('active', ['product_id' => $ipProduct->id], [
        'common_name' => '1.2.3.4',
        'alternative_names' => '1.2.3.4',
        'dcv' => ['method' => 'https'],
    ]);

    // 通配符证书：产品仅支持 http/admin，原方式不可用时避开 http 回退到 admin
    $wildcardProduct = Product::factory()->create([
        'common_name_types' => ['wildcard'],
        'alternative_name_types' => ['wildcard'],
        'validation_methods' => ['http', 'admin'],
        'reuse_csr' => 0,
    ]);
    [$wildcardOrder] = createOrderWithCert('active', [
        'product_id' => $wildcardProduct->id,
        'purchased_standard_count' => 0,
        'purchased_wildcard_count' => 1,
    ], [
        'common_name' => '*.wild.example.com',
        'alternative_names' => '*.wild.example.com',
        'standard_count' => 0,
        'wildcard_count' => 1,
        'dcv' => ['method' => 'cname'],
    ]);

    // 普通域名非委托订单：原方式 cname 已下线，回退优先 txt 而不是 delegation
    $plainProduct = Product::factory()->create([
        'validation_methods' => ['delegation', 'txt'],
        'reuse_csr' => 0,
    ]);
    [$plainOrder] = createOrderWithCert('active', ['product_id' => $plainProduct->id], [
        'common_name' => 'plain.example.com',
        'alternative_names' => 'plain.example.com',
        'dcv' => ['method' => 'cname'],
    ]);

    // 非 SSL 产品（SMIME）会被静默跳过
    $smimeProduct = Product::factory()->create(['product_type' => Product::TYPE_SMIME]);
    [$smimeOrder, $smimeCert] = createOrderWithCert('active', ['product_id' => $smimeProduct->id]);

    $response = $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', [
            'ids' => [$ipOrder->id, $wildcardOrder->id, $plainOrder->id, $smimeOrder->id],
        ])
        ->assertOk()
        ->assertJson(['code' => 1]);

    expect(array_map('intval', $response->json('data.succeeded')))->toEqualCanonicalizing([
        $ipOrder->id,
        $wildcardOrder->id,
        $plainOrder->id,
    ])
        ->and($response->json('data.failed'))->toBe([])
        ->and(Cert::find($ipOrder->fresh()->latest_cert_id)->dcv['method'] ?? null)->toBe('http')
        ->and(Cert::find($wildcardOrder->fresh()->latest_cert_id)->dcv['method'] ?? null)->toBe('admin')
        ->and(Cert::find($plainOrder->fresh()->latest_cert_id)->dcv['method'] ?? null)->toBe('txt')
        ->and(Cert::find($plainOrder->fresh()->latest_cert_id)->dcv['is_delegate'] ?? false)->toBeFalse()
        ->and($smimeCert->fresh()->status)->toBe('active');
});

test('管理员批量重签超过上限时返回错误', function () {
    $max = (int) config('batch.max_upstream');
    $ids = [];
    for ($i = 0; $i <= $max; $i++) {
        [$order] = createOrderWithCert('active');
        $ids[] = $order->id;
    }

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => $ids])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => "订单数量不能超过{$max}"]);
});

test('管理员批量重签没有可重签订单时返回错误', function () {
    [$order, $cert] = createOrderWithCert('processing');
    [$expiredOrder, $expiredCert] = createOrderWithCert('active', ['period_till' => now()->subDay()]);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/order/batch-reissue', ['ids' => [$order->id, $expiredOrder->id]])
        ->assertOk()
        ->assertJson(['code' => 0, 'msg' => '没有可以重签的订单']);

    expect($cert->fresh()->status)->toBe('processing')
        ->and($expiredCert->fresh()->status)->toBe('active');
});

test('未认证请求无法调用管理员批量重签', function () {
    [$order] = createOrderWithCert('active');

    $this->postJson('/api/admin/order/batch-reissue', ['ids' => [$order->id]])
        ->assertUnauthorized();
});
