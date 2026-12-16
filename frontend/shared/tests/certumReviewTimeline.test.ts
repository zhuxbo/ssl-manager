import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { stripTypeScriptTypes } from "node:module";
import test from "node:test";
import { createSSRApp, effectScope, nextTick, reactive } from "vue";
import { compileScript, compileTemplate, parse } from "vue/compiler-sfc";
import { renderToString } from "vue/server-renderer";
import {
  channelStatusLabel,
  groupCertumReviews,
  reviewEventLabels,
  reviewGroupTitle
} from "../src/components/certumReviewGroups.ts";

async function compileSsr(source: string, filename: string) {
  const result = compileTemplate({
    source,
    filename,
    id: "certum-review-timeline-test",
    ssr: true,
    ssrCssVars: []
  });
  assert.deepEqual(result.errors, []);
  const code = result.code.replace(
    /from "(vue(?:\/server-renderer)?)"/g,
    (_, name: string) => `from ${JSON.stringify(import.meta.resolve(name))}`
  );
  return (
    await import(
      `data:text/javascript;base64,${Buffer.from(code).toString("base64")}`
    )
  ).ssrRender;
}

test("同订单重签按原申请分组，当前申请独立显示", () => {
  const original = { application_ref: "original", current: false };
  const successor = { application_ref: "successor", current: true };
  const late = { ...original, type: "rejected" };

  assert.deepEqual(groupCertumReviews([original, successor, late]), [
    ["successor", [successor]],
    ["original", [late, original]]
  ]);
});

test("事件按时间倒序，最新在上；历史组按最新事件倒序", () => {
  const ev = (id: string, ref: string, time: string, current = false) => ({
    event_id: id,
    application_ref: ref,
    current,
    time
  });
  const a1 = ev("a1", "a", "2026-11-30T01:27:52Z", true);
  const a2 = ev("a2", "a", "2026-11-30T01:39:20Z", true);
  const b1 = ev("b1", "b", "2026-11-10T00:00:00Z");
  const c1 = ev("c1", "c", "2026-11-20T00:00:00Z");
  assert.deepEqual(groupCertumReviews([b1, c1, a1, a2]), [
    ["a", [a2, a1]],
    ["c", [c1]],
    ["b", [b1]]
  ]);
});

test("回调与邮件状态显示中文，未知值保留原文", () => {
  assert.equal(channelStatusLabel("unknown"), "结果未确认");
  assert.equal(channelStatusLabel("acknowledged"), "已送达");
  assert.equal(channelStatusLabel("skipped_no_email"), "未发送（无邮箱）");
  assert.equal(channelStatusLabel("brand_new"), "brand_new");
});

test("分组标题区分当前申请与历史申请最早事件日期", () => {
  assert.equal(
    reviewGroupTitle([{ current: true, time: "2026-11-27T14:35:55Z" }]),
    "当前申请"
  );

  // 即使事件不是按时间升序排列，也取该组最早一条事件的日期
  const expectedDate = new Date("2026-11-20T01:00:00Z");
  const formatted = `${expectedDate.getFullYear()}/${String(expectedDate.getMonth() + 1).padStart(2, "0")}/${String(expectedDate.getDate()).padStart(2, "0")}`;
  assert.equal(
    reviewGroupTitle([
      { current: false, time: "2026-11-25T10:00:00Z" },
      { current: false, time: "2026-11-20T01:00:00Z" },
      { current: false, time: "2026-11-22T08:00:00Z" }
    ]),
    `历史申请 · ${formatted}`
  );

  assert.equal(reviewGroupTitle([{ current: false, time: null }]), "历史申请");
});

