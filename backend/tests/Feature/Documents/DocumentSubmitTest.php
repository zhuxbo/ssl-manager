<?php

use App\Exceptions\ApiResponseException;
use App\Jobs\SubmitDocumentJob;
use App\Models\OrderDocument;
use App\Services\LogBuffer;
use App\Services\Order\Action;
use App\Services\Order\Api\Api;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Traits\CreatesTestData;

uses(RefreshDatabase::class, CreatesTestData::class);

/** 用 mock 的上游 Api 构造一个真实 Action（绕过 source 路由，直接断言 uploadDocument 调用） */
function actionWithApi(mixed $apiMock): Action
{
    app()->instance(Api::class, $apiMock);

    return app(Action::class);
}

/** 在真实磁盘写一个文档文件，返回相对路径（trait 用 storage_path + 原生 fs，不走 Storage 门面） */
function writeDocFile(string $content = 'PDFDATA'): string
{
    $rel = 'verification/test/'.Str::uuid().'.pdf';
    $full = storage_path("app/$rel");
    @mkdir(dirname($full), 0755, true);
    file_put_contents($full, $content);

    return $rel;
}

/** 捕获 ApiResponse 异常（success/error 均抛 ApiResponseException） */
function captureDocResponse(callable $cb): array
{
    try {
        $cb();
        test()->fail('Expected ApiResponseException but none was thrown.');
    } catch (ApiResponseException $e) {
        return $e->getApiResponse();
    }
}

/** 仅封装 OrderDocument::create（公有），fixture 的 order/cert 由测试闭包内 $this 建 */
function newDoc(int $orderId, int $userId, array $overrides = []): OrderDocument
{
    return OrderDocument::create(array_merge([
        'order_id' => $orderId,
        'user_id' => $userId,
        'type' => 'APPLICANT',
        'file_name' => 'a.pdf',
        'file_path' => 'verification/test/'.Str::uuid().'.pdf',
        'file_size' => 7,
        'content_hash' => hash('sha256', (string) Str::uuid()),
        'uploaded_by' => 'api',
        'submitted' => 0,
    ], $overrides));
}

/** 构造携带指定 SQLSTATE errno 的 QueryException（errno=1062 即唯一索引冲突，errorInfo 由 previous PDOException 复制） */
function makeDuplicateQueryException(int $errno): QueryException
{
    $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation');
    $pdo->errorInfo = ['23000', $errno, 'Duplicate entry for key'];

    return new QueryException('mysql', 'insert into order_documents (...) values (...)', [], $pdo);
}

test('submitDocument 成功标记 submitted + submitted_at，清空 error', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->once()->andReturn(['code' => 1]);

    actionWithApi($api)->submitDocument($doc->id);

    $doc->refresh();
    expect($doc->submitted)->toBeTrue()
        ->and($doc->submitted_at)->not->toBeNull()
        ->and($doc->submit_attempts)->toBe(1)
        ->and($doc->submit_error)->toBeNull();

    @unlink(storage_path("app/$rel"));
});

test('submitDocument 上游瞬态失败抛异常 + 记录 submit_error（触发 Job 重试）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->once()->andReturn(['code' => 0, 'msg' => '上游拒绝']);

    expect(fn () => actionWithApi($api)->submitDocument($doc->id))
        ->toThrow(RuntimeException::class, '上游拒绝');

    $doc->refresh();
    expect($doc->submitted)->toBeFalse()
        ->and($doc->submit_error)->toBe('上游拒绝')
        ->and($doc->submit_attempts)->toBe(1);

    @unlink(storage_path("app/$rel"));
});

test('submitDocument 文件缺失为永久失败：不抛异常、不调上游、记录原因', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'active']);
    $doc = newDoc($order->id, $user->id, ['file_path' => 'verification/test/does-not-exist.pdf']);

    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('uploadDocument');

    actionWithApi($api)->submitDocument($doc->id); // 不抛异常

    $doc->refresh();
    expect($doc->submitted)->toBeFalse()
        ->and($doc->submit_error)->toBe('文件不存在');
});

test('submitDocument 已提交则幂等跳过（不调上游）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'active']);
    $doc = newDoc($order->id, $user->id, ['submitted' => 1]);

    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('uploadDocument');

    actionWithApi($api)->submitDocument($doc->id);

    expect($doc->fresh()->submitted)->toBeTrue();
});

