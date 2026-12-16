import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import {
  cachedDcvDnsQuery,
  dcvDnsRecord,
  formatDnsRecords,
  orderDcvRows,
  orderDnsRecords,
  verifyOrderDnsRow,
  queryDnsWithFallback,
  verifyDcvDelegation,
  verifyDnsRecord,
  verifyDcvWithFallback
} from "../src/utils/dcv.ts";

const item = {
  domain: "example.com",
  method: "cname",
  host: "_certum",
  value: "label.proxy.test"
};

test("外部明确不匹配直接采用，不请求本站", async () => {
  const calls: string[] = [];
  const results = await verifyDcvWithFallback(
    ["https://dns.test"],
    [item],
    async url => {
      calls.push(url);
      return {
        errors: [{ domain: item.domain, matched: "false", value: "other.test" }]
      };
    }
  );
  assert.deepEqual(calls, ["https://dns.test/api/dcv/verify"]);
  assert.equal(results[item.domain].matched, "false");
});

test("请求失败继续轮询，全部失败才逐条本地回落", async () => {
  const calls: string[] = [];
  const results = await verifyDcvWithFallback(
    ["https://one.test", "https://two.test"],
    [item],
    async (url, items) => {
      calls.push(url);
      if (url.startsWith("https:")) throw new Error("timeout");
      assert.equal(items.length, 1);
      return { data: { results: { [item.domain]: { matched: "true" } } } };
    }
  );
  assert.deepEqual(calls, [
    "https://one.test/api/dcv/verify",
    "https://two.test/api/dcv/verify",
    "/api/dcv/verify"
  ]);
  assert.equal(results[item.domain].matched, "true");
});

test("响应缺少部分域名结果时直接报告缺失，不额外回落", async () => {
  const second = { ...item, domain: "second.test" };
  const third = { ...item, domain: "third.test" };
  const calls: string[][] = [];
  await verifyDcvWithFallback(
    ["https://dns.test"],
    [item, second, third],
    async (url, items) => {
      calls.push(items.map(item => item.domain));
      return { data: { results: { [items[0].domain]: { matched: "true" } } } };
    }
  );
  assert.deepEqual(calls, [[item.domain, second.domain, third.domain]]);
});

test("没有配置时直接本地检测；失败必须覆盖旧成功状态", async () => {
  const results = await verifyDcvWithFallback(
    [],
    [{ ...item, checked: true }],
    async url => {
      assert.equal(url, "/api/dcv/verify");
      throw new Error("unavailable");
    }
  );
  assert.equal(results[item.domain].matched, "unknown");
  assert.equal(results[item.domain].error, "检测服务不可用");
});

for (const [name, response] of [
  ["业务失败", { code: 0, msg: "查询失败" }],
  ["缺少结果", { code: 1, data: {} }],
  ["无法判定", { data: { results: { [item.domain]: { matched: "unknown" } } } }]
] as const) {
  test(`DCV ${name}不切换节点或回落`, async () => {
    const calls: string[] = [];
    const results = await verifyDcvWithFallback(
      ["https://one.test", "https://two.test"],
      [item],
      async url => {
        calls.push(url);
        return response;
      }
    );
    assert.deepEqual(calls, ["https://one.test/api/dcv/verify"]);
    assert.equal(results[item.domain].matched, "unknown");
    assert.ok(results[item.domain].error);
  });
}

for (const [name, response] of [
  ["业务错误", { code: 0, msg: "查询失败" }],
  ["缺少记录结构", { code: 1, data: {} }],
  ["无记录", { code: 1, data: { records: [] } }],
  [
    "不匹配记录",
    { code: 1, data: { records: [{ type: "TXT", value: "other" }] } }
  ]
]) {
  test(`DNS ${name}不切换节点或回落`, async () => {
    const calls: string[] = [];
    const result = await queryDnsWithFallback(
      ["https://one.test", "https://two.test"],
      { domain: item.domain, type: "TXT" },
      async url => {
        calls.push(url);
        return response as any;
      }
    );
    assert.deepEqual(calls, ["https://one.test/api/dns/query"]);
    assert.deepEqual(result, response);
  });
}

test("DNS 只有外部请求均失败才回落本站", async () => {
  const calls: string[] = [];
  await queryDnsWithFallback(
    ["https://one.test", "https://two.test"],
    { domain: item.domain, type: "TXT" },
    async url => {
      calls.push(url);
      if (url.startsWith("https:")) throw new Error("network error");
      return { code: 1, data: { records: [] } };
    }
  );
  assert.deepEqual(calls, [
    "https://one.test/api/dns/query",
    "https://two.test/api/dns/query",
    "/api/dns/query"
  ]);
});

test("Certum DNS 记录按逐域 owner、类型和值生成查询和复制数据", () => {
  const root = () => "example.co.uk";
  const template = { host: "_certum", value: "Old" };
  const domain = "*.api.example.co.uk";
  assert.deepEqual(
    dcvDnsRecord(
      { domain, host: "_certum.api", method: "txt", value: "New" },
      template,
      root,
      "certum"
    ),
    {
      owner: "_certum.api.example.co.uk",
      zone: "example.co.uk",
      host: "_certum.api",
      type: "TXT",
      value: "New"
    }
  );
  assert.deepEqual(
    dcvDnsRecord(
      {
        domain,
        host: "_CERTUM.example.co.uk.",
        method: "cname",
        value: "Token.certum.pl"
      },
      template,
      root,
      "certum"
    ),
    {
      owner: "_certum.api.example.co.uk",
      zone: "example.co.uk",
      host: "_certum.api",
      type: "CNAME",
      value: "Token.certum.pl"
    }
  );
  assert.equal(
    dcvDnsRecord(
      { domain, host: "_certum", method: "txt", value: "" },
      template,
      root,
      "certum"
    )?.value,
    ""
  );
  assert.equal(
    dcvDnsRecord({ domain, method: "txt" }, undefined, root, "certum")?.owner,
    "_certum.api.example.co.uk"
  );
});