test("跨页历史申请优先使用接口提供的整组最早时间，加载第二页后标题不变", async () => {
  const historyRef = "22222222-3333-4444-8555-666666666666";
  const pageOneItems = Array.from({ length: 50 }, (_, index) => ({
    event_id: `evt-${index + 1}`,
    application_ref: historyRef,
    current: false,
    type: "supplement_required",
    state: null,
    time: "2026-11-21T08:00:00Z",
    customer_text: `补件要求 ${index + 1}`,
    historical: false
  }));
  const pageTwoItem = {
    event_id: "evt-51",
    application_ref: historyRef,
    current: false,
    type: "supplement_required",
    state: null,
    time: "2026-11-20T01:00:00Z",
    customer_text: "较早发生的补录记录",
    historical: true
  };
  const earliestFromApi = { [historyRef]: "2026-11-20T01:00:00Z" };
  const earliest = new Date("2026-11-20T01:00:00Z");
  const expectedTitle = `历史申请 · ${earliest.getFullYear()}/${String(earliest.getMonth() + 1).padStart(2, "0")}/${String(earliest.getDate()).padStart(2, "0")}`;

  assert.equal(
    reviewGroupTitle(pageOneItems, earliestFromApi[historyRef]),
    expectedTitle
  );
  assert.equal(
    reviewGroupTitle(
      [...pageOneItems, pageTwoItem],
      earliestFromApi[historyRef]
    ),
    expectedTitle
  );

  const file = new URL(
    "../src/components/CertumReviewTimeline.vue",
    import.meta.url
  );
  const { descriptor } = parse(readFileSync(file, "utf8"));
  assert.ok(descriptor.template, "缺少模板定义");
  const ssrRender = await compileSsr(
    descriptor.template.content,
    file.pathname
  );

  const renderPage = async (loaded: typeof pageOneItems) =>
    renderToString(
      createSSRApp({
        components: {
          "el-button": { template: "<button><slot /></button>" }
        },
        setup: () => ({
          groups: groupCertumReviews(loaded),
          earliestTimes: earliestFromApi,
          reviewGroupTitle,
          reviewEventLabels,
          states: {
            superseded: "已替代",
            resolved: "已解决",
            retracted: "已撤回"
          },
          error: false,
          loading: false,
          nextAfter: null,
          health: null,
          admin: false,
          load: () => {}
        }),
        ssrRender
      })
    );

  const firstPageHtml = await renderPage(pageOneItems);
  const secondPageHtml = await renderPage([...pageOneItems, pageTwoItem]);
  assert.ok(firstPageHtml.includes(expectedTitle));
  assert.ok(secondPageHtml.includes(expectedTitle));
  assert.ok(!firstPageHtml.includes(historyRef));
  assert.ok(!secondPageHtml.includes(historyRef));
});

test("补件解除只保留原要求的已解决标记，不影响受理与撤回", () => {
  const application = { application_ref: "current", current: true };
  const required = {
    ...application,
    type: "supplement_required",
    state: "resolved"
  };
  const resolved = { ...application, type: "supplement_resolved" };
  const accepted = { ...application, type: "accepted" };
  const retracted = { ...application, type: "retracted" };
  assert.deepEqual(
    groupCertumReviews([required, accepted, resolved, retracted]),
    [["current", [retracted, accepted, required]]]
  );
});