test('submitDocument 订单未提交上游（无 api_id）时抛异常可重试', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => null, 'status' => 'pending']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('uploadDocument');

    expect(fn () => actionWithApi($api)->submitDocument($doc->id))
        ->toThrow(RuntimeException::class, '订单尚未提交');

    expect($doc->fresh()->submit_error)->toBe('订单尚未提交');

    @unlink(storage_path("app/$rel"));
});

test('submitDocuments 为每个未提交文档派发 SubmitDocumentJob（afterCommit）', function () {
    Queue::fake();

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    newDoc($order->id, $user->id, ['type' => 'APPLICANT', 'content_hash' => hash('sha256', 'c0')]);
    newDoc($order->id, $user->id, ['type' => 'ORGANIZATION', 'content_hash' => hash('sha256', 'c1')]);
    // 已提交的不再入队
    newDoc($order->id, $user->id, ['type' => 'ADDITIONAL', 'content_hash' => hash('sha256', 'done'), 'submitted' => 1]);

    $res = captureDocResponse(fn () => app(Action::class)->submitDocuments($order->id));

    expect($res['code'])->toBe(1)->and($res['data']['queued'])->toBe(2);
    Queue::assertPushed(SubmitDocumentJob::class, 2);
    // 必须进 tasks 队列（worker 监听 tasks）；漏 onQueue 会落到 default 无人消费 → 不上传上游
    Queue::assertPushedOn(config('queue.names.tasks'), SubmitDocumentJob::class);
});

test('uploadDocumentFromBase64 相同内容去重：任意 type 同字节只存一行', function () {
    Queue::fake(); // 吞掉自动转发 Job

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $b64 = base64_encode('SAME-BYTES');
    $action = app(Action::class);

    captureDocResponse(fn () => $action->uploadDocumentFromBase64($order->id, 'APPLICANT', 'a.pdf', $b64));
    // 同字节、不同 type、不同文件名 → 仍去重
    captureDocResponse(fn () => $action->uploadDocumentFromBase64($order->id, 'ORGANIZATION', 'b.pdf', $b64));

    expect(OrderDocument::where('order_id', $order->id)->count())->toBe(1);

    $doc = OrderDocument::where('order_id', $order->id)->first();
    expect($doc->content_hash)->toBe(hash('sha256', 'SAME-BYTES'));
    @unlink(storage_path("app/$doc->file_path"));
});

test('uploadDocumentFromBase64 收到下游文档后自动派发转发 Job', function () {
    Queue::fake();

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    captureDocResponse(fn () => app(Action::class)->uploadDocumentFromBase64(
        $order->id, 'APPLICANT', 'a.pdf', base64_encode('FORWARD-ME')
    ));

    Queue::assertPushed(SubmitDocumentJob::class, 1);

    $doc = OrderDocument::where('order_id', $order->id)->first();
    @unlink(storage_path("app/$doc->file_path"));
});

test('uploadDocument 文件上传：设置 content_hash + 按内容去重 + 自动转发上游', function () {
    Queue::fake(); // uploadDocument 现在也自动转发，吞掉 Job 并断言

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $f1 = UploadedFile::fake()->createWithContent('a.pdf', 'SAME-FILE-BYTES');
    $f2 = UploadedFile::fake()->createWithContent('b.pdf', 'SAME-FILE-BYTES');

    captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $f1, 'APPLICANT', 'user'));
    // 同字节、不同 type/文件名 → 去重为一份
    captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $f2, 'ORGANIZATION', 'user'));

    $docs = OrderDocument::where('order_id', $order->id)->get();
    expect($docs)->toHaveCount(1)
        ->and($docs->first()->content_hash)->toBe(hash('sha256', 'SAME-FILE-BYTES'));

    // 首次创建转发已持有同文档唯一锁，队列未消化前的去重命中不再叠加重复 Job
    Queue::assertPushed(SubmitDocumentJob::class, 1);

    // 模拟前序 Job 结束释放唯一锁后，再次去重命中（未提交）仍可补转
    (new UniqueLock(app(CacheRepository::class)))->release(new SubmitDocumentJob($docs->first()->id));
    $f3 = UploadedFile::fake()->createWithContent('c.pdf', 'SAME-FILE-BYTES');
    captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $f3, 'ADDITIONAL', 'user'));
    Queue::assertPushed(SubmitDocumentJob::class, 2);

    @unlink(storage_path("app/{$docs->first()->file_path}"));
});

