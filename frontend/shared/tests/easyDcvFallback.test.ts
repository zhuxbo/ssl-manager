import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import vm from "node:vm";

function loadApi(
  handler: (url: string, body: { domain: string; type: string }) => unknown
) {
  const calls: string[] = [];
  const context = vm.createContext({
    window: {},
    AbortSignal,
    URL,
    fetch: async (url: string, options: { body: string }) => {
      calls.push(url);
      const data = handler(url, JSON.parse(options.body));
      return { ok: true, json: async () => data };
    }
  });
  for (const file of ["config", "api"]) {
    vm.runInContext(
      readFileSync(
        new URL(
          `../../../plugins/easy/frontend/web/js/${file}.js`,
          import.meta.url
        ),
        "utf8"
      ),
      context
    );
    context.Config = context.window.Config;
  }
  return { api: context.window.API, calls };
}

const record = {
  domain: "www.example.com",
  method: "txt",
  owner: "_certum.example.com",
  value: "Token",
  direct_txt: true
};
const response = (records: unknown[]) => ({ code: 1, data: { records } });

for (const [data, expectedChecked] of [
  [{ code: 0, msg: "查询失败" }, undefined],
  [{ code: 1, data: {} }, undefined],
  [response([{ name: "chain.test", type: "TXT", value: "Token" }]), false],
  [response([{ type: "TXT", value: "Token" }]), false],
  [response([{ name: record.owner, type: "TXT", value: "token" }]), false]
] as const) {
  test(`简易申请页直接 TXT 不匹配或检测失败均不回落并保持三态 ${JSON.stringify(data)}`, async () => {
    const { api, calls } = loadApi(() => data);
    const result = await api.verifyDnsRow(record);
    assert.equal(result.checked, expectedChecked);
    assert.ok(result.error);
    assert.equal(calls.length, 1);
  });
}

test("简易申请页请求失败时切换节点，本站收到准确查询主机", async () => {
  const { api, calls } = loadApi((url, body) => {
    if (url.startsWith("https:")) throw new Error("unavailable");
    assert.deepEqual(body, { domain: record.owner, type: "TXT" });
    return response([
      { name: record.owner + ".", type: "TXT", value: '"Token"' }
    ]);
  });
  assert.equal((await api.verifyDnsRow(record)).checked, true);
  assert.equal(calls.at(-1), "/api/dns/query");
});

test("委托使用本条主机和冻结目标，目标 TXT 必须直接且大小写一致", async () => {
  const delegated = {
    ...record,
    owner: "_certum.www.example.com",
    is_delegate: true,
    delegation_target: "www.proxy.test"
  };
  const values = new Map([
    [
      "CNAME:" + delegated.owner,
      [{ name: delegated.owner, type: "CNAME", value: "WWW.PROXY.TEST." }]
    ],
    [
      "TXT:" + delegated.delegation_target,
      [{ name: delegated.delegation_target, type: "TXT", value: "Token" }]
    ],
    [
      "TXT:" + delegated.owner,
      [{ name: delegated.delegation_target, type: "TXT", value: "Token" }]
    ]
  ]);
  const { api } = loadApi((url, body) =>
    response(values.get(body.type + ":" + body.domain) || [])
  );
  assert.equal((await api.verifyDnsRow(delegated)).checked, true);
  for (const name of ["other.proxy.test", ""]) {
    values.set("TXT:" + delegated.delegation_target, [
      { name, type: "TXT", value: "Token" }
    ]);
    assert.equal((await api.verifyDnsRow(delegated)).checked, false);
  }
  values.set("TXT:" + delegated.delegation_target, [
    { name: delegated.delegation_target, type: "TXT", value: "token" }
  ]);
  assert.equal((await api.verifyDnsRow(delegated)).checked, false);
  values.set("TXT:" + delegated.owner, [
    { name: delegated.owner, type: "TXT", value: "conflict" }
  ]);
  assert.match(
    (await api.verifyDnsRow(delegated)).delegation_txt_conflict,
    /同名 TXT/
  );
  assert.equal(
    (await api.verifyDnsRow({ ...delegated, delegation_target: "" })).checked,
    undefined
  );
});

test("简易申请页在缺少 AbortSignal.timeout 的老浏览器环境回退到 AbortController", async () => {
  const context = vm.createContext({
    window: {} as Record<string, any>,
    AbortSignal: {},
    AbortController,
    setTimeout,
    clearTimeout,
    URL,
    fetch: async (_url: string, options: { signal?: AbortSignal }) => {
      assert.ok(options.signal);
      return {
        ok: true,
        json: async () =>
          response([{ name: record.owner, type: "TXT", value: "Token" }])
      };
    }
  });
  for (const file of ["config", "api"]) {
    vm.runInContext(
      readFileSync(
        new URL(
          `../../../plugins/easy/frontend/web/js/${file}.js`,
          import.meta.url
        ),
        "utf8"
      ),
      context
    );
    context.Config = context.window.Config;
  }
  const result = await context.window.API.verifyDnsRow(record);
  assert.equal(result.checked, true);
});

test("简易申请页文件 DCV 缺少结果直接报错，不回落", async () => {
  const { api, calls } = loadApi(() => ({ code: 0, msg: "域名不合法" }));
  await assert.rejects(
    api.verifyDCV({ domain: "example.com", method: "http" }),
    /域名不合法/
  );
  assert.equal(calls.length, 1);
});