test("时间线隐藏申请标识、按行渲染补件要求且转义特殊字符", async () => {
  const file = new URL(
    "../src/components/CertumReviewTimeline.vue",
    import.meta.url
  );
  const { descriptor } = parse(readFileSync(file, "utf8"));
  assert.ok(descriptor.template, "缺少模板定义");
  assert.match(
    descriptor.styles.map(style => style.content).join("\n"),
    /\.review-text\s*\{[^}]*white-space:\s*pre-wrap/
  );

  const currentRef = "dc75a8ad-1a7b-485e-9b15-666439f922f6";
  const historyRef = "11111111-2222-4333-8444-555555555555";
  const items = [
    {
      event_id: "evt-history-2",
      application_ref: historyRef,
      current: false,
      type: "rejected",
      state: null,
      time: "2026-11-21T09:00:00Z",
      customer_text: "本次证书申请已被拒绝",
      historical: false
    },
    {
      event_id: "evt-history-1",
      application_ref: historyRef,
      current: false,
      type: "supplement_required",
      state: "resolved",
      time: "2026-11-20T01:00:00Z",
      customer_text: "请补交地址证明。",
      historical: false
    },
    {
      event_id: "evt-current-5",
      application_ref: currentRef,
      current: true,
      type: "verification_passed",
      label: "验证已通过",
      time: "2026-11-27T18:00:00Z",
      customer_text: "Certum 已完成验证，证书即将签发。",
      historical: false
    },
    {
      event_id: "evt-current-4",
      application_ref: currentRef,
      current: true,
      type: "validation_email_sent",
      label: "验证邮件已发送",
      time: "2026-11-27T17:00:00Z",
      customer_text:
        "Certum 已向 someone@example.com 发送验证邮件，请查收并直接回复该邮件完成验证。",
      historical: false
    },
    {
      event_id: "evt-current-3",
      application_ref: currentRef,
      current: true,
      type: "supplement_resolved",
      state: null,
      time: "2026-11-27T16:00:00Z",
      customer_text: "补件要求已解除",
      historical: false
    },
    {
      event_id: "evt-current-2",
      application_ref: currentRef,
      current: true,
      type: "accepted",
      state: null,
      time: "2026-11-27T15:00:00Z",
      customer_text: "材料已审核并提交 CA",
      historical: false
    },
    {
      event_id: "evt-current-1",
      application_ref: currentRef,
      current: true,
      type: "supplement_required",
      state: "resolved",
      time: "2026-11-27T14:35:55Z",
      customer_text: "1. 请补交营业执照\n2. 请补交 <script>alert(1)</script>",
      historical: false
    }
  ];

  const component = {
    components: {
      "el-button": { template: "<button><slot /></button>" }
    },
    setup: () => ({
      groups: groupCertumReviews(items),
      earliestTimes: {},
      reviewGroupTitle,
      reviewEventLabels,
      states: {
        superseded: "已替代",
        resolved: "已解决",
        retracted: "已撤回"
      },
      error: false,
      loading: false,
      nextAfter: null,
      health: null,
      admin: false,
      load: () => {}
    }),
    ssrRender: await compileSsr(descriptor.template.content, file.pathname)
  };

  const html = await renderToString(createSSRApp(component));
  assert.ok(!html.includes(currentRef), "不应显示当前申请 UUID");
  assert.ok(!html.includes(historyRef), "不应显示历史申请 UUID");
  assert.ok(html.includes("当前申请"));
  const sections = [
    ...html.matchAll(/<details\b([^>]*)><summary>\s*([^<]+)<\/summary>/g)
  ];
  assert.equal(sections[0][2].trim(), "当前申请");
  assert.match(sections[0][1], /\bopen\b/);
  assert.doesNotMatch(sections[1][1], /\bopen\b/);

  const earliest = new Date("2026-11-20T01:00:00Z");
  const expectedDate = `${earliest.getFullYear()}/${String(earliest.getMonth() + 1).padStart(2, "0")}/${String(earliest.getDate()).padStart(2, "0")}`;
  assert.ok(html.includes(`历史申请 · ${expectedDate}`));
  assert.ok(
    html.includes(
      '<p class="review-text">1. 请补交营业执照\n2. 请补交 &lt;script&gt;alert(1)&lt;/script&gt;</p>'
    )
  );
  assert.ok(!html.includes("<script>"));
  assert.match(html, /<strong>订单材料已受理<\/strong>.*材料已审核并提交 CA/s);
  assert.doesNotMatch(html, /补件要求已解除/);
  assert.match(html, /<strong>要求补件<\/strong>\s*<span>已解决<\/span>/);
  assert.match(
    html,
    /<strong>验证邮件已发送<\/strong>[\s\S]*?直接回复该邮件完成验证。/
  );
  assert.match(html, /<strong>验证已通过<\/strong>[\s\S]*?证书即将签发。/);
});