test("同一委托的不同 TXT 值分别匹配，CNAME 目标上的 TXT 不算同名冲突", async () => {
  const owner = "_certum.api.example.com";
  const target = "label.proxy.test";
  const calls: string[] = [];
  const query = cachedDcvDnsQuery([], async (endpoint, { domain, type }) => {
    assert.equal(endpoint, "/api/dns/query");
    calls.push(`${domain}/${type}`);
    return {
      code: 1,
      data: {
        records:
          type === "CNAME"
            ? [{ name: owner, type, value: "Label.PROXY.test." }]
            : [{ name: target, type, value: '"TokenA"' }]
      }
    };
  });

  const first = await verifyDcvDelegation(query, owner, target, "TokenA");
  const second = await verifyDcvDelegation(query, owner, target, "tokena");
  assert.equal(first.checked, true);
  assert.equal(first.delegation_txt_conflict, "");
  assert.equal(second.delegation_cname_checked, true);
  assert.equal(second.delegation_txt_checked, false);
  assert.equal(second.checked, false);
  assert.deepEqual(calls, [`${owner}/CNAME`, `${target}/TXT`, `${owner}/TXT`]);
  assert.equal(
    (await verifyDnsRecord(query, owner, "TXT", "")).checked,
    undefined
  );
});

test("Certum 只查当前子域的 CNAME，共享目标有 TXT 也不会替代 CNAME", async () => {
  const target = "label.proxy.test";
  const query = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
    assert.notEqual(domain, "_certum.example.com");
    const records =
      domain === target && type === "TXT"
        ? [{ name: target, type, value: "ShopToken" }]
        : [];
    return { code: 1, data: { records } };
  });
  const record = dcvDnsRecord(
    { domain: "shop.example.com", host: "_certum.example.com", method: "txt" },
    undefined,
    () => "example.com",
    "certum"
  );
  assert.equal(record?.owner, "_certum.shop.example.com");
  const result = await verifyDcvDelegation(
    query,
    record!.owner,
    target,
    "ShopToken"
  );
  assert.equal(result.delegation_txt_checked, true);
  assert.equal(result.delegation_cname_checked, false);
  assert.equal(result.checked, false);
});

const root = () => "example.com";
const apex = "example.com";
const www = "www.example.com";
const product = (ca: string, total_max: number) => ({ ca, total_max });

test("浏览器编码星号时，通配域名仍能生成 TXT 记录", t => {
  const getHostname = Object.getOwnPropertyDescriptor(
    URL.prototype,
    "hostname"
  )!.get!;
  t.mock.method(
    URL.prototype,
    "hostname",
    function (this: URL) {
      return getHostname.call(this).replace(/^\*\./, "%2A.");
    },
    { getter: true }
  );

  for (const [domain, base] of [
    ["*.example.com", "example.com"],
    ["*.证书.example.com", "xn--1jqs90m.example.com"]
  ]) {
    const dns = { host: "_certum", value: "MiXeD" };
    const cert = {
      alternative_names: domain,
      dcv: { method: "txt", dns },
      validation: [{ domain, method: "txt", ...dns }]
    };
    const rows = orderDcvRows(cert, product("certum", 1), name =>
      name === base ? apex : null
    );
    assert.equal(rows[0].domain, domain);
    assert.deepEqual(
      orderDnsRecords(rows).map(record => [
        record.owner,
        record.type,
        record.value
      ]),
      [[`_certum.${base}`, "TXT", "MiXeD"]]
    );
  }
});

const binding = (domain: string, id: number) => ({
  domain,
  method: "txt",
  value: `Token${id}`,
  delegation_id: id,
  delegation_zone: domain.replace(/^\*\./, ""),
  delegation_target: `id${id}.proxy.test`
});
const delegation = (
  names: string,
  validation: ReturnType<typeof binding>[]
) => ({
  alternative_names: names,
  dcv: {
    method: "txt",
    ca: "certum",
    is_delegate: true,
    dns: { value: "Legacy" }
  },
  validation
});

test("单域产品查询根域，多域产品即使只有一条 SAN 也精确查询", () => {
  for (const host of [
    "_token",
    "_token.www",
    "_TOKEN.WWW.EXAMPLE.COM.",
    "_token.example.com"
  ]) {
    const cert = {
      alternative_names: www,
      dcv: { method: "cname", dns: { host } },
      validation: [{ domain: www, value: "target.test", method: "cname", host }]
    };
    for (const total of [1, 5]) {
      const rows = orderDcvRows(cert, product("digicert", total), root);
      assert.equal(
        rows[0].record?.owner,
        total === 1 ? "_token.example.com" : "_token.www.example.com"
      );
      assert.equal(rows[0].record?.host, total === 1 ? "_token" : "_token.www");
    }
  }
  for (const total of [1, 4]) {
    const record = dcvDnsRecord(
      { domain: www, method: "txt", host: "@", value: "Txt" },
      {},
      root,
      "digicert",
      total === 1
    );
    assert.equal(record?.owner, total === 1 ? apex : www);
  }
});