test('uploadDocument storeAs 落盘失败时硬报错且不写 DB 行（filesystems.throw=false 返回 false）', function () {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    // 模拟磁盘满 / 权限不足：local disk throw=false 时 putFileAs 返回 false，不抛异常
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('putFileAs')->andReturn(false);
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    $file = UploadedFile::fake()->createWithContent('a.pdf', 'BYTES');
    $res = captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $file, 'APPLICANT', 'user'));

    // 必须报错（不能静默成功），且绝不落 DB 行（否则 content_hash 占位、文件不在盘上、无法自愈/提交上游）
    expect($res['code'])->toBe(0)
        ->and($res['msg'])->toContain('保存失败');
    expect(OrderDocument::where('order_id', $order->id)->count())->toBe(0);
    Queue::assertNotPushed(SubmitDocumentJob::class);
});

test('uploadDocument 仅允许 processing 状态上传', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'pending']);

    $file = UploadedFile::fake()->createWithContent('a.pdf', 'BYTES');
    $res = captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $file, 'APPLICANT', 'user'));

    expect($res['code'])->toBe(0)
        ->and($res['msg'])->toBe('仅处理中状态可以上传文档');
    expect(OrderDocument::where('order_id', $order->id)->count())->toBe(0);
});

test('uploadDocumentFromBase64 仅允许 processing 状态上传（挡 V2 API 入口）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'pending']);

    $res = captureDocResponse(fn () => app(Action::class)->uploadDocumentFromBase64(
        $order->id, 'APPLICANT', 'a.pdf', base64_encode('BYTES')
    ));

    expect($res['code'])->toBe(0)
        ->and($res['msg'])->toBe('仅处理中状态可以上传文档');
    expect(OrderDocument::where('order_id', $order->id)->count())->toBe(0);
});

test('previewDocument 图片走 inline 预览 + 带 nosniff', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'active']);

    $rel = 'verification/test/'.Str::uuid().'.png';
    $full = storage_path("app/$rel");
    @mkdir(dirname($full), 0755, true);
    file_put_contents($full, 'PNGDATA');
    $doc = newDoc($order->id, $user->id, ['file_name' => 'logo.png', 'file_path' => $rel]);

    $response = app(Action::class)->previewDocument($doc->id);

    expect($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline');

    @unlink($full);
});

test('previewDocument：pdf 走 inline + CSP sandbox，xades 强制 attachment（均带 nosniff）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'active']);

    // [mime, disposition, 是否挂 CSP sandbox] —— pdf 内联预览且禁内嵌脚本；xades 仍强制下载
    $cases = [
        'report.pdf' => ['application/pdf', 'inline', true],
        'sig.xades' => ['application/xml', 'attachment', false],
    ];
    foreach ($cases as $name => [$expectedMime, $expectedDisposition, $expectCsp]) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $rel = 'verification/test/'.Str::uuid().".$ext";
        $full = storage_path("app/$rel");
        @mkdir(dirname($full), 0755, true);
        file_put_contents($full, 'BYTES');
        $doc = newDoc($order->id, $user->id, [
            'file_name' => $name,
            'file_path' => $rel,
            'content_hash' => hash('sha256', $name),
        ]);

        $response = app(Action::class)->previewDocument($doc->id);

        expect($response->headers->get('Content-Type'))->toBe($expectedMime)
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Content-Disposition'))->toStartWith($expectedDisposition);

        $csp = $response->headers->get('Content-Security-Policy');
        $expectCsp ? expect($csp)->toContain('sandbox') : expect($csp)->toBeNull();

        @unlink($full);
    }
});

test('submitDocument 上游调用抛异常时也记录 submit_error（observability）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->once()->andThrow(new RuntimeException('上游炸了'));

    expect(fn () => actionWithApi($api)->submitDocument($doc->id))
        ->toThrow(RuntimeException::class, '上游炸了');

    $doc->refresh();
    expect($doc->submit_error)->toBe('上游炸了')
        ->and($doc->submit_attempts)->toBe(1);

    @unlink(storage_path("app/$rel"));
});

