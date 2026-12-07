import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { createSSRApp } from "vue";
import { compileTemplate, parse } from "vue/compiler-sfc";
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
      state: null,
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
  assert.match(
    html,
    /<strong>订单材料已受理<\/strong>.*材料已审核并提交 CA/s
  );
  assert.match(
    html,
    /<strong>补件要求已解除<\/strong>.*补件要求已解除/s
  );
  assert.match(
    html,
    /<strong>验证邮件已发送<\/strong>[\s\S]*?直接回复该邮件完成验证。/
  );
  assert.match(html, /<strong>验证已通过<\/strong>[\s\S]*?证书即将签发。/);
});

test("时间线接入 order.sync 以支持手动刷新与同步重载", () => {
  const componentSource = readFileSync(
    new URL("../src/components/CertumReviewTimeline.vue", import.meta.url),
    "utf8"
  );
  assert.match(componentSource, /syncKey\?:\s*string \| number/);
  assert.match(
    componentSource,
    /\[\s*props\.orderId\s*,\s*props\.certId\s*,\s*props\.syncKey\s*\]/
  );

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