test("Certum 单域 www 的 TXT 查询根域，普通 CNAME 保留 www", async () => {
  const cert = {
    alternative_names: www,
    dcv: { method: "txt" },
    validation: [{ domain: www, method: "txt", value: "Token" }]
  };
  const [row] = orderDcvRows(cert, product("certum", 1), root);
  assert.equal(row.record?.owner, "_certum.example.com");
  for (const name of ["id1.proxy.test", undefined, "_certum.example.com"]) {
    const query = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
      assert.equal(domain, row.record?.owner);
      return { code: 1, data: { records: [{ name, type, value: "Token" }] } };
    });
    assert.equal((await verifyOrderDnsRow(query, row)).checked, true);
  }
  for (const domain of ["api.example.com", "*.www.example.com"]) {
    const rows = orderDcvRows(
      { ...cert, alternative_names: domain, validation: [] },
      product("certum", 1),
      root
    );
    assert.equal(
      rows[0].record?.owner,
      `_certum.${domain.replace(/^\*\./, "")}`
    );
  }
  for (const total of [1, 5]) {
    const cname = {
      ...cert,
      dcv: { method: "cname" },
      validation: [{ domain: www, method: "cname", value: "target.test" }]
    };
    assert.equal(
      orderDcvRows(cname, product("certum", total), root)[0].record?.owner,
      "_certum.www.example.com"
    );
  }
});

test("Certum 单域根域和 www 分别检测绑定、目标与各自 token", async () => {
  const cert = delegation(www, [binding(www, 2), binding(apex, 1)]);
  const rows = orderDcvRows(cert, product("other", 1), root);
  assert.equal(rows.length, 2);
  const records = orderDnsRecords(rows);
  assert.deepEqual(
    records.map(r => r.owner),
    ["_certum.www.example.com", "_certum.example.com"]
  );
  const text = formatDnsRecords(records);
  assert.match(
    text,
    /主机记录：_certum.www\n解析类型：CNAME\n记录值：id2.proxy.test/
  );
  assert.match(
    text,
    /主机记录：_certum\n解析类型：CNAME\n记录值：id1.proxy.test/
  );
  const called = new Set();
  const query = cachedDcvDnsQuery([], async (_url, { type, domain }) => {
    called.add(`${domain}/${type}`);
    const cname = records.find(r => r.owner === domain);
    const value =
      type === "CNAME"
        ? cname?.value
        : domain === "id2.proxy.test"
          ? "Wrong"
          : domain === "id1.proxy.test"
            ? "Token1"
            : "";
    return {
      code: 1,
      data: { records: value ? [{ name: domain, type, value }] : [] }
    };
  });
  const checked = await Promise.all(
    rows.map(row => verifyOrderDnsRow(query, row))
  );
  assert.deepEqual(
    checked.map(r => r.checked),
    [false, true]
  );
  assert.equal(called.size, 6);
});

test("Certum 缺少 www 独立绑定、token 或历史共用根域时保留未就绪", async () => {
  for (const validation of [
    [binding(apex, 1)],
    [binding(apex, 1), { ...binding(www, 1), delegation_zone: apex }],
    [binding(apex, 1), { ...binding(www, 2), value: "" }]
  ]) {
    const rows = orderDcvRows(
      delegation(`${apex},${www}`, validation),
      product("certum", 1),
      root
    );
    const wwwRow = rows.find(r => r.domain === www)!;
    assert.ok(wwwRow);
    const query = cachedDcvDnsQuery([], async (_url, { domain, type }) => ({
      code: 1,
      data: {
        records:
          type === "CNAME"
            ? [{ type, name: domain, value: "id2.proxy.test" }]
            : []
      }
    }));
    assert.notEqual((await verifyOrderDnsRow(query, wwwRow)).checked, true);
  }
});

test("Certum 单域裸域、通配符和普通子域不额外生成 www", () => {
  for (const name of [
    apex,
    "*.example.com",
    "*.www.example.com",
    "shop.example.com"
  ]) {
    const cert = delegation(name, [binding(name, 1), binding(www, 2)]);
    if (name === "*.www.example.com") cert.validation.pop();
    assert.deepEqual(
      orderDnsRecords(orderDcvRows(cert, product("certum", 1), root)).map(
        r => r.owner
      ),
      [`_certum.${name.replace(/^\*\./, "")}`]
    );
    assert.equal(orderDcvRows(cert, product("certum", 1), root).length, 1);
  }
});

test("多域逐 SAN 保留各自的主机和值，缺 SAN 不会借用模板检测", async () => {
  for (const ca of ["digicert", "certum"]) {
    const cert = {
      alternative_names: `${apex},${www},*.api.example.com`,
      dcv: { method: "txt", dns: { host: "_dnsauth", value: "WrongFallback" } },
      validation: [
        { domain: apex, method: "txt", value: "First" },
        { domain: www, method: "txt", value: "Second" }
      ]
    };
    const rows = orderDcvRows(cert, product(ca, 5), root);
    assert.equal(rows.length, 3);
    const prefix = ca === "certum" ? "_certum" : "_dnsauth";
    assert.deepEqual(
      orderDnsRecords(rows).map(r => [r.owner, r.value]),
      [
        [`${prefix}.${apex}`, "First"],
        [`${prefix}.${www}`, "Second"]
      ]
    );
    const missing = rows[2];
    assert.equal(missing.record?.owner, `${prefix}.api.example.com`);
    assert.equal(
      (
        await verifyOrderDnsRow(
          cachedDcvDnsQuery([], async () => assert.fail("缺少 token 不应查询")),
          missing
        )
      ).checked,
      undefined
    );
    const delegated = {
      ...delegation(`${apex},${www}`, [binding(apex, 1), binding(www, 2)]),
      dcv: { method: "txt", ca, is_delegate: true }
    };
    assert.deepEqual(
      orderDnsRecords(orderDcvRows(delegated, product(ca, 5), root)).map(
        r => r.owner
      ),
      [`${prefix}.${apex}`, `${prefix}.${www}`]
    );
  }
});