test("简易申请页委托未检测到时返回未检测到与系统尚未写入，并支持多跳 CNAME 链提示与三态未知结果", async () => {
  const owner = "_pki-validation.example.com";
  const target = "label.autohttps.net";
  const delegated = {
    domain: "oss.example.com",
    method: "txt",
    owner,
    value: "Token",
    is_delegate: true,
    delegation_target: target
  };

  // 1. 外部节点返回「未找到 DNS 记录」-> CNAME 报「未检测到」，TXT 未写入报「系统尚未写入」
  const missingApi = loadApi((_url, body) =>
    body.domain === target && body.type === "TXT"
      ? response([{ name: target, type: "TXT", value: "Token" }])
      : { code: 0, msg: "未找到 DNS 记录", errors: [body] }
  ).api;
  const missing = await missingApi.verifyDnsRow(delegated);
  assert.equal(missing.checked, false);
  assert.equal(missing.delegation_cname_checked, false);
  assert.equal(missing.delegation_cname_error, "未检测到");
  assert.equal(missing.delegation_txt_checked, true);
  assert.equal(missing.error, "未检测到");

  const unWrittenTxtApi = loadApi((_url, body) =>
    body.domain === owner && body.type === "CNAME"
      ? response([{ name: owner, type: "CNAME", value: target }])
      : { code: 0, msg: "No DNS records found" }
  ).api;
  const unWrittenTxt = await unWrittenTxtApi.verifyDnsRow(delegated);
  assert.equal(unWrittenTxt.checked, false);
  assert.equal(unWrittenTxt.delegation_txt_error, "系统尚未写入");
  assert.equal(unWrittenTxt.error, "系统尚未写入");

  const deniedApi = loadApi(() => ({
    code: 0,
    msg: "无权限查询 DNS 记录"
  })).api;
  const denied = await deniedApi.verifyDnsRow(delegated);
  assert.equal(denied.checked, undefined);
  assert.equal(denied.delegation_cname_checked, undefined);
  assert.equal(denied.error, "无权限查询 DNS 记录");

  // 2. 委托多跳 CNAME 链通过并给出多跳提示
  const chainApi = loadApi((_url, body) => {
    if (body.type === "CNAME" && body.domain === owner) {
      return response([
        { name: owner, type: "CNAME", value: "mid.example.com" }
      ]);
    }
    if (body.type === "CNAME" && body.domain === "mid.example.com") {
      return response([
        { name: "mid.example.com", type: "CNAME", value: target }
      ]);
    }
    if (body.type === "TXT" && body.domain === target) {
      return response([{ name: target, type: "TXT", value: "Token" }]);
    }
    return { code: 0, msg: "未找到 DNS 记录" };
  }).api;
  const chainedDelegation = await chainApi.verifyDnsRow(delegated);
  assert.equal(chainedDelegation.checked, true);
  assert.equal(chainedDelegation.delegation_cname_checked, true);
  assert.equal(
    chainedDelegation.delegation_cname_detected,
    `mid.example.com → ${target}`
  );
  assert.equal(
    chainedDelegation.notice,
    `检测到当前通过多跳 CNAME 链（${owner} → mid.example.com → ${target}）指向委托目标`
  );

  // 3. 普通 TXT 经 CNAME 链匹配时通过并给出提示
  const txtApi = loadApi(() =>
    response([
      { name: owner, type: "CNAME", value: target },
      { name: target, type: "TXT", value: "Token" }
    ])
  ).api;
  const txtResult = await txtApi.verifyDnsRow({
    domain: "oss.example.com",
    method: "txt",
    owner,
    value: "Token",
    is_delegate: false,
    direct_txt: false
  });
  assert.equal(txtResult.checked, true);
  assert.equal(txtResult.error, "");
  assert.match(txtResult.notice, /CNAME 链/);

  // 4. 委托目标 TXT 查询失败或全部节点不可用时保持三态 undefined，不误报「系统尚未写入」且不泄漏内部字段
  const timeoutApi = loadApi((_url, body) => {
    if (body.type === "CNAME" && body.domain === owner) {
      return response([{ type: "CNAME", value: target }]);
    }
    if (body.type === "TXT" && body.domain === target) {
      return { code: 0, msg: "上游 DNS 超时" };
    }
    return { code: 0, msg: "未找到 DNS 记录" };
  }).api;
  const timeoutRes = await timeoutApi.verifyDnsRow(delegated);
  assert.equal(timeoutRes.checked, undefined);
  assert.equal(timeoutRes.delegation_cname_checked, true);
  assert.equal(timeoutRes.delegation_txt_checked, undefined);
  assert.equal(timeoutRes.delegation_txt_error, "上游 DNS 超时");
  assert.equal(timeoutRes.error, "上游 DNS 超时");
  assert.equal("ok" in timeoutRes, false);

  const downApi = loadApi(() => {
    throw new Error("network down");
  }).api;
  const downRes = await downApi.verifyDnsRow(delegated);
  assert.equal(downRes.checked, undefined);
  assert.equal(downRes.delegation_cname_checked, undefined);
  assert.equal(downRes.delegation_txt_checked, undefined);
  assert.equal(downRes.error, "检测服务不可用");

  // 5. 委托目标尚未就绪时直接短路，不发 DNS 请求且保持三态 undefined
  const unready = loadApi(() => {
    throw new Error("should not query");
  });
  const unreadyRes = await unready.api.verifyDnsRow({
    ...delegated,
    delegation_target: ""
  });
  assert.equal(unreadyRes.checked, undefined);
  assert.equal(unreadyRes.delegation_cname_checked, undefined);
  assert.equal(unreadyRes.delegation_txt_checked, undefined);
  assert.equal(unreadyRes.error, "该域名的委托记录尚未就绪");
  assert.equal(unready.calls.length, 0);
});