test('failed() 不抹空已记录的 submit_error（ApiResponseException 的 getMessage 恒空）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    // submitDocument 每次失败已写入更具体的可读错误；重试耗尽的 failed() 兜底不应覆盖它
    $doc = newDoc($order->id, $user->id, ['submit_error' => '产品配置错误']);

    (new SubmitDocumentJob($doc->id))->failed(new ApiResponseException('上游返回错误'));

    expect($doc->refresh()->submit_error)->toBe('产品配置错误');
});

test('failed() 在 submit_error 为空时回填 ApiResponseException 的可读 msg（取 getApiResponse 而非空 getMessage）', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $doc = newDoc($order->id, $user->id, ['submit_error' => null]);

    (new SubmitDocumentJob($doc->id))->failed(new ApiResponseException('上游返回错误 ABC'));

    // ApiResponseException 的可读消息在 getApiResponse()['msg']，不是空的 getMessage()
    expect($doc->refresh()->submit_error)->toBe('上游返回错误 ABC');
});

// ==========================================
// 并发唯一索引(1062)兜底分支（catch QueryException）
// ==========================================

test('uploadDocument 并发唯一索引冲突(1062)：删孤儿文件并回查幂等返回 success', function () {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $content = 'RACE-BYTES';
    $hash = hash('sha256', $content);

    // 模拟并发：预查 miss（对手未插），但 INSERT 撞唯一索引。creating 钩子首次触发时
    // 先用 DB::table（绕 Eloquent 事件）插入"对手"行，再抛 1062，使 catch 回查能命中对手行
    $fault = true;
    OrderDocument::creating(function () use (&$fault, $order, $hash, $content) {
        if (! $fault) {
            return;
        }
        $fault = false;
        DB::table('order_documents')->insert([
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'type' => 'APPLICANT',
            'file_name' => 'rival.pdf',
            'file_path' => "verification/$order->id/rival.pdf",
            'file_size' => strlen($content),
            'content_hash' => $hash,
            'uploaded_by' => 'api',
            'submitted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        throw makeDuplicateQueryException(1062);
    });

    $file = UploadedFile::fake()->createWithContent('a.pdf', $content);
    $res = captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $file, 'APPLICANT', 'user'));

    OrderDocument::flushEventListeners();

    // 幂等成功（按已存在对手行处理），DB 仅 1 行（无重复），孤儿文件已删（目录无残留）
    expect($res['code'])->toBe(1)
        ->and(OrderDocument::where('order_id', $order->id)->count())->toBe(1);
    $dir = storage_path("app/verification/$order->id");
    expect(is_dir($dir) ? glob("$dir/*") : [])->toBeEmpty();
});

test('uploadDocument 非 1062 的 QueryException 删孤儿文件后照常抛出', function () {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $fault = true;
    OrderDocument::creating(function () use (&$fault) {
        if (! $fault) {
            return;
        }
        $fault = false;
        throw makeDuplicateQueryException(1452); // 外键约束等非重复键
    });

    $file = UploadedFile::fake()->createWithContent('a.pdf', 'OTHER-BYTES');

    expect(fn () => app(Action::class)->uploadDocument($order->id, $file, 'APPLICANT', 'user'))
        ->toThrow(QueryException::class);

    OrderDocument::flushEventListeners();

    // 非 1062 重抛前也删了孤儿文件（catch 里先 @unlink 再判断 errorInfo），未落库
    $dir = storage_path("app/verification/$order->id");
    expect(is_dir($dir) ? glob("$dir/*") : [])->toBeEmpty();
    expect(OrderDocument::where('order_id', $order->id)->count())->toBe(0);
});