test("非 Certum 单域仅直属 www 回落根域，普通子域与子域通配符按精确主机绑定", () => {
  const wwwCert = {
    ...delegation(www, [{ ...binding(www, 1), delegation_zone: apex }]),
    dcv: { method: "txt", ca: "sectigo", is_delegate: true }
  };
  const [wwwRecord] = orderDnsRecords(
    orderDcvRows(wwwCert, product("sectigo", 1), root)
  );
  assert.equal(wwwRecord.owner, "_pki-validation.example.com");
  assert.equal(wwwRecord.host, "_pki-validation");

  const subCert = {
    ...delegation("shop.example.com", [binding("shop.example.com", 2)]),
    dcv: { method: "txt", ca: "sectigo", is_delegate: true }
  };
  const [subRecord] = orderDnsRecords(
    orderDcvRows(subCert, product("sectigo", 1), root)
  );
  assert.equal(subRecord.owner, "_pki-validation.shop.example.com");
  assert.equal(subRecord.host, "_pki-validation.shop");

  // 根域委托快照不能替代普通子域绑定
  const staleRootCert = {
    ...delegation("shop.example.com", [
      { ...binding("shop.example.com", 1), delegation_zone: apex }
    ]),
    dcv: { method: "txt", ca: "sectigo", is_delegate: true }
  };
  assert.deepEqual(
    orderDnsRecords(orderDcvRows(staleRootCert, product("sectigo", 1), root)),
    []
  );

  // *.www.example.com 属于子域通配符，不回落根域
  const wildWwwCert = {
    ...delegation("*.www.example.com", [binding("*.www.example.com", 3)]),
    dcv: { method: "txt", ca: "sectigo", is_delegate: true }
  };
  const [wildWwwRecord] = orderDnsRecords(
    orderDcvRows(wildWwwCert, product("sectigo", 1), root)
  );
  assert.equal(wildWwwRecord.owner, "_pki-validation.www.example.com");
  assert.equal(wildWwwRecord.host, "_pki-validation.www");

  // 直接 TXT / CNAME 同样仅直属 www 回落根域
  const directSub = {
    alternative_names: "shop.example.com",
    dcv: { method: "txt", dns: { host: "_pki-validation", value: "Tok" } },
    validation: [{ domain: "shop.example.com", method: "txt", value: "Tok" }]
  };
  assert.equal(
    orderDcvRows(directSub, product("sectigo", 1), root)[0].record?.owner,
    "_pki-validation.shop.example.com"
  );
  assert.equal(
    orderDcvRows(directSub, product("sectigo", 1), root)[0].record?.host,
    "_pki-validation.shop"
  );
});

test("多域通配符与根域共享 owner 时仍要求两条 SAN 快照和各自 token", () => {
  const wildcard = "*.example.com";
  const cert = delegation(`${wildcard},${apex}`, [binding(apex, 1)]);
  for (const delegated of [false, true]) {
    const rows = orderDcvRows(
      { ...cert, dcv: { ...cert.dcv, is_delegate: delegated } },
      product("certum", 5),
      root
    );
    const missing = rows.find(row => row.domain === wildcard)!;
    assert.ok(missing);
    assert.equal(missing.value, "");
    assert.equal(rows.find(row => row.domain === apex)?.value, "Token1");
    const full = orderDcvRows(
      {
        ...cert,
        dcv: { ...cert.dcv, is_delegate: delegated },
        validation: [
          binding(apex, 1),
          { ...binding(wildcard, 1), value: "WildcardToken" }
        ]
      },
      product("certum", 5),
      root
    );
    assert.deepEqual(
      full.map(row => row.value),
      ["Token1", "WildcardToken"]
    );
    assert.equal(orderDnsRecords(full).length, delegated ? 1 : 2);
  }
});

test("TXT 匹配保留值的大小写和空白", async () => {
  const query = cachedDcvDnsQuery([], async (_url, { domain, type }) => ({
    code: 1,
    data: { records: [{ name: domain, type, value: " Token " }] }
  }));
  const verify = (value: string) =>
    verifyDnsRecord(query, apex, "TXT", value, true);
  assert.equal((await verify("Token")).checked, false);
  assert.equal((await verify(" token ")).checked, false);
  assert.equal((await verify(" Token ")).checked, true);
});