test("时间线运行时状态机：syncKey 无闪烁替换、切单清空、并发竞态丢弃旧响应且支持分页追加", async () => {
  const file = new URL(
    "../src/components/CertumReviewTimeline.vue",
    import.meta.url
  );
  const { descriptor } = parse(readFileSync(file, "utf8"), {
    filename: file.pathname
  });
  const compiled = compileScript(descriptor, {
    id: "certum-review-timeline-runtime-test",
    inlineTemplate: false
  });

  type PendingCall = {
    url: string;
    params: { after: number };
    resolve: (value: unknown) => void;
    reject: (reason?: unknown) => void;
  };
  const calls: PendingCall[] = [];
  const mockKey = "__certumReviewTimelineTestHttp";
  (globalThis as Record<string, unknown>)[mockKey] = {
    get: (url: string, config: { params: { after: number } }) =>
      new Promise((resolve, reject) => {
        calls.push({ url, params: config.params, resolve, reject });
      })
  };

  const mockHttpModule = `data:text/javascript;base64,${Buffer.from(
    `export const http = globalThis[${JSON.stringify(mockKey)}];`
  ).toString("base64")}`;
  const groupsModule = import.meta
    .resolve("../src/components/certumReviewGroups.ts");
  const vueModule = import.meta.resolve("vue");

  const stripped = stripTypeScriptTypes(compiled.content)
    .replace(/from\s+["']vue["']/g, `from ${JSON.stringify(vueModule)}`)
    .replace(
      /from\s+["']\.\.\/utils["']/g,
      `from ${JSON.stringify(mockHttpModule)}`
    )
    .replace(
      /from\s+["']\.\/certumReviewGroups["']/g,
      `from ${JSON.stringify(groupsModule)}`
    );

  const component = (
    await import(
      `data:text/javascript;base64,${Buffer.from(stripped).toString("base64")}`
    )
  ).default;

  const makeEvent = (id: string, text: string, time: string) => ({
    event_id: id,
    application_ref: "app-current",
    current: true,
    type: "accepted",
    state: null,
    time,
    customer_text: text,
    historical: false
  });

  const props = reactive<{
    orderId: number;
    certId?: number;
    syncKey?: string;
    admin?: boolean;
  }>({
    orderId: 101,
    certId: 1,
    syncKey: "s1",
    admin: true
  });

  const scope = effectScope();
  try {
    const state = scope.run(() =>
      component.setup(props, { expose: () => {} })
    ) as {
      events: { value: ReturnType<typeof makeEvent>[] };
      earliestTimes: { value: Record<string, string> };
      nextAfter: { value: number | null };
      health: { value: { isolated: number; waiting: number } | undefined };
      loading: { value: boolean };
      error: { value: boolean };
      load: (after: number | null, replace?: boolean) => Promise<void>;
    };

    // 1. 首次挂载发起 after=0 请求并写入状态
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, "/order/certum-review-timeline/101");
    assert.deepEqual(calls[0].params, { after: 0 });
    assert.equal(state.loading.value, true);

    calls[0].resolve({
      code: 1,
      data: {
        items: [makeEvent("e1", "材料已审核并提交 CA", "2026-12-01T10:00:00Z")],
        application_earliest_times: { "app-current": "2026-12-01T10:00:00Z" },
        next_after: 1,
        health: { isolated: 0, waiting: 1 }
      }
    });
    await nextTick();
    await Promise.resolve();
    assert.equal(state.loading.value, false);
    assert.deepEqual(
      state.events.value.map(item => item.event_id),
      ["e1"]
    );
    assert.equal(state.nextAfter.value, 1);

    // 2. 加载更多分页：追加而非覆盖
    const pageTwoPromise = state.load(state.nextAfter.value);
    assert.equal(calls.length, 2);
    assert.deepEqual(calls[1].params, { after: 1 });
    calls[1].resolve({
      code: 1,
      data: {
        items: [makeEvent("e2", "验证已通过", "2026-12-01T12:00:00Z")],
        application_earliest_times: { "app-old": "2026-11-20T00:00:00Z" },
        next_after: null,
        health: { isolated: 0, waiting: 0 }
      }
    });
    await pageTwoPromise;
    assert.deepEqual(
      state.events.value.map(item => item.event_id),
      ["e1", "e2"]
    );
    assert.deepEqual(state.earliestTimes.value, {
      "app-current": "2026-12-01T10:00:00Z",
      "app-old": "2026-11-20T00:00:00Z"
    });

    // 3. 手动刷新/同步仅变更 syncKey：请求在途保留旧数据不闪烁，并发后发先至时丢弃过期响应
    props.syncKey = "s2";
    await nextTick();
    assert.equal(calls.length, 3);
    assert.deepEqual(calls[2].params, { after: 0 });
    assert.deepEqual(
      state.events.value.map(item => item.event_id),
      ["e1", "e2"],
      "同订单/同证书刷新在途不应清空已有时间线造成闪烁"
    );

    props.syncKey = "s3";
    await nextTick();
    assert.equal(calls.length, 4);

    // 后发请求 s3 先返回：整页替换而非重复 push，且移除旧键 app-old
    calls[3].resolve({
      code: 1,
      data: {
        items: [makeEvent("e3", "最新事件", "2026-12-02T08:00:00Z")],
        application_earliest_times: { "app-current": "2026-12-02T08:00:00Z" },
        next_after: null,
        health: { isolated: 0, waiting: 0 }
      }
    });
    await nextTick();
    await Promise.resolve();
    assert.equal(state.loading.value, false);
    assert.deepEqual(
      state.events.value.map(item => item.event_id),
      ["e3"]
    );
    assert.deepEqual(state.earliestTimes.value, {
      "app-current": "2026-12-02T08:00:00Z"
    });

    // 迟到的旧请求 s2 返回：必须被 generation 守卫丢弃
    calls[2].resolve({
      code: 1,
      data: {
        items: [makeEvent("e-stale", "过期响应", "2026-12-01T00:00:00Z")],
        application_earliest_times: { stale: "2026-12-01T00:00:00Z" },
        next_after: 99,
        health: { isolated: 9, waiting: 9 }
      }
    });
    await nextTick();
    await Promise.resolve();
    assert.deepEqual(
      state.events.value.map(item => item.event_id),
      ["e3"]
    );
    assert.equal(state.nextAfter.value, null);
    assert.deepEqual(state.health.value, { isolated: 0, waiting: 0 });

    // 4. 切换 orderId / certId：请求未返回前立即清空旧数据，避免串单展示
    props.orderId = 202;
    await nextTick();
    assert.equal(calls.length, 5);
    assert.equal(calls[4].url, "/order/certum-review-timeline/202");
    assert.deepEqual(state.events.value, []);
    assert.deepEqual(state.earliestTimes.value, {});
    assert.equal(state.health.value, undefined);
    assert.equal(state.nextAfter.value, null);

    calls[4].resolve({
      code: 1,
      data: {
        items: [makeEvent("e-202", "新订单事件", "2026-12-03T00:00:00Z")],
        application_earliest_times: { "app-202": "2026-12-03T00:00:00Z" },
        next_after: null
      }
    });
    await nextTick();
    await Promise.resolve();
    assert.deepEqual(
      state.events.value.map(item => item.event_id),
      ["e-202"]
    );
  } finally {
    scope.stop();
    delete (globalThis as Record<string, unknown>)[mockKey];
  }
});

test("管理端与会员端四类产品详情均向时间线传递 order.sync", () => {
  const frontendRoot = new URL("../../", import.meta.url);
  for (const role of ["admin", "user"]) {
    for (const product of ["ssl", "codesign", "docsign", "smime"]) {
      const file = new URL(
        `${role}/src/views/order/detail/components/${product}/process.vue`,
        frontendRoot
      );
      const tag = readFileSync(file, "utf8").match(
        /<CertumReviewTimeline\b[^>]*\/>/
      )?.[0];
      assert.ok(tag, `${role}/${product} 缺少 CertumReviewTimeline`);
      assert.match(tag, /:sync-key="order\.sync"/);
    }
  }
});