test('uploadDocumentFromBase64 并发唯一索引冲突(1062)：删孤儿文件并回查幂等返回 success', function () {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $content = 'RACE-BASE64';
    $hash = hash('sha256', $content);

    $fault = true;
    OrderDocument::creating(function () use (&$fault, $order, $hash, $content) {
        if (! $fault) {
            return;
        }
        $fault = false;
        DB::table('order_documents')->insert([
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'type' => 'APPLICANT',
            'file_name' => 'rival.pdf',
            'file_path' => "verification/$order->id/rival.pdf",
            'file_size' => strlen($content),
            'content_hash' => $hash,
            'uploaded_by' => 'api',
            'submitted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        throw makeDuplicateQueryException(1062);
    });

    $res = captureDocResponse(fn () => app(Action::class)->uploadDocumentFromBase64(
        $order->id, 'APPLICANT', 'a.pdf', base64_encode($content)
    ));

    OrderDocument::flushEventListeners();

    // base64 入口用 file_put_contents 写文件，catch 里 @unlink($fullPath) 删孤儿
    expect($res['code'])->toBe(1)
        ->and(OrderDocument::where('order_id', $order->id)->count())->toBe(1);
    $dir = storage_path("app/verification/$order->id");
    expect(is_dir($dir) ? glob("$dir/*") : [])->toBeEmpty();
});

test('uploadDocumentFromBase64 单个订单超过份数或总大小上限时拒绝且不写文件', function (int $files, int $size) {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $other = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($other, ['api_id' => 'UP124', 'status' => 'processing']);

    $now = now();
    OrderDocument::insert(array_map(fn (int $i) => [
        'order_id' => $order->id,
        'user_id' => $user->id,
        'type' => 'APPLICANT',
        'file_name' => "$i.pdf",
        'file_path' => "verification/fixture/$i.pdf",
        'file_size' => $size,
        'content_hash' => hash('sha256', "DOC-$i"),
        'uploaded_by' => 'api',
        'submitted' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ], range(1, $files)));

    $upload = fn ($target, string $content) => captureDocResponse(
        fn () => app(Action::class)->uploadDocumentFromBase64($target->id, 'APPLICANT', 'new.pdf', base64_encode($content))
    );

    expect($upload($order, 'BRAND-NEW'))->toMatchArray([
        'code' => 0,
        'msg' => 'Too many documents for this order, max 200 files or 500MB in total',
    ])
        ->and(is_dir(storage_path("app/verification/$order->id")))->toBeFalse()
        // 已收过的内容重发仍按成功处理
        ->and($upload($order, 'DOC-1')['code'])->toBe(1)
        ->and(OrderDocument::where('order_id', $order->id)->count())->toBe($files)
        // 不影响其他订单
        ->and($upload($other, 'BRAND-NEW')['code'])->toBe(1);

    $doc = OrderDocument::where('order_id', $other->id)->sole();
    @unlink(storage_path("app/$doc->file_path"));
    @rmdir(storage_path("app/verification/$other->id"));
})->with([
    '份数' => [200, 10],
    '总大小' => [2, 250 * 1024 * 1024],
]);

test('uploadDocumentFromBase64 未到上限时照常接收', function () {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $now = now();
    OrderDocument::insert(array_map(fn (int $i) => [
        'order_id' => $order->id,
        'user_id' => $user->id,
        'type' => 'APPLICANT',
        'file_name' => "$i.pdf",
        'file_path' => "verification/fixture/$i.pdf",
        'file_size' => 1024 * 1024,
        'content_hash' => hash('sha256', "DOC-$i"),
        'uploaded_by' => 'api',
        'submitted' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ], range(1, 199)));

    $res = captureDocResponse(
        fn () => app(Action::class)->uploadDocumentFromBase64($order->id, 'APPLICANT', 'last.pdf', base64_encode('LAST'))
    );
    expect($res['code'])->toBe(1)
        ->and(OrderDocument::where('order_id', $order->id)->count())->toBe(200);

    $doc = OrderDocument::where('order_id', $order->id)->where('file_name', 'last.pdf')->sole();
    @unlink(storage_path("app/$doc->file_path"));
    @rmdir(storage_path("app/verification/$order->id"));
});

test('uploadDocument 单个订单超限时拒绝且重复内容仍幂等成功', function () {
    Queue::fake();
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $now = now();
    OrderDocument::insert(array_map(fn (int $i) => [
        'order_id' => $order->id,
        'user_id' => $user->id,
        'type' => 'APPLICANT',
        'file_name' => "$i.pdf",
        'file_path' => "verification/fixture/$i.pdf",
        'file_size' => 10,
        'content_hash' => hash('sha256', "UI-DOC-$i"),
        'uploaded_by' => 'user',
        'submitted' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ], range(1, 200)));

    $freshFile = UploadedFile::fake()->createWithContent('new.pdf', 'BRAND-NEW-UI');
    $rejected = captureDocResponse(
        fn () => app(Action::class)->uploadDocument($order->id, $freshFile, 'APPLICANT', 'user')
    );
    expect($rejected['code'])->toBe(0)
        ->and($rejected['msg'])->toContain('200')
        ->and(is_dir(storage_path("app/verification/$order->id")))->toBeFalse();

    $dupFile = UploadedFile::fake()->createWithContent('dup.pdf', 'UI-DOC-1');
    $dedup = captureDocResponse(
        fn () => app(Action::class)->uploadDocument($order->id, $dupFile, 'APPLICANT', 'user')
    );
    expect($dedup['code'])->toBe(1)
        ->and(OrderDocument::where('order_id', $order->id)->count())->toBe(200);
});

// ==========================================
// 终态止噪 / 确定性业务拒绝不重试 / 唯一锁防叠加 / 非末次 release
// ==========================================

test('submitDocuments 非 processing 状态直接拒绝且不入队', function (string $status) {
    Queue::fake();

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => $status]);
    newDoc($order->id, $user->id);

    $res = captureDocResponse(fn () => app(Action::class)->submitDocuments($order->id));

    expect($res['code'])->toBe(0)
        ->and($res['msg'])->toBe('仅处理中状态可以提交文档');
    Queue::assertNothingPushed();
})->with(['active', 'cancelled', 'expired', 'reissued']);