test("单域非委托尚无快照时只显示和检测唯一主机的订单级挑战", async () => {
  const cert = {
    alternative_names: `${apex},${www}`,
    dcv: { method: "txt", dns: { host: "_dnsauth", value: "Initial" } }
  };
  const [row] = orderDcvRows(cert, product("digicert", 1), root);
  assert.deepEqual(
    orderDnsRecords([row]).map(r => [r.owner, r.value]),
    [["_dnsauth.example.com", "Initial"]]
  );
  const query = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
    assert.equal(domain, "_dnsauth.example.com");
    return {
      code: 1,
      data: { records: [{ name: domain, type, value: "Initial" }] }
    };
  });
  assert.equal((await verifyOrderDnsRow(query, row)).checked, true);
  for (const rows of [
    orderDcvRows(
      { ...cert, alternative_names: www },
      product("digicert", 3),
      root
    ),
    orderDcvRows(
      { ...cert, dcv: { ...cert.dcv, method: "cname" } },
      product("certum", 1),
      root
    ),
    orderDcvRows(
      { ...cert, dcv: { ...cert.dcv, is_delegate: true } },
      product("digicert", 1),
      root
    ),
    orderDcvRows(
      { ...cert, validation: [{ domain: apex, method: "txt", value: "" }] },
      product("digicert", 1),
      root
    ),
    orderDcvRows(
      {
        ...cert,
        alternative_names: www,
        validation: [{ domain: "other.test", method: "txt", value: "Other" }]
      },
      product("certum", 1),
      name => name.split(".").slice(-2).join(".")
    )
  ]) {
    assert.ok(rows.every(r => !r.value));
    assert.equal(orderDnsRecords(rows).length, 0);
  }
  const wildcard = orderDcvRows(
    {
      ...cert,
      alternative_names: `*.example.com,${apex}`,
      dcv: { ...cert.dcv, method: "cname" }
    },
    product("certum", 1),
    root
  );
  assert.deepEqual(
    orderDnsRecords(wildcard).map(r => [r.owner, r.value]),
    [["_certum.example.com", "Initial"]]
  );
});

test("本地 DNS 与委托检测使用独立 check_error，合并时不覆写上游 CA 的 item.error", async () => {
  const caError = { type: "caa", detail: "CA 校验失败" };
  const failingQuery = cachedDcvDnsQuery([], async () => ({
    code: 0,
    msg: "查询失败"
  }));
  const emptyQuery = cachedDcvDnsQuery([], async () => ({
    code: 1,
    data: { records: [] }
  }));

  for (const query of [failingQuery, emptyQuery]) {
    const delegationResult = await verifyDcvDelegation(
      query,
      "_certum.example.com",
      "id1.proxy.test",
      "Token"
    );
    assert.equal("error" in delegationResult, false);
    assert.ok("check_error" in delegationResult);
    assert.ok(delegationResult.delegation_cname_error);
    assert.ok(delegationResult.delegation_txt_error);

    const [dnsRow] = orderDcvRows(
      {
        alternative_names: apex,
        dcv: { method: "txt" },
        validation: [
          {
            domain: apex,
            method: "txt",
            value: "Token",
            verified: 2,
            error: caError
          }
        ]
      },
      product("certum", 1),
      root
    );
    const dnsCheck = await verifyOrderDnsRow(query, dnsRow);
    assert.equal("error" in dnsCheck, false);
    assert.ok(dnsCheck.check_error);
    const mergedDns = { ...dnsRow, ...dnsCheck };
    assert.deepEqual(mergedDns.error, caError);

    const [delegatedRow] = orderDcvRows(
      delegation(apex, [
        { ...binding(apex, 1), verified: 2, error: caError } as any
      ]),
      product("certum", 1),
      root
    );
    const delegatedCheck = await verifyOrderDnsRow(query, delegatedRow);
    assert.equal("error" in delegatedCheck, false);
    const mergedDelegated = { ...delegatedRow, ...delegatedCheck };
    assert.deepEqual(mergedDelegated.error, caError);
  }

  const [unreadyDelegated] = orderDcvRows(
    delegation(apex, []),
    product("certum", 1),
    root
  );
  const unreadyResult = await verifyOrderDnsRow(emptyQuery, unreadyDelegated);
  assert.equal(unreadyResult.checked, undefined);
  assert.equal("error" in unreadyResult, false);
  assert.ok(unreadyResult.check_error);
});

test("admin/user 订单验证弹窗保留本地错误提示，且绝不覆写 CA 的 item.error", () => {
  for (const app of ["admin", "user"]) {
    const content = readFileSync(
      new URL(
        `../../${app}/src/views/order/detail/components/ssl/validation.vue`,
        import.meta.url
      ),
      "utf8"
    );
    // 保留右侧上游 CA 错误提示与弹窗本地错误/解析提示
    assert.match(content, /v-if="item\.verified == 2 && item\.error"/);
    assert.match(content, /v-if="currentCheckItem\.check_notice"/);
    assert.match(content, /v-if="currentCheckItem\.check_error"/);
    assert.match(content, /v-if="currentCheckItem\.delegation_cname_error"/);
    assert.match(content, /v-if="currentCheckItem\.delegation_txt_error"/);
    // 本地检测逻辑绝不读写 item.error / currentCheckItem.error / newItem.error
    for (const forbidden of [
      "currentCheckItem.error",
      "newItem.error",
      "newItem.errors"
    ]) {
      assert.equal(
        content.includes(forbidden),
        false,
        `${app} validation.vue 不应包含 ${forbidden}`
      );
    }
    assert.doesNotMatch(content, /\berror:\s*checkResult\.error/);
  }
});

