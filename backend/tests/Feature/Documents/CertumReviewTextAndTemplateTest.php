<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Jobs\NotificationJob;
use App\Models\ApiToken;
use App\Models\Callback;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Services\Notification\Builders\CertumReviewNotificationBuilder;
use App\Services\Notification\Builders\DefaultNotificationBuilder;
use App\Services\Notification\ChannelManager;
use App\Services\Notification\Channels\MailChannel;
use App\Services\Notification\NotificationRepository;
use App\Services\Order\Document\ReviewDelivery;
use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewPull;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewState;
use App\Utils\Email;
use Database\Seeders\CertumReviewNotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\ActsAsAdmin;
use Tests\Traits\ActsAsUser;
use Tests\Traits\CreatesTestData;

class CertumReviewTextAndTemplateTest extends TestCase
{
    use ActsAsAdmin, ActsAsUser, CreatesTestData, RefreshDatabase;

    public function test_supplement_text_cleaning_preserves_multiline_content_and_enforces_limit(): void
    {
        // Cc 中除 U+0009-U+000D 与 U+0085 外的字符删除；\p{Z}、U+0009-U+000D、U+0085 压成单个 ASCII 空格；
        // 长数字与编号原样保留，不做掩码或改写。
        $raw = "  1. 请补交\x00\x08\x0E\x1F\x7F\u{0084}\u{0086}\u{009F}营业执照\t原件（编号 12345678901 / 110101199001011234）  \r\n\r\n\x1b \u{0085}  \n  2. 请补充\u{3000}\u{00A0}加盖公章的\x0B\x0C\u{0085}授权书\r（DOC-AB12345678901X）  \n";
        $cleaned = ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $raw,
        ]);

        $this->assertSame(
            "1. 请补交营业执照 原件（编号 12345678901 / 110101199001011234）\n2. 请补充 加盖公章的 授权书 （DOC-AB12345678901X）",
            $cleaned
        );

        // 全空、空白、仅控制字符或仅双向排版控制符回落到固定提示
        foreach ([
            null,
            '',
            "  \t\x0B\x0C\r\n \u{0085}\u{3000}\x00\x1b\x7f\u{009F}  ",
            "\u{061C}\u{200E}\u{200F}\u{202A}\u{202B}\u{202C}\u{202D}\u{202E}\u{2066}\u{2067}\u{2068}\u{2069}",
        ] as $empty) {
            $this->assertSame('请登录订单查看补件要求', ReviewEvent::safeText([
                'type' => 'supplement_required',
                'customer_text' => $empty,
            ]));
        }

        // 精确移除双向排版控制符，不笼统删除其它 Cf 字符（如 U+200D），普通多语言文字与数字不受影响
        $bidiRaw = "请核对编号 \u{061C}\u{200E}\u{200F}\u{202A}\u{202B}\u{202D}\u{202E}12345\u{202C}\u{2066}\u{2067}\u{2068}\u{2069}（日本語 / العربية / A\u{200D}B）";
        $bidiCleaned = ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $bidiRaw,
        ]);
        $this->assertSame("请核对编号 12345（日本語 / العربية / A\u{200D}B）", $bidiCleaned);

        // ASCII 尖括号替换为全角形式（< -> ＜，> -> ＞），&、引号与实体字符保持原样，且清洗两次幂等
        $angleRaw = "1. 请补交 <script>alert(1)</script> & <img onerror=\"x\"> </p> <!-- 注释 -->\n2. 保留 &lt;script&gt; &#60; \"双\" '单'";
        $angleCleaned = ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $angleRaw,
        ]);
        $this->assertSame(
            "1. 请补交 ＜script＞alert(1)＜/script＞ & ＜img onerror=\"x\"＞ ＜/p＞ ＜!-- 注释 --＞\n2. 保留 &lt;script&gt; &#60; \"双\" '单'",
            $angleCleaned
        );
        $this->assertStringNotContainsString('<', $angleCleaned);
        $this->assertStringNotContainsString('>', $angleCleaned);
        $this->assertSame($angleCleaned, ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $angleCleaned,
        ]));

        // 本级不新增长度限制也不截断：清洗后原样采用；既有 fromWire 输入上限（2000）保持不变
        $within500 = str_repeat('甲', 240)."\n".str_repeat('乙', 250);
        $this->assertSame(491, mb_strlen($within500, 'UTF-8'));
        $this->assertSame($within500, ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $within500,
        ]));

        $exact2000 = str_repeat('甲', 1000)."\n".str_repeat('乙', 999);
        $this->assertSame(2000, mb_strlen($exact2000, 'UTF-8'));
        $this->assertSame($exact2000, ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $exact2000,
        ]));

        $validWire = CertumReviewPullTest::event('refer-demo', [
            'type' => 'supplement_required',
            'customer_text' => $exact2000,
        ]);
        $this->assertSame($exact2000, ReviewEvent::fromWire($validWire, 82)['customer_text']);

        $tooLongWire = array_replace($validWire, ['customer_text' => str_repeat('丙', 2001)]);
        try {
            ReviewEvent::fromWire($tooLongWire, 82);
            $this->fail('超过既有 2000 字符输入上限时应抛出 ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('customer_text', $e->errors());
        }

        // 其它事件类型固定文本不变
        $this->assertSame('已受理', ReviewEvent::safeText(['type' => 'accepted', 'customer_text' => '自定义']));
        $this->assertSame('本次证书申请已被拒绝', ReviewEvent::safeText(['type' => 'rejected', 'customer_text' => '自定义']));
        $this->assertSame('前次审核通知已撤回', ReviewEvent::safeText(['type' => 'retracted', 'customer_text' => '自定义']));
        $this->assertSame('补件要求已解除', ReviewEvent::safeText(['type' => 'supplement_resolved', 'customer_text' => '自定义']));
    }

    #[DataProvider('timelineRoles')]
    public function test_adopted_text_is_consistent_across_timeline_mail_and_downstream_feed_without_changing_callback(bool $admin): void
    {
        $this->setReviewUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Callback::create(['user_id' => $user->id, 'url' => 'https://8.8.8.8/callback', 'token' => 'demo-token', 'status' => 1]);
        Queue::fake();

        $rawText = " 1. 请上传清晰的\x07营业执照扫描件 \r\n\r\n 2. 请补充   加盖公章的授权书 ";
        $expectedText = "1. 请上传清晰的营业执照扫描件\n2. 请补充 加盖公章的授权书";
        $event = CertumReviewPullTest::event($cert->refer_id, [
            'type' => 'supplement_required',
            'customer_text' => $rawText,
        ]);

        $callbackBody = null;
        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => Http::response([
                'code' => 1,
                'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]],
            ]),
            'https://8.8.8.8/callback' => function ($request) use (&$callbackBody) {
                $callbackBody = $request->data();

                return Http::response([
                    'code' => 1,
                    'data' => ['delivery_key' => $callbackBody['delivery_key'], 'status' => 'stored'],
                ]);
            },
        ]);

        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        // 1. 会员端 / 管理端时间线
        $actor = $admin ? $this->actingAsAdmin() : $this->actingAsUser($user);
        $prefix = $admin ? '/api/admin' : '/api';
        $actor->getJson($prefix.'/order/certum-review-timeline/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', $expectedText);

        // 2. 下游 V2 接口
        Auth::forgetGuards();
        $token = ApiToken::createToken($user->id);
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v2/review-events?order_id='.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', $expectedText);

        // 4. 邮件投递：直接列出多行补件要求、不含申请标识、不含“登录查看”
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP', 'isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with('证书申请需要补件');
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $mailDeliveryId = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        $callbackDeliveryId = DB::table('certum_review_notifications')->where('channel', 'callback')->value('id');
        app(ReviewDelivery::class)->run($mailDeliveryId);
        app(ReviewDelivery::class)->run($callbackDeliveryId);

        $this->assertStringContainsString("订单 {$order->id} 的证书申请需要补充以下材料：", $mail->Body);
        $this->assertStringContainsString('1. 请上传清晰的营业执照扫描件<br>2. 请补充 加盖公章的授权书', $mail->Body);
        $this->assertStringContainsString('>查看订单详情</a>', $mail->Body);
        $this->assertStringNotContainsString('登录查看订单详情', $mail->Body);
        $this->assertStringNotContainsString($event['application_ref'], $mail->Body);

        // 5. 回调内容与结构不变，不含客户文本
        $this->assertIsArray($callbackBody);
        $this->assertSame('certum_review_v1', $callbackBody['kind']);
        $this->assertArrayNotHasKey('customer_text', $callbackBody);
        $this->assertSame(
            ['application_ref', 'delivery_key', 'event_id', 'id', 'kind', 'origin_id', 'token'],
            array_values(Arr::sort(array_keys($callbackBody)))
        );
    }

    public static function timelineRoles(): array
    {
        return [[true], [false]];
    }

    public function test_progress_templates_are_installed_by_migration_and_escape_variables(): void
    {
        $templates = [
            'certum_materials_accepted' => ['订单材料已审核并提交 CA', '您的订单 &lt;123&gt; 的申请材料已审核通过并提交 CA，请留意 CA 的后续通知。'],
            'certum_supplement_resolved' => ['补充材料已审核并提交 CA', '您为订单 &lt;123&gt; 补充的材料已审核通过并提交 CA。'],
        ];

        foreach ($templates as $code => [$title, $sentence]) {
            $template = NotificationTemplate::where('code', $code)->first();
            $this->assertNotNull($template, $code);
            $this->assertSame($title, $template->name);
            $this->assertSame(1, $template->status);
            $this->assertSame(['order_id', 'detail_url'], $template->variables);
            $rendered = $template->render([
                'order_id' => '<123>',
                'detail_url' => 'https://manager.example/order/details/123?x="&y=1',
            ]);
            $this->assertStringContainsString($sentence, $rendered);
            $this->assertStringContainsString('href="https://manager.example/order/details/123?x=&quot;&amp;y=1">查看订单详情</a>', $rendered);
        }
    }

    public function test_mail_templates_escape_untrusted_html_and_blade_syntax(): void
    {
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $builder = app(CertumReviewNotificationBuilder::class);

        $rawUntrusted = "1. 请补交 <script>alert(1)</script> & <img src=x onerror=alert(1)> </p> <!-- c -->\n2. 核对 &lt;script&gt; &#60; \"双\" '单' {{ 1 + 1 }} @php throw new \\RuntimeException('boom'); @endphp";
        $cleanedText = ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $rawUntrusted,
        ]);
        $this->assertIsString($cleanedText);
        $this->assertStringNotContainsString('<', $cleanedText);
        $this->assertStringNotContainsString('>', $cleanedText);

        $payload = $builder->build($order, [
            'application_ref' => '30000000-0000-4000-8000-000000000001',
            'customer_text' => $cleanedText,
        ], str_repeat('a', 64));

        // 1. 默认补件模板：普通字符串按行 <br> 显示、无 HTML 标签注入、尖括号无双重转义残留、Blade 片段不编译
        $materialsTemplate = NotificationTemplate::where('code', 'certum_materials_required')->firstOrFail();
        $renderedMaterials = $materialsTemplate->render($payload);
        $this->assertStringNotContainsString('<script', $renderedMaterials);
        $this->assertStringNotContainsString('<img', $renderedMaterials);
        $this->assertStringNotContainsString('<!--', $renderedMaterials);
        $this->assertStringNotContainsString('&amp;lt;script&amp;gt;alert', $renderedMaterials);
        $this->assertStringContainsString(
            '1. 请补交 ＜script＞alert(1)＜/script＞ &amp; ＜img src=x onerror=alert(1)＞ ＜/p＞ ＜!-- c --＞<br>2. 核对 &amp;lt;script&amp;gt; &amp;#60; &quot;双&quot; &#039;单&#039; {{ 1 + 1 }} @php throw new \RuntimeException(&#039;boom&#039;); @endphp',
            $renderedMaterials
        );
        $this->assertStringNotContainsString('30000000-0000-4000-8000-000000000001', $renderedMaterials);

        // 2. 自定义 {{ $review_action }}：无标签、尖括号为全角无双重转义残留、兼容 application_ref
        $escapedCustom = (new NotificationTemplate([
            'content' => '<div>订单 {{ $order_id }}（{{ $application_ref }}）</div><section>{{ $review_action }}</section>',
        ]))->render($payload);
        $this->assertStringNotContainsString('<script', $escapedCustom);
        $this->assertStringNotContainsString('<img', $escapedCustom);
        $this->assertStringNotContainsString('</p>', $escapedCustom);
        $this->assertStringNotContainsString('<!--', $escapedCustom);
        $this->assertStringContainsString('＜script＞alert(1)＜/script＞', $escapedCustom);
        $this->assertStringContainsString('{{ 1 + 1 }} @php throw new \RuntimeException(&#039;boom&#039;); @endphp', $escapedCustom);
        $this->assertStringContainsString('30000000-0000-4000-8000-000000000001', $escapedCustom);

        // 3. 自定义 {!! $review_action !!}：因尖括号已中和为全角，原样输出也无法开启任何 HTML 标签
        $rawCustom = (new NotificationTemplate([
            'content' => '<div>订单 {{ $order_id }}（{{ $application_ref }}）</div><section>{!! $review_action !!}</section>',
        ]))->render($payload);
        $this->assertStringNotContainsString('<script', $rawCustom);
        $this->assertStringNotContainsString('<img', $rawCustom);
        $this->assertStringNotContainsString('</p>', $rawCustom);
        $this->assertStringNotContainsString('<!--', $rawCustom);
        $this->assertStringContainsString('＜script＞alert(1)＜/script＞ & ＜img src=x onerror=alert(1)＞ ＜/p＞ ＜!-- c --＞', $rawCustom);
        $this->assertStringContainsString("2. 核对 &lt;script&gt; &#60; \"双\" '单' {{ 1 + 1 }} @php throw new \\RuntimeException('boom'); @endphp", $rawCustom);
        $this->assertStringContainsString('30000000-0000-4000-8000-000000000001', $rawCustom);

        // 4. 自定义 {!! nl2br($review_action) !!}：作为普通字符串正常换行且无标签注入
        $nl2brCustom = (new NotificationTemplate([
            'content' => '<section>{!! nl2br($review_action) !!}</section>',
        ]))->render($payload);
        $this->assertStringNotContainsString('<script', $nl2brCustom);
        $this->assertStringNotContainsString('<img', $nl2brCustom);
        $this->assertStringNotContainsString('</p>', $nl2brCustom);
        $this->assertStringContainsString("＜!-- c --＞<br />\n2. 核对 &lt;script&gt;", $nl2brCustom);

        // 5. 自定义 {{ Str::limit($review_action, 50) }}：字符串函数正常工作、无报错、无实体被截断或双重转义
        $limitCustom = (new NotificationTemplate([
            'content' => '<section>{{ \Illuminate\Support\Str::limit($review_action, 50) }}</section>',
        ]))->render($payload);
        $this->assertStringNotContainsString('<script', $limitCustom);
        $this->assertStringNotContainsString('<img', $limitCustom);
        $this->assertStringContainsString('1. 请补交 ＜script＞alert(1)＜/script＞', $limitCustom);

        // 6. 默认拒绝与撤回模板
        foreach (['certum_application_rejected', 'certum_review_retracted'] as $code) {
            $template = NotificationTemplate::where('code', $code)->firstOrFail();
            $rendered = $template->render($payload);
            $this->assertStringContainsString("<p>订单 {$order->id}</p>", $rendered);
            $this->assertStringContainsString('>查看订单详情</a>', $rendered);
            $this->assertStringNotContainsString('登录查看订单详情', $rendered);
            $this->assertStringNotContainsString('30000000-0000-4000-8000-000000000001', $rendered);
            $this->assertStringNotContainsString('<script', $rendered);
        }
    }

    public function test_custom_raw_blade_template_persists_plain_text_and_renders_safely_on_delivery_and_resend(): void
    {
        $this->setReviewUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);

        // 确认三个 Certum 审核 code 不占用通用 notification.builders，后台重发与测试发送走基线默认路径
        foreach (['certum_materials_required', 'certum_application_rejected', 'certum_review_retracted'] as $code) {
            $this->assertArrayNotHasKey($code, config('notification.builders'));
        }

        // 站点管理员自定义补件模板并使用了 {!! $review_action !!}，同时保留旧变量 application_ref
        $template = NotificationTemplate::where('code', 'certum_materials_required')->firstOrFail();
        $template->update([
            'content' => '<div>订单 {{ $order_id }}（{{ $application_ref }}）</div><section>{!! $review_action !!}</section>',
        ]);

        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();

        $rawText = "1. 补交 <script>alert(1)</script> & <img src=x onerror=alert(1)> </p> <!-- x -->\n2. 原文 &lt;script&gt; &#60; \"A\" 'B' {{ 1+1 }} @php exit; @endphp";
        $expectedCleaned = "1. 补交 ＜script＞alert(1)＜/script＞ & ＜img src=x onerror=alert(1)＞ ＜/p＞ ＜!-- x --＞\n2. 原文 &lt;script&gt; &#60; \"A\" 'B' {{ 1+1 }} @php exit; @endphp";
        $event = CertumReviewPullTest::event($cert->refer_id, [
            'type' => 'supplement_required',
            'customer_text' => $rawText,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => Http::response([
                'code' => 1,
                'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]],
            ]),
        ]);

        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        // 1. 首次投递（ReviewMail::prepare -> ReviewMail::send）
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP', 'isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with('证书申请需要补件');
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $deliveryId = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        app(ReviewDelivery::class)->run($deliveryId);

        // 落库载荷保持普通字符串（已清洗中和尖括号）
        $stored = Notification::query()->latest('id')->firstOrFail();
        $this->assertSame($expectedCleaned, $stored->data['review_action']);

        // 邮件正文不含由事件文本形成的任何 HTML 标签，且兼容 application_ref
        $this->assertStringNotContainsString('<script', $mail->Body);
        $this->assertStringNotContainsString('<img', $mail->Body);
        $this->assertStringNotContainsString('</p>', $mail->Body);
        $this->assertStringNotContainsString('<!--', $mail->Body);
        $this->assertStringContainsString('＜script＞alert(1)＜/script＞', $mail->Body);
        $this->assertStringContainsString($event['application_ref'], $mail->Body);

        // 2. 冒烟测试：后台重发走基线 DefaultNotificationBuilder + NotificationJob + MailChannel，保留显式标题且渲染安全
        $captured = (object) ['body' => null, 'subject' => null];
        $fakeChannel = new class($captured) extends MailChannel
        {
            public function __construct(private object $captured) {}

            protected function makeMail(): Email
            {
                $captured = $this->captured;
                $mock = Mockery::mock(Email::class);
                $mock->configured = true;
                $mock->shouldReceive('isSMTP', 'isHTML')->once();
                $mock->shouldReceive('addAddress')->once()->andReturnTrue();
                $mock->shouldReceive('setSubject')->once()->andReturnUsing(function (string $subject) use ($captured): void {
                    $captured->subject = $subject;
                });
                $mock->shouldReceive('send')->once()->andReturnUsing(function () use ($mock, $captured): bool {
                    $captured->body = $mock->Body;

                    return true;
                });

                return $mock;
            }
        };

        $channelManager = Mockery::mock(ChannelManager::class);
        $channelManager->shouldReceive('channel')->once()->with('mail')->andReturn($fakeChannel);

        $resendData = $stored->data;
        unset($resendData['result']);
        $resendData['subject'] = '管理员显式重发标题';
        unset($resendData['_meta']);
        $job = new NotificationJob(
            'user',
            $user->id,
            $template->id,
            'mail',
            $resendData,
            DefaultNotificationBuilder::class,
        );
        $job->handle(app(NotificationRepository::class), $channelManager);

        $this->assertSame('管理员显式重发标题', $captured->subject);
        $this->assertIsString($captured->body);
        $this->assertStringNotContainsString('<script', $captured->body);
        $this->assertStringNotContainsString('<img', $captured->body);
        $this->assertStringNotContainsString('</p>', $captured->body);
        $this->assertStringNotContainsString('<!--', $captured->body);
        $this->assertStringContainsString('＜script＞alert(1)＜/script＞', $captured->body);
        $this->assertStringContainsString($event['application_ref'], $captured->body);

        $resentRecord = Notification::query()->latest('id')->firstOrFail();
        $this->assertNotSame($stored->id, $resentRecord->id);
        $this->assertSame($expectedCleaned, $resentRecord->data['review_action']);
    }

    public function test_template_upgrade_migration_updates_only_unmodified_defaults_and_keeps_custom_templates_compatible(): void
    {
        $migration = require database_path('migrations/2026_11_27_000004_update_certum_review_templates.php');
        $this->assertFalse(method_exists($migration, 'down'));

        // 模拟老版本已安装的三个模板：
        // - certum_materials_required: 完全未改动的旧默认值
        // - certum_application_rejected: 改过标题与状态，但正文仍是旧默认值
        // - certum_review_retracted: 管理员自定义过正文，且仍引用了 {{ $application_ref }}
        NotificationTemplate::whereIn('code', [
            'certum_materials_required',
            'certum_application_rejected',
            'certum_review_retracted',
        ])->delete();

        NotificationTemplate::create([
            'code' => 'certum_materials_required',
            'name' => '证书申请需要补件',
            'content' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_CONTENT,
            'variables' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_VARIABLES,
            'status' => 1,
        ]);
        NotificationTemplate::create([
            'code' => 'certum_application_rejected',
            'name' => '自定义拒绝标题',
            'content' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_CONTENT,
            'variables' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_VARIABLES,
            'status' => 0,
        ]);
        $customContent = '<p>自定义撤回通知：订单 {{ $order_id }} / 申请 {{ $application_ref }} / {{ $review_action }}</p>';
        NotificationTemplate::create([
            'code' => 'certum_review_retracted',
            'name' => '证书审核通知已撤回',
            'content' => $customContent,
            'variables' => CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_VARIABLES,
            'status' => 1,
        ]);

        // 重复执行迁移保持幂等
        $migration->up();
        $migration->up();

        $defaults = collect(app(CertumReviewNotificationTemplateSeeder::class)->notificationTemplateDefaults())
            ->keyBy('code');

        $materials = NotificationTemplate::where('code', 'certum_materials_required')->firstOrFail();
        $this->assertSame($defaults['certum_materials_required']['content'], $materials->content);
        $this->assertSame(['order_id', 'review_action', 'detail_url'], $materials->variables);

        $rejected = NotificationTemplate::where('code', 'certum_application_rejected')->firstOrFail();
        $this->assertSame($defaults['certum_application_rejected']['content'], $rejected->content);
        $this->assertSame('自定义拒绝标题', $rejected->name);
        $this->assertSame(0, $rejected->status);
        $this->assertSame(['order_id', 'review_action', 'detail_url'], $rejected->variables);

        $retracted = NotificationTemplate::where('code', 'certum_review_retracted')->firstOrFail();
        $this->assertSame($customContent, $retracted->content);
        $this->assertSame(CertumReviewNotificationTemplateSeeder::LEGACY_DEFAULT_VARIABLES, $retracted->variables);

        // 自定义模板仍引用 application_ref 时正常渲染不报错
        $order = $this->createTestOrder($this->createTestUser(), $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $payload = app(CertumReviewNotificationBuilder::class)->build($order, [
            'application_ref' => '30000000-0000-4000-8000-000000000099',
            'customer_text' => '前次审核通知已撤回',
        ], str_repeat('b', 64));
        $renderedCustom = $retracted->render($payload);
        $this->assertStringContainsString('30000000-0000-4000-8000-000000000099', $renderedCustom);
    }

    public function test_replay_of_pre_upgrade_fallback_event_is_not_quarantined_and_keeps_historical_text(): void
    {
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();

        $wireEvent = CertumReviewPullTest::event($cert->refer_id, [
            'type' => 'supplement_required',
            'customer_text' => "1. 请补交营业执照原件\n2. 请补交授权书",
        ]);
        $source = ReviewSource::identity();
        $wireDigest = ReviewEvent::hash(Arr::except($wireEvent, ['order_seq', 'order_id', 'refer_id', 'via', 'notify']));

        // 模拟升级前旧版 M 收下该事件时：payload_sha256 为线协议原文摘要，payload.customer_text 存的是旧固定提示
        DB::table('certum_review_bindings')->insert([
            'source' => $source,
            'upstream_order_id' => 82,
            'application_ref' => $wireEvent['application_ref'],
            'origin_id' => $wireEvent['origin_id'],
            'local_order_id' => $order->id,
            'local_cert_id' => $cert->id,
            'upstream_refer_id' => $cert->refer_id,
            'downstream_refer_id' => null,
        ]);
        DB::table('certum_review_order_streams')->insert(['order_id' => $order->id, 'through' => 1]);
        $storedPayload = $wireEvent;
        $storedPayload['customer_text'] = '请登录订单查看补件要求';
        DB::table('certum_review_inbox')->insert([
            'origin_id' => $wireEvent['origin_id'],
            'event_id' => $wireEvent['event_id'],
            'application_ref' => $wireEvent['application_ref'],
            'seq' => 1,
            'source' => $source,
            'upstream_order_id' => 82,
            'local_order_id' => $order->id,
            'local_cert_id' => $cert->id,
            'order_seq' => 1,
            'payload_sha256' => $wireDigest,
            'payload' => json_encode($storedPayload, JSON_THROW_ON_ERROR),
            'status' => 'projected',
            'notify' => true,
            'received_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        // 升级后上游重发同一事件（带原文）
        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => Http::response([
                'code' => 1,
                'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$wireEvent]],
            ]),
        ]);

        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        // 不判冲突、不隔离，且保留历史固定提示不回填
        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $this->assertDatabaseHas('certum_review_inbox', [
            'event_id' => $wireEvent['event_id'],
            'status' => 'projected',
        ]);
        $row = DB::table('certum_review_inbox')->where('event_id', $wireEvent['event_id'])->first();
        $this->assertSame('请登录订单查看补件要求', json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['customer_text']);
    }

    public function test_legacy_upstream_fallback_and_standard_phrase_still_display_normally(): void
    {
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();

        $fallback = CertumReviewPullTest::event($cert->refer_id, [
            'seq' => 1,
            'order_seq' => 1,
            'event_id' => '10000000-0000-4000-8000-000000000011',
            'type' => 'supplement_required',
            'customer_text' => '请登录订单查看补件要求',
        ]);
        $standard = CertumReviewPullTest::event($cert->refer_id, [
            'seq' => 2,
            'order_seq' => 2,
            'event_id' => '10000000-0000-4000-8000-000000000012',
            'type' => 'supplement_required',
            'customer_text' => '请补交地址证明。',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => Http::response([
                'code' => 1,
                'data' => ['through' => 2, 'next_after' => 2, 'has_more' => false, 'items' => [$fallback, $standard]],
            ]),
        ]);

        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        $this->actingAsUser($user)
            ->getJson('/api/order/certum-review-timeline/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', '请登录订单查看补件要求')
            ->assertJsonPath('data.items.1.customer_text', '请补交地址证明。');
    }

    #[DataProvider('timelineRoles')]
    public function test_shared_fixture_supplement_vector_is_adopted_verbatim_and_replays_idempotently(bool $admin): void
    {
        $this->setReviewUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);
        Cache::put('setting:group_name:callback', ['default' => ['token' => 'demo-callback']], 60);

        $fixture = json_decode(
            file_get_contents(base_path('tests/Fixtures/Certum/review-events-r2.json')),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $vector = $fixture['supplement_customer_text'];
        $expectedText = $vector['customer_text'];

        // Gateway 已清洗与编号的合规文本，本级清洗后应与原文逐字相同且保留完整长数字与混合编号
        $this->assertSame($expectedText, ReviewEvent::safeText([
            'type' => 'supplement_required',
            'customer_text' => $expectedText,
        ]));
        $this->assertStringContainsString('12345678901', $expectedText);
        $this->assertStringContainsString('DOC-AB12345678901X', $expectedText);
        $this->assertStringNotContainsString($vector['content'], $expectedText);
        $this->assertStringNotContainsString($vector['issues'][0]['evidence'], $expectedText);

        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Callback::create(['user_id' => $user->id, 'url' => 'https://8.8.8.8/callback', 'token' => 'demo-token', 'status' => 1]);
        Queue::fake();

        $event = CertumReviewPullTest::event($cert->refer_id, [
            'type' => 'supplement_required',
            'customer_text' => $expectedText,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => Http::response([
                'code' => 1,
                'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]],
            ]),
        ]);

        $pull = app(ReviewPull::class);
        $this->assertSame('done', $pull->page($order->id, 82));

        // 1. 会员端 / 管理端时间线与夹具向量完全一致
        $actor = $admin ? $this->actingAsAdmin() : $this->actingAsUser($user);
        $prefix = $admin ? '/api/admin' : '/api';
        $actor->getJson($prefix.'/order/certum-review-timeline/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', $expectedText);

        // 2. 下游 V2 事件流与夹具向量完全一致
        Auth::forgetGuards();
        $token = ApiToken::createToken($user->id);
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v2/review-events?order_id='.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', $expectedText);

        // 3. 补件邮件正文逐行展示夹具内容且不掩码长数字
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP', 'isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with('证书申请需要补件');
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $mailDeliveryId = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        app(ReviewDelivery::class)->run($mailDeliveryId);

        $this->assertStringContainsString(
            str_replace("\n", '<br>', $expectedText),
            $mail->Body
        );

        // 4. D24 场景：上游重复送达同一事件（如补拉/重放）及重复回调 hint 指向已投影事件时，保持幂等、不报错、不隔离、不重复发信
        $this->assertSame('done', $pull->page(
            $order->id,
            82,
            ['2026-01-01 00:00:00.000000', '2030-01-01 00:00:00.000000'],
            repair: true,
        ));
        $hintKey = str_repeat('d', 64);
        $this->post('/callback', [
            'kind' => 'certum_review_v1',
            'id' => 82,
            'token' => 'demo-callback',
            'delivery_key' => $hintKey,
            'origin_id' => $event['origin_id'],
            'event_id' => $event['event_id'],
            'application_ref' => $event['application_ref'],
        ], ['Idempotency-Key' => $hintKey])->assertOk()->assertJsonPath('data.status', 'stored');

        $this->assertDatabaseCount('certum_review_quarantine', 0);
        $this->assertDatabaseCount('certum_review_inbox', 1);
        $this->assertDatabaseCount('certum_review_notifications', 2);
        $this->assertDatabaseHas('certum_review_hints', [
            'event_id' => $event['event_id'],
            'local_order_id' => $order->id,
        ]);
        $this->assertNotNull(DB::table('certum_review_hints')->where('event_id', $event['event_id'])->value('consumed_at'));
    }

    #[DataProvider('timelineRoles')]
    public function test_bidi_controls_around_numbers_are_stripped_across_timeline_mail_and_downstream_feed(bool $admin): void
    {
        $this->setReviewUpstream();
        $this->seed(CertumReviewNotificationTemplateSeeder::class);

        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $cert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing']);
        Queue::fake();

        $rawText = "1. 请补交编号 \u{202E}12345\u{202C} 对应的发票\n2. 核对申请编号 \u{202E}DOC-12345\u{202C}";
        $expectedText = "1. 请补交编号 12345 对应的发票\n2. 核对申请编号 DOC-12345";
        $event = CertumReviewPullTest::event($cert->refer_id, [
            'type' => 'supplement_required',
            'customer_text' => $rawText,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/review-events?*' => Http::response([
                'code' => 1,
                'data' => ['through' => 1, 'next_after' => 1, 'has_more' => false, 'items' => [$event]],
            ]),
        ]);

        $this->assertSame('done', app(ReviewPull::class)->page($order->id, 82));

        // 1. 会员端 / 管理端时间线不含 U+202E / U+202C，编号正序
        $actor = $admin ? $this->actingAsAdmin() : $this->actingAsUser($user);
        $prefix = $admin ? '/api/admin' : '/api';
        $timelineText = $actor->getJson($prefix.'/order/certum-review-timeline/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', $expectedText)
            ->json('data.items.0.customer_text');
        $this->assertStringNotContainsString("\u{202E}", $timelineText);
        $this->assertStringNotContainsString("\u{202C}", $timelineText);

        // 2. 下游 V2 事件流不含 U+202E / U+202C，编号正序
        Auth::forgetGuards();
        $token = ApiToken::createToken($user->id);
        $feedText = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v2/review-events?order_id='.$order->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.customer_text', $expectedText)
            ->json('data.items.0.customer_text');
        $this->assertStringNotContainsString("\u{202E}", $feedText);
        $this->assertStringNotContainsString("\u{202C}", $feedText);

        // 3. 邮件正文不含 U+202E / U+202C，编号正序
        $mail = Mockery::mock(Email::class);
        $mail->configured = true;
        $mail->shouldReceive('isSMTP', 'isHTML')->once();
        $mail->shouldReceive('addAddress')->once()->with($user->email)->andReturnTrue();
        $mail->shouldReceive('setSubject')->once()->with('证书申请需要补件');
        $mail->shouldReceive('send')->once()->andReturnTrue();
        $this->instance(Email::class, $mail);

        $mailDeliveryId = DB::table('certum_review_notifications')->where('channel', 'mail')->value('id');
        app(ReviewDelivery::class)->run($mailDeliveryId);

        $this->assertStringContainsString('1. 请补交编号 12345 对应的发票<br>2. 核对申请编号 DOC-12345', $mail->Body);
        $this->assertStringNotContainsString("\u{202E}", $mail->Body);
        $this->assertStringNotContainsString("\u{202C}", $mail->Body);
    }

    #[DataProvider('timelineRoles')]
    public function test_timeline_returns_earliest_time_across_pages_for_historical_application(bool $admin): void
    {
        $this->setReviewUpstream();
        $user = $this->createTestUser();
        $order = $this->createTestOrder($user, $this->createTestProduct(['ca' => 'Certum', 'source' => 'default', 'validation_type' => 'ov']));
        $historyCert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'cancelled']);
        $currentCert = $this->createTestCert($order, ['api_id' => '82', 'status' => 'processing', 'last_cert_id' => $historyCert->id]);
        $order->update(['latest_cert_id' => $currentCert->id]);

        $source = ReviewSource::identity();
        $historyRef = '30000000-0000-4000-8000-000000000051';
        $originId = '20000000-0000-4000-8000-000000000001';

        DB::table('certum_review_bindings')->insert([
            'source' => $source,
            'upstream_order_id' => 82,
            'application_ref' => $historyRef,
            'origin_id' => $originId,
            'local_order_id' => $order->id,
            'local_cert_id' => $historyCert->id,
            'upstream_refer_id' => $historyCert->refer_id,
            'downstream_refer_id' => null,
        ]);
        DB::table('certum_review_order_streams')->insert(['order_id' => $order->id, 'through' => 51]);

        $rows = [];
        for ($seq = 1; $seq <= 51; $seq++) {
            $isEarliestOnPageTwo = $seq === 51;
            $payload = CertumReviewPullTest::event($historyCert->refer_id, [
                'order_seq' => $seq,
                'seq' => $seq,
                'event_id' => sprintf('10000000-0000-4000-8000-%012d', $seq),
                'application_ref' => $historyRef,
                'type' => 'supplement_required',
                // 第 2 条的发生时间为空字符串：条目展示为空，其更早的观察时间不得成为整组最早时间
                'occurred_at' => $isEarliestOnPageTwo ? '2026-11-20T01:00:00Z' : ($seq === 2 ? '' : null),
                'observed_at' => $isEarliestOnPageTwo ? '2026-11-21T09:00:00Z' : ($seq === 2 ? '2020-01-01T12:00:00Z' : '2026-11-21T08:00:00Z'),
                'recorded_at' => '2026-11-21T09:01:00Z',
                'customer_text' => '补件要求 '.$seq,
                'historical' => $isEarliestOnPageTwo,
            ]);
            $rows[] = [
                'origin_id' => $originId,
                'event_id' => $payload['event_id'],
                'application_ref' => $historyRef,
                'seq' => $seq,
                'source' => $source,
                'upstream_order_id' => 82,
                'local_order_id' => $order->id,
                'local_cert_id' => $historyCert->id,
                'order_seq' => $seq,
                'payload_sha256' => ReviewEvent::hash($payload),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'projected',
                'notify' => false,
                'received_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ];
        }

        // 未投影的隔离事件即使时间更早，也不得影响整组最早展示时间
        $quarantinedPayload = CertumReviewPullTest::event($historyCert->refer_id, [
            'order_seq' => 52,
            'seq' => 52,
            'event_id' => '10000000-0000-4000-8000-000000000052',
            'application_ref' => $historyRef,
            'type' => 'supplement_required',
            'occurred_at' => '2026-11-18T00:00:00Z',
            'observed_at' => '2026-11-18T00:00:00Z',
            'customer_text' => '隔离记录',
        ]);
        $rows[] = [
            'origin_id' => $originId,
            'event_id' => $quarantinedPayload['event_id'],
            'application_ref' => $historyRef,
            'seq' => 52,
            'source' => $source,
            'upstream_order_id' => 82,
            'local_order_id' => $order->id,
            'local_cert_id' => $historyCert->id,
            'order_seq' => null,
            'payload_sha256' => ReviewEvent::hash($quarantinedPayload),
            'payload' => json_encode($quarantinedPayload, JSON_THROW_ON_ERROR),
            'status' => 'quarantined',
            'notify' => false,
            'received_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ];

        DB::table('certum_review_inbox')->insert($rows);

        $actor = $admin ? $this->actingAsAdmin() : $this->actingAsUser($user);
        $prefix = $admin ? '/api/admin' : '/api';

        // 第一页（前 50 条时间均为 2026-11-21）即返回整组最早展示时间 2026-11-20T01:00:00Z，
        // 且最早时间查询只提取标量时间字段，不读取完整 payload 列。
        DB::flushQueryLog();
        DB::enableQueryLog();
        $actor->getJson($prefix.'/order/certum-review-timeline/'.$order->id)
            ->assertOk()
            ->assertJsonCount(50, 'data.items')
            ->assertJsonPath('data.next_after', 50)
            ->assertJsonPath('data.items.0.time', '2026-11-21T08:00:00Z')
            ->assertJsonPath('data.items.1.time', '')
            ->assertJsonPath('data.application_earliest_times.'.$historyRef, '2026-11-20T01:00:00Z');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $earliestQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'certum_review_inbox') && str_contains($sql, 'display_time')
        ));
        $this->assertCount(1, $earliestQueries);
        $this->assertStringContainsString('distinct', strtolower($earliestQueries[0]));
        $this->assertStringContainsString('$.occurred_at', $earliestQueries[0]);
        $this->assertStringContainsString('$.observed_at', $earliestQueries[0]);
        $this->assertDoesNotMatchRegularExpression('/select\s+.*(?:\*|,?\s*`payload`\s*(?:,|from))/i', $earliestQueries[0]);

        // 第二页加载后整组最早展示时间保持不变
        $actor->getJson($prefix.'/order/certum-review-timeline/'.$order->id.'?after=50')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.next_after', null)
            ->assertJsonPath('data.items.0.time', '2026-11-20T01:00:00Z')
            ->assertJsonPath('data.application_earliest_times.'.$historyRef, '2026-11-20T01:00:00Z');
    }

    private function setReviewUpstream(): void
    {
        Cache::forever('setting:group_name:ca', ['url' => 'https://upstream.example/api/v2', 'token' => 'example-test-token']);
        ReviewState::connectedAt(ReviewSource::identity(), now('UTC')->format('Y-m-d H:i:s.u'));
    }
}
