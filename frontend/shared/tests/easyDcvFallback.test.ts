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

for (const data of [
  { code: 0, msg: "查询失败" },
  { code: 1, data: {} },
  response([{ name: "chain.test", type: "TXT", value: "Token" }]),
  response([{ type: "TXT", value: "Token" }]),
  response([{ name: record.owner, type: "TXT", value: "token" }])
]) {
  test(`简易申请页直接 TXT 不匹配或检测失败均不回落 ${JSON.stringify(data)}`, async () => {
    const { api, calls } = loadApi(() => data);
    const result = await api.verifyDnsRow(record);
    assert.equal(result.checked, false);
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
    false
  );
});

test("简易申请页文件 DCV 缺少结果直接报错，不回落", async () => {
  const { api, calls } = loadApi(() => ({ code: 0, msg: "域名不合法" }));
  await assert.rejects(
    api.verifyDCV({ domain: "example.com", method: "http" }),
    /域名不合法/
  );
  assert.equal(calls.length, 1);
});