test("委托验证收到外部无记录响应时判定为未检测到而非未能确认，且兼容多种空记录响应格式", async () => {
  const owner = "_pki-validation.mengpengkeji.com";
  const target = "8401ac42a40619aec91d2bb340f5d161.autohttps.net";
  const token = "zV3Z2P3gT2ZKOYUWCctORw==";
  for (const emptyPayload of [
    {
      code: 0,
      msg: "未找到 DNS 记录",
      errors: [{ domain: owner, type: "CNAME" }]
    },
    { code: 0, msg: "No DNS records found" },
    { code: 0, error_code: "NXDOMAIN", msg: "Domain record missing" },
    { code: 0, msg: "查询完成", data: { records: [] } }
  ]) {
    const query = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
      if (domain === target && type === "TXT") {
        return {
          code: 1,
          data: { records: [{ name: target, type: "TXT", value: token }] }
        };
      }
      return emptyPayload;
    });

    const result = await verifyDcvDelegation(query, owner, target, token);
    assert.equal(result.checked, false);
    assert.equal(result.delegation_cname_checked, false);
    assert.equal(result.delegation_cname_detected, "");
    assert.equal(result.delegation_cname_error, "未检测到");
    assert.equal(result.delegation_txt_checked, true);
    assert.equal(result.delegation_txt_detected, token);
    assert.equal(result.delegation_txt_conflict, "");
    assert.equal(result.check_error, "未检测到");
    assert.equal(result.check_notice, "");
  }

  for (const nonEmptyError of [
    { code: 0, msg: "无权限查询 DNS 记录" },
    { code: 0, msg: "暂无节点可查询 DNS" }
  ]) {
    const query = cachedDcvDnsQuery([], async () => nonEmptyError);
    const result = await verifyDcvDelegation(query, owner, target, token);
    assert.equal(result.checked, undefined);
    assert.equal(result.delegation_cname_checked, undefined);
    assert.equal(result.check_error, nonEmptyError.msg);
  }
});

test("委托验证支持追踪多跳 CNAME 链，识别指向错误与循环指向，并在目标 TXT 查询异常时复用链上结果", async () => {
  const owner = "_pki-validation.example.com";
  const mid = "mid.example.com";
  const target = "label.autohttps.net";
  const token = "ChainToken";

  // 1. 逐跳 CNAME 链命中目标
  const multiHopQuery = cachedDcvDnsQuery(
    [],
    async (_url, { domain, type }) => {
      if (type === "CNAME" && domain === owner) {
        return {
          code: 1,
          data: { records: [{ name: owner, type: "CNAME", value: mid }] }
        };
      }
      if (type === "CNAME" && domain === mid) {
        return {
          code: 1,
          data: { records: [{ name: mid, type: "CNAME", value: target }] }
        };
      }
      if (type === "TXT" && domain === target) {
        return {
          code: 1,
          data: { records: [{ name: target, type: "TXT", value: token }] }
        };
      }
      if (type === "TXT" && domain === owner) {
        return {
          code: 1,
          data: {
            records: [
              { name: owner, type: "CNAME", value: mid },
              { name: mid, type: "CNAME", value: target },
              { name: target, type: "TXT", value: token }
            ]
          }
        };
      }
      return { code: 1, data: { records: [] } };
    }
  );
  const ok = await verifyDcvDelegation(multiHopQuery, owner, target, token);
  assert.equal(ok.checked, true);
  assert.equal(ok.delegation_cname_checked, true);
  assert.equal(ok.delegation_cname_detected, `${mid} → ${target}`);
  assert.equal(ok.delegation_txt_checked, true);
  assert.equal(ok.check_error, "");
  assert.equal(
    ok.check_notice,
    `检测到当前通过多跳 CNAME 链（${owner} → ${mid} → ${target}）指向委托目标`
  );

  // 2. CNAME 链已命中但目标直查失败时，复用 owner TXT 链上的目标 TXT
  const fallbackTxtQuery = cachedDcvDnsQuery(
    [],
    async (_url, { domain, type }) => {
      if (type === "CNAME" && domain === owner) {
        return {
          code: 1,
          data: {
            records: [
              { name: owner, type: "CNAME", value: mid },
              { name: mid, type: "CNAME", value: target }
            ]
          }
        };
      }
      if (type === "TXT" && domain === target) {
        return { code: 0, msg: "查询超时" };
      }
      if (type === "TXT" && domain === owner) {
        return {
          code: 1,
          data: { records: [{ name: target, type: "TXT", value: token }] }
        };
      }
      return { code: 1, data: { records: [] } };
    }
  );
  const recovered = await verifyDcvDelegation(
    fallbackTxtQuery,
    owner,
    target,
    token
  );
  assert.equal(recovered.checked, true);
  assert.equal(recovered.delegation_txt_checked, true);
  assert.equal(recovered.check_error, "");

  // 3. CNAME 链指向错误目标
  const wrongQuery = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
    if (type === "CNAME" && domain === owner) {
      return {
        code: 1,
        data: {
          records: [{ name: owner, type: "CNAME", value: "wrong.example.com" }]
        }
      };
    }
    if (type === "TXT" && domain === target) {
      return {
        code: 1,
        data: { records: [{ name: target, type: "TXT", value: token }] }
      };
    }
    return { code: 0, msg: "未找到 DNS 记录" };
  });
  const wrong = await verifyDcvDelegation(wrongQuery, owner, target, token);
  assert.equal(wrong.checked, false);
  assert.equal(wrong.delegation_cname_checked, false);
  assert.equal(wrong.delegation_cname_detected, "wrong.example.com");
  assert.equal(wrong.delegation_cname_error, "CNAME 委托指向不匹配");
  assert.equal(wrong.check_error, "CNAME 委托指向不匹配");

  // 4. 循环指向不死循环并报错
  const loopQuery = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
    if (type === "CNAME" && domain === owner) {
      return {
        code: 1,
        data: { records: [{ name: owner, type: "CNAME", value: mid }] }
      };
    }
    if (type === "CNAME" && domain === mid) {
      return {
        code: 1,
        data: { records: [{ name: mid, type: "CNAME", value: owner }] }
      };
    }
    return { code: 1, data: { records: [] } };
  });
  const looped = await verifyDcvDelegation(loopQuery, owner, target, token);
  assert.equal(looped.checked, false);
  assert.equal(looped.delegation_cname_checked, false);
  assert.match(looped.delegation_cname_error, /循环/);
});