test('submitDocument 证书已非 processing 时永久终止：不调上游、不抛异常', function (string $status, string $expectedError) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => $status]);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('uploadDocument');

    actionWithApi($api)->submitDocument($doc->id);

    $doc->refresh();
    expect($doc->submitted)->toBeFalse()
        ->and($doc->submit_attempts)->toBe(0)
        ->and($doc->submit_error)->toBe($expectedError);

    @unlink(storage_path("app/$rel"));
})->with([
    '已签发' => ['active', '证书已签发，无需提交文档'],
    '已取消' => ['cancelled', '仅处理中状态可以提交文档'],
]);

test('submitDocument 证书已签发时保留已有 submit_error，不覆盖更具体的上游原因', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'active']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, [
        'file_path' => $rel,
        'submit_attempts' => 1,
        'submit_error' => '当前申请状态不允许新增资料',
    ]);

    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('uploadDocument');

    actionWithApi($api)->submitDocument($doc->id);

    $doc->refresh();
    expect($doc->submit_attempts)->toBe(1)
        ->and($doc->submit_error)->toBe('当前申请状态不允许新增资料');

    @unlink(storage_path("app/$rel"));
});

test('submitDocument 无 api_id 且已终态（cancelled）时永久终止不重试', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => null, 'status' => 'cancelled']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldNotReceive('uploadDocument');

    actionWithApi($api)->submitDocument($doc->id);

    expect($doc->refresh()->submit_error)->toBe('仅处理中状态可以提交文档')
        ->and($doc->submit_attempts)->toBe(0);

    @unlink(storage_path("app/$rel"));
});

test('submitDocument 上游确定性业务拒绝（如状态不允许新增资料）记错后直接返回，不抛异常重试', function (string $upstreamMsg) {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->once()->andReturn(['code' => 0, 'msg' => $upstreamMsg]);

    actionWithApi($api)->submitDocument($doc->id); // 不抛异常

    $doc->refresh();
    expect($doc->submitted)->toBeFalse()
        ->and($doc->submit_attempts)->toBe(1)
        ->and($doc->submit_error)->toBe($upstreamMsg);

    @unlink(storage_path("app/$rel"));
})->with([
    'Gateway 锁审/已签发' => ['当前申请状态不允许新增资料'],
    '上游非处理中' => ['仅处理中状态可以上传文档'],
    '上游旧版已签发' => ['证书已签发，不能再上传文档'],
    '格式不支持' => ['Unsupported file type'],
]);

test('uploadDocument 自动转发后立即手动 submitDocuments，同文档仅入队 1 个 SubmitDocumentJob（ShouldBeUnique）', function () {
    Queue::fake();

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);

    $file = UploadedFile::fake()->createWithContent('doc.pdf', 'UNIQUE-DOC');
    captureDocResponse(fn () => app(Action::class)->uploadDocument($order->id, $file, 'APPLICANT', 'user'));
    captureDocResponse(fn () => app(Action::class)->submitDocuments($order->id));

    Queue::assertPushed(SubmitDocumentJob::class, 1);

    $doc = OrderDocument::where('order_id', $order->id)->sole();
    expect((new SubmitDocumentJob($doc->id))->uniqueVia())->toBe(Cache::store('runtime'));
    @unlink(storage_path("app/$doc->file_path"));
});