test("普通 TXT 验证直接查 TXT，经由 CNAME 链解析时无论通过或失败均给出提示", async () => {
  const [row] = orderDcvRows(
    {
      alternative_names: apex,
      dcv: {
        method: "txt",
        dns: { host: "_pki-validation", value: "ExpectedToken" }
      },
      validation: [
        {
          domain: apex,
          method: "txt",
          host: "_pki-validation",
          value: "ExpectedToken"
        }
      ]
    },
    product("sectigo", 1),
    root
  );
  const owner = row.record!.owner;

  // 1. 直接 TXT 匹配：无 CNAME 链提示
  const directQuery = cachedDcvDnsQuery([], async () => ({
    code: 1,
    data: { records: [{ name: owner, type: "TXT", value: "ExpectedToken" }] }
  }));
  const directRes = await verifyOrderDnsRow(directQuery, row);
  assert.equal(directRes.checked, true);
  assert.equal(directRes.check_error, "");
  assert.equal(directRes.check_notice, "");

  // 2. 通过 CNAME 链解析且 TXT 匹配：判定通过并给出 CNAME 链提示
  const chainedOkQuery = cachedDcvDnsQuery([], async () => ({
    code: 1,
    data: {
      records: [
        { name: owner, type: "CNAME", value: "target.autohttps.net" },
        { name: "target.autohttps.net", type: "TXT", value: "ExpectedToken" }
      ]
    }
  }));
  const chainedOk = await verifyOrderDnsRow(chainedOkQuery, row);
  assert.equal(chainedOk.checked, true);
  assert.equal(chainedOk.check_error, "");
  assert.match(chainedOk.check_notice, /CNAME 链/);
  assert.match(chainedOk.check_notice, /target\.autohttps\.net/);

  // 3. 通过 CNAME 链解析但 TXT 不匹配：判定失败并提示存在 CNAME 链
  const chainedBadQuery = cachedDcvDnsQuery([], async () => ({
    code: 1,
    data: {
      records: [
        { name: owner, type: "CNAME", value: "target.autohttps.net" },
        { name: "target.autohttps.net", type: "TXT", value: "OtherToken" }
      ]
    }
  }));
  const chainedBad = await verifyOrderDnsRow(chainedBadQuery, row);
  assert.equal(chainedBad.checked, false);
  assert.match(chainedBad.check_error, /CNAME 链/);
  assert.match(chainedBad.check_notice, /CNAME 链/);

  // 4. TXT 返回「未找到 DNS 记录」但存在悬空 CNAME 链：补查 CNAME 后给出提示
  const danglingCnameQuery = cachedDcvDnsQuery([], async (_url, { type }) => {
    if (type === "TXT") {
      return {
        code: 0,
        msg: "未找到 DNS 记录",
        errors: [{ domain: owner, type }]
      };
    }
    return {
      code: 1,
      data: {
        records: [{ name: owner, type: "CNAME", value: "dangling.proxy.test" }]
      }
    };
  });
  const dangling = await verifyOrderDnsRow(danglingCnameQuery, row);
  assert.equal(dangling.checked, false);
  assert.match(dangling.check_error, /dangling\.proxy\.test/);
  assert.match(dangling.check_notice, /dangling\.proxy\.test/);

  // 5. 本地 PHP dns_get_record 风格（无 CNAME 跳，仅返回 name !== owner 的 TXT）也给出 CNAME 链提示
  const localChainedQuery = cachedDcvDnsQuery([], async () => ({
    code: 1,
    data: {
      records: [
        { name: "target.autohttps.net", type: "TXT", value: "ExpectedToken" }
      ]
    }
  }));
  const localChained = await verifyOrderDnsRow(localChainedQuery, row);
  assert.equal(localChained.checked, true);
  assert.equal(localChained.check_error, "");
  assert.match(localChained.check_notice, /target\.autohttps\.net/);

  // 6. 省略 record.name 的 CNAME 记录不会重复命中造成链路重复
  const namelessCnameQuery = cachedDcvDnsQuery([], async () => ({
    code: 1,
    data: {
      records: [
        { type: "CNAME", value: "target.autohttps.net" },
        { type: "TXT", value: "ExpectedToken" }
      ]
    }
  }));
  const namelessTxt = await verifyOrderDnsRow(namelessCnameQuery, row);
  assert.equal(namelessTxt.checked, true);
  assert.equal(
    namelessTxt.check_notice,
    `检测到当前通过 CNAME 链（${owner} → target.autohttps.net）解析获取 TXT 记录`
  );
});

test("委托验证覆盖省略 name 的多跳 CNAME、跳数上限、中途失败、目标 TXT 无记录与非直接兜底隔离", async () => {
  const owner = "_pki-validation.example.com";
  const target = "label.autohttps.net";
  const token = "ChainToken";

  // 1. 省略 record.name 的多跳 CNAME 不会误报循环指向
  const namelessMultiHop = cachedDcvDnsQuery(
    [],
    async (_url, { domain, type }) => {
      if (type === "CNAME" && domain === owner) {
        return {
          code: 1,
          data: { records: [{ type: "CNAME", value: "mid.example.com" }] }
        };
      }
      if (type === "CNAME" && domain === "mid.example.com") {
        return {
          code: 1,
          data: { records: [{ type: "CNAME", value: target }] }
        };
      }
      if (type === "TXT" && domain === target) {
        return {
          code: 1,
          data: { records: [{ name: target, type: "TXT", value: token }] }
        };
      }
      return { code: 0, msg: "未找到 DNS 记录" };
    }
  );
  const namelessRes = await verifyDcvDelegation(
    namelessMultiHop,
    owner,
    target,
    token
  );
  assert.equal(namelessRes.checked, true);
  assert.equal(
    namelessRes.delegation_cname_detected,
    `mid.example.com → ${target}`
  );

  // 2. 混合响应不突破 MAX_CNAME_HOPS (8) 上限
  const tooLongQuery = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
    if (type === "CNAME") {
      if (domain === owner) {
        return {
          code: 1,
          data: { records: [{ name: owner, type: "CNAME", value: "h1.test" }] }
        };
      }
      if (domain === "h7.test") {
        return {
          code: 1,
          data: {
            records: [
              { name: "h7.test", type: "CNAME", value: "h8.test" },
              { name: "h8.test", type: "CNAME", value: target }
            ]
          }
        };
      }
      const match = /^h(\d+)\.test$/.exec(domain);
      if (match) {
        const next = Number(match[1]) + 1;
        return {
          code: 1,
          data: {
            records: [{ name: domain, type: "CNAME", value: `h${next}.test` }]
          }
        };
      }
    }
    return { code: 1, data: { records: [] } };
  });
  const tooLong = await verifyDcvDelegation(tooLongQuery, owner, target, token);
  assert.equal(tooLong.checked, false);
  assert.equal(tooLong.delegation_cname_checked, false);
  assert.match(tooLong.delegation_cname_error, /过长/);

  // 3. 多跳 CNAME 中途查询失败保留已追踪链路且状态为 undefined
  const midFailQuery = cachedDcvDnsQuery([], async (_url, { domain, type }) => {
    if (type === "CNAME" && domain === owner) {
      return {
        code: 1,
        data: {
          records: [{ name: owner, type: "CNAME", value: "mid.example.com" }]
        }
      };
    }
    if (type === "CNAME" && domain === "mid.example.com") {
      return { code: 0, msg: "上游 DNS 超时" };
    }
    if (type === "TXT" && domain === target) {
      return {
        code: 1,
        data: { records: [{ name: target, type: "TXT", value: token }] }
      };
    }
    return { code: 0, msg: "未找到 DNS 记录" };
  });
  const midFail = await verifyDcvDelegation(midFailQuery, owner, target, token);
  assert.equal(midFail.checked, undefined);
  assert.equal(midFail.delegation_cname_checked, undefined);
  assert.equal(midFail.delegation_cname_detected, "mid.example.com");
  assert.equal(midFail.delegation_cname_error, "上游 DNS 超时");
  assert.equal(midFail.check_error, "上游 DNS 超时");

  // 4. 目标 TXT 权威无记录报「系统尚未写入」，ownerTxt 兜底只认 name === target
  const missingTargetTxt = cachedDcvDnsQuery(
    [],
    async (_url, { domain, type }) => {
      if (type === "CNAME" && domain === owner) {
        return {
          code: 1,
          data: { records: [{ name: owner, type: "CNAME", value: target }] }
        };
      }
      if (type === "TXT" && domain === target) {
        return { code: 0, msg: "未找到 DNS 记录" };
      }
      return { code: 0, msg: "未找到 DNS 记录" };
    }
  );
  const missingTxtRes = await verifyDcvDelegation(
    missingTargetTxt,
    owner,
    target,
    token
  );
  assert.equal(missingTxtRes.checked, false);
  assert.equal(missingTxtRes.delegation_txt_checked, false);
  assert.equal(missingTxtRes.delegation_txt_error, "系统尚未写入");
  assert.equal(missingTxtRes.check_error, "系统尚未写入");

  const nonDirectFallback = cachedDcvDnsQuery(
    [],
    async (_url, { domain, type }) => {
      if (type === "CNAME" && domain === owner) {
        return {
          code: 1,
          data: { records: [{ name: owner, type: "CNAME", value: target }] }
        };
      }
      if (type === "TXT" && domain === target) {
        return { code: 0, msg: "查询超时" };
      }
      if (type === "TXT" && domain === owner) {
        return {
          code: 1,
          data: {
            records: [
              { name: "other.proxy.test", type: "TXT", value: token },
              { type: "TXT", value: token }
            ]
          }
        };
      }
      return { code: 1, data: { records: [] } };
    }
  );
  const isolatedRes = await verifyDcvDelegation(
    nonDirectFallback,
    owner,
    target,
    token
  );
  assert.equal(isolatedRes.checked, undefined);
  assert.equal(isolatedRes.delegation_txt_checked, undefined);
  assert.equal(isolatedRes.delegation_txt_error, "查询超时");
  assert.equal(isolatedRes.check_error, "查询超时");
});