test('SubmitDocumentJob 异步队列非末次瞬态失败走 release(backoff) 不抛异常，末次才抛异常落 failed_jobs', function () {
    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->times(3)->andReturn(['code' => 0, 'msg' => '上游连接超时，请稍后重试']);
    app()->instance(Api::class, $api);

    // 第 1 次尝试：release(60)，不抛异常（不刷 error_logs）
    $job1 = new SubmitDocumentJob($doc->id);
    $queueJob1 = Mockery::mock(QueueJob::class);
    $queueJob1->shouldReceive('attempts')->andReturn(1);
    $queueJob1->shouldReceive('release')->once()->with(60);
    $job1->setJob($queueJob1);
    $job1->handle();

    // 第 2 次尝试：release(300)，不抛异常
    $job2 = new SubmitDocumentJob($doc->id);
    $queueJob2 = Mockery::mock(QueueJob::class);
    $queueJob2->shouldReceive('attempts')->andReturn(2);
    $queueJob2->shouldReceive('release')->once()->with(300);
    $job2->setJob($queueJob2);
    $job2->handle();

    // 第 5 次（末次）尝试：照抛 RuntimeException，交框架记 1 条 error_logs + failed_jobs
    $job5 = new SubmitDocumentJob($doc->id);
    $queueJob5 = Mockery::mock(QueueJob::class);
    $queueJob5->shouldReceive('attempts')->andReturn(5);
    $queueJob5->shouldNotReceive('release');
    $job5->setJob($queueJob5);
    expect(fn () => $job5->handle())->toThrow(RuntimeException::class, '上游连接超时，请稍后重试');

    @unlink(storage_path("app/$rel"));
});

test('database 队列真实运行路径：确定性业务拒绝不重试、不写 error_logs/failed_jobs 且释放唯一锁', function () {
    config(['queue.default' => 'database']);

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->once()->andReturn(['code' => 0, 'msg' => '当前申请状态不允许新增资料']);
    app()->instance(Api::class, $api);

    SubmitDocumentJob::dispatch($doc->id)->onQueue(config('queue.names.tasks'));
    expect(DB::table('jobs')->count())->toBe(1);

    $this->artisan('queue:work', [
        'connection' => 'database',
        '--queue' => config('queue.names.tasks'),
        '--once' => true,
    ])->assertSuccessful();
    LogBuffer::flush();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('error_logs')->count())->toBe(0)
        ->and($doc->refresh()->submit_attempts)->toBe(1)
        ->and($doc->submit_error)->toBe('当前申请状态不允许新增资料');

    // 结束后唯一锁已释放，可再次入队
    SubmitDocumentJob::dispatch($doc->id)->onQueue(config('queue.names.tasks'));
    expect(DB::table('jobs')->count())->toBe(1);

    @unlink(storage_path("app/$rel"));
});

test('database 队列真实运行路径：瞬态失败 release(60) 期间保持唯一锁且不写 error_logs', function () {
    config(['queue.default' => 'database']);

    $user = $this->createTestUser();
    $order = $this->createTestOrder($user, $this->createTestProduct());
    $this->createTestCert($order, ['api_id' => 'UP123', 'status' => 'processing']);
    $rel = writeDocFile();
    $doc = newDoc($order->id, $user->id, ['file_path' => $rel]);

    $api = Mockery::mock(Api::class);
    $api->shouldReceive('uploadDocument')->once()->andReturn(['code' => 0, 'msg' => '上游连接超时，请稍后重试']);
    app()->instance(Api::class, $api);

    SubmitDocumentJob::dispatch($doc->id)->onQueue(config('queue.names.tasks'));

    $this->artisan('queue:work', [
        'connection' => 'database',
        '--queue' => config('queue.names.tasks'),
        '--once' => true,
    ])->assertSuccessful();
    LogBuffer::flush();

    // 仍在队列中等待退避重试，且无 error_logs / failed_jobs
    expect(DB::table('jobs')->count())->toBe(1)
        ->and((int) DB::table('jobs')->value('attempts'))->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('error_logs')->count())->toBe(0);

    // 退避期间手动再次触发不会叠加第 2 个 Job
    SubmitDocumentJob::dispatch($doc->id)->onQueue(config('queue.names.tasks'));
    expect(DB::table('jobs')->count())->toBe(1);

    @unlink(storage_path("app/$rel"));
});
