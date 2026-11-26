export interface DcvResult {
  domain?: string;
  matched?: string;
  error?: string;
  [key: string]: any;
}

interface DcvResponse {
  msg?: string;
  data?: { results?: Record<string, DcvResult> };
  errors?: DcvResult[];
}

type DnsQueryRecord = { type: string; value: string; name?: string };

interface DnsResponse {
  code?: number;
  msg?: string;
  error_code?: string;
  data?: {
    records?: DnsQueryRecord[];
    nxdomain?: boolean;
    nodata?: boolean;
  };
  errors?: unknown[];
}

type DcvItem = { domain: string; [key: string]: any };
type DnsType = "TXT" | "CNAME";
type DnsPost = (
  endpoint: string,
  data: { domain: string; type: DnsType },
  timeout: number
) => Promise<DnsResponse>;
type DcvPost = (
  endpoint: string,
  items: DcvItem[],
  timeout: number
) => Promise<DcvResponse>;

function readDcvResults(response: DcvResponse, items: DcvItem[]) {
  const results: Record<string, DcvResult> = Object.create(null);
  const candidates = { ...response?.data?.results };
  if (Array.isArray(response?.errors)) {
    for (const error of response.errors) {
      if (error?.domain) candidates[error.domain] = error;
    }
  }
  for (const item of items) {
    const result = candidates[item.domain];
    const matched =
      result?.matched === "true" || result?.matched === "false"
        ? result.matched
        : "unknown";
    results[item.domain] = {
      ...result,
      matched,
      error:
        result?.error ||
        (matched === "unknown" ? response?.msg || "未获取到验证结果" : "")
    };
  }
  return results;
}

/** 只有请求失败才切换节点；业务失败、unknown 和缺少结果均直接展示，不再回落。 */
export async function verifyDcvWithFallback(
  hosts: string[],
  items: DcvItem[],
  post: DcvPost
): Promise<Record<string, DcvResult>> {
  if (!items.length) return {};
  for (const host of hosts) {
    let response: DcvResponse;
    try {
      response = await post(`${host}/api/dcv/verify`, items, 10000);
    } catch {
      continue;
    }
    return readDcvResults(response, items);
  }

  const results: Record<string, DcvResult> = Object.create(null);
  for (const item of items) {
    let response: DcvResponse;
    try {
      response = await post("/api/dcv/verify", [item], 15000);
    } catch {
      results[item.domain] = { matched: "unknown", error: "检测服务不可用" };
      continue;
    }
    Object.assign(results, readDcvResults(response, [item]));
  }
  return results;
}

/** 正常 HTTP 响应即终止，包含业务错误、空记录及缺少记录结构的响应。 */
export async function queryDnsWithFallback(
  hosts: string[],
  data: { domain: string; type: DnsType },
  post: DnsPost
): Promise<DnsResponse> {
  for (const host of [...hosts, ""]) {
    try {
      return await post(`${host}/api/dns/query`, data, 10000);
    } catch {
      // 仅请求失败才尝试下一节点。
    }
  }
  throw new Error("检测服务不可用");
}

export function normalizeDnsName(name: string): string {
  const normalized = name.trim().toLowerCase().replace(/\.$/, "");
  if (!normalized || /[/\\?#:@]/.test(normalized)) return normalized;
  // Chromium 会把 URL 主机名中的 * 编码成 %2A。
  const wildcard = normalized.startsWith("*.") ? "*." : "";
  try {
    return (
      wildcard + new URL(`http://${normalized.slice(wildcard.length)}`).hostname
    );
  } catch {
    return normalized;
  }
}

type RootDomain = (domain: string) => string | null;

/**
 * 单域名回落策略：
 * - 非 Certum 品牌（TXT/CNAME/委托）与 Certum 直接 TXT 的直属 www 回落根域；
 * - Certum 单域名委托的 www 不回落根域（需同时配置根域与 www 两条 CNAME）；
 * - 其余普通子域、通配符（去 *.）及多域名产品均按实际域名精确绑定。
 */
function validationZone(
  name: string,
  root: string,
  single: boolean,
  ca: string | undefined,
  method: string
) {
  return single &&
    name === `www.${root}` &&
    (ca?.toLowerCase() !== "certum" || method === "txt")
    ? root
    : name.replace(/^\*\./, "");
}

export type DnsRecord = {
  owner: string;
  zone: string;
  host: string;
  type: DnsType;
  value: string;
};

export function dcvDnsRecord(
  item: { domain: string; host?: string; method?: string; value?: string },
  template: { host?: string; value?: string } | undefined,
  getRootDomain: RootDomain,
  ca?: string,
  single = false
): DnsRecord | undefined {
  const method = item.method?.toLowerCase();
  if (method !== "txt" && method !== "cname") return;
  const name = normalizeDnsName(item.domain);
  const domain = name.replace(/^\*\./, "");
  const zone = normalizeDnsName(getRootDomain(domain) || "");
  if (
    !zone ||
    !domain ||
    /^\d+\.\d+\.\d+\.\d+$/.test(domain) ||
    domain.includes(":")
  )
    return;

  const certum = ca?.toLowerCase() === "certum";
  const required = validationZone(name, zone, single, ca, method);
  let owner = required;
  if (certum) {
    owner = `_certum.${required}`;
  } else {
    const host = item.host || template?.host || "";
    const name = normalizeDnsName(host);
    if (!name) return;
    if (name !== "@") {
      const absolute =
        host.trim().endsWith(".") || name === zone || name.endsWith(`.${zone}`)
          ? name
          : `${name}.${zone}`;
      // 历史快照的 host 可能是裸前缀、根域相对记录或 FQDN。
      let suffix = domain;
      while (absolute !== suffix && !absolute.endsWith(`.${suffix}`)) {
        if (suffix === zone || !suffix.includes(".")) return;
        suffix = suffix.slice(suffix.indexOf(".") + 1);
      }
      owner = absolute.slice(0, -suffix.length) + required;
    }
  }
  return {
    owner,
    zone,
    host: owner === zone ? "@" : owner.slice(0, -(zone.length + 1)),
    type: method === "txt" ? "TXT" : "CNAME",
    value: item.value ?? template?.value ?? ""
  };
}

type DcvCert = {
  common_name?: string;
  alternative_names?: string;
  validation?: DcvItem[] | null;
  dcv?: {
    method?: string;
    ca?: string;
    is_delegate?: boolean;
    dns?: { host?: string; value?: string };
  };
};

type DcvProduct = { ca?: string; total_max?: number | string };
export type OrderDcvRow = DcvItem & {
  record?: DnsRecord;
  delegated?: boolean;
};

/** 展示、复制和检测共用同一组预期记录，缺失的逐域快照保留为待就绪。 */
export function orderDcvRows(
  cert: DcvCert | undefined,
  product: DcvProduct | undefined,
  getRootDomain: RootDomain
): OrderDcvRow[] {
  const dcv = cert?.dcv;
  const snapshots = cert?.validation || [];
  const method = (dcv?.method || snapshots[0]?.method || "").toLowerCase();
  if (!dcv?.is_delegate && !["txt", "cname"].includes(method)) return snapshots;
  const ca = (dcv?.ca || product?.ca || "").toLowerCase();
  const single = Number(product?.total_max) === 1;
  const delegated = !!dcv?.is_delegate;
  const names = (cert?.alternative_names || cert?.common_name || "")
    .split(",")
    .map(name => name.trim())
    .filter(Boolean);
  if (!names.length)
    names.push(...snapshots.map(item => item.domain).filter(Boolean));

  const identity = (name: string) => {
    const domain = normalizeDnsName(name);
    if (!single) return domain;
    const ownerDomain = domain.replace(/^\*\./, "");
    const root = normalizeDnsName(getRootDomain(ownerDomain) || ownerDomain);
    return validationZone(
      domain,
      root,
      single,
      ca,
      delegated ? "delegation" : method
    );
  };
  const required = new Map(names.map(name => [identity(name), name]));
  if (delegated && single && ca === "certum") {
    for (const name of names) {
      const domain = normalizeDnsName(name);
      const root = normalizeDnsName(getRootDomain(domain) || "");
      if (root && domain === `www.${root}` && !required.has(root)) {
        required.set(root, root);
      }
    }
  }
  const items = snapshots.filter(
    item => item.domain && required.has(identity(item.domain))
  );
  const present = new Set(items.map(item => identity(item.domain)));
  // 尚未收到逐域快照的单域订单可使用唯一主机的订单级 DNS 挑战。
  const initialValue =
    single && !delegated && !snapshots.length && required.size === 1
      ? (dcv?.dns?.value ?? "")
      : "";
  const missing = [...required]
    .filter(([key]) => !present.has(key))
    .map(([, domain]) => ({
      domain,
      method,
      value: initialValue,
      verified: 0
    }));
  // 多个域的过往记录可能有不同 token；订单级值不能证明任一缺少值的记录。
  const template = {
    host: dcv?.dns?.host,
    value: required.size === 1 ? dcv?.dns?.value : undefined
  };
  return [...items, ...missing].map((item: DcvItem) => {
    const sameMethod = !item.method || item.method.toLowerCase() === method;
    const value = sameMethod ? (item.value ?? template.value ?? "") : "";
    if (!delegated) {
      const record = dcvDnsRecord(
        { ...item, method, value },
        template,
        getRootDomain,
        ca,
        single
      );
      return {
        ...item,
        method,
        value,
        record
      };
    }
    const domain = normalizeDnsName(item.domain.replace(/^\*\./, ""));
    const zone = single ? identity(item.domain) : domain;
    const bound =
      sameMethod &&
      item.is_delegate !== false &&
      item.delegation_id &&
      normalizeDnsName(item.delegation_zone || "") === zone;
    const prefix =
      ca === "certum"
        ? "_certum"
        : ca === "sectigo"
          ? "_pki-validation"
          : "_dnsauth";
    const target = bound ? item.delegation_target || "" : "";
    const record = dcvDnsRecord(
      { domain: item.domain, method: "cname", host: prefix, value: target },
      undefined,
      getRootDomain,
      ca,
      single
    );
    return {
      ...item,
      method,
      value,
      delegated,
      delegation_target: target,
      record
    };
  });
}

export function orderDnsRecords(rows: OrderDcvRow[]): DnsRecord[] {
  const records = new Map<string, DnsRecord>();
  for (const { record } of rows) {
    if (record?.value)
      records.set(
        JSON.stringify([record.owner, record.type, record.value]),
        record
      );
  }
  return [...records.values()];
}

export function formatDnsRecords(records: DnsRecord[]): string {
  return records
    .map(
      record =>
        `域名：${record.zone}\n主机记录：${record.host}\n解析类型：${record.type}\n记录值：${record.value}`
    )
    .join("\n\n");
}

export function cachedDcvDnsQuery(hosts: string[], post: DnsPost) {
  const queries = new Map<string, Promise<DnsResponse>>();
  return (owner: string, type: DnsType) => {
    const domain = normalizeDnsName(owner);
    const key = `${type}:${domain}`;
    const query =
      queries.get(key) ?? queryDnsWithFallback(hosts, { domain, type }, post);
    queries.set(key, query);
    return query;
  };
}

const MAX_CNAME_HOPS = 8;

type ParsedDnsResponse = {
  ok: boolean;
  records: DnsQueryRecord[];
  error: string;
};

function isEmptyDnsResponse(response: DnsResponse | undefined): boolean {
  if (!response) return false;
  if (
    response.data?.nxdomain === true ||
    response.data?.nodata === true ||
    /^(?:NOT_FOUND|NXDOMAIN|NODATA)$/i.test(String(response.error_code || ""))
  ) {
    return true;
  }
  const msg = typeof response.msg === "string" ? response.msg.trim() : "";
  const isFailureMsg =
    /(?:超时|timeout|不可用|unavailable|失败|fail|不合法|invalid|格式错误|频繁|rate\s*limit)/i.test(
      msg
    );
  if (
    response.code === 0 &&
    Array.isArray(response.data?.records) &&
    response.data.records.length === 0 &&
    !isFailureMsg
  ) {
    return true;
  }
  return (
    response.code === 0 &&
    msg !== "" &&
    !isFailureMsg &&
    /(?:(?:未找到|没有找到|未查询到|不存在).*(?:DNS|解析|记录)|(?:查无|暂无|并无|无相关|^无)\s*(?:DNS\s*)?(?:解析)?记录)|no\s+(?:dns\s+)?records?\b|record\s+not\s+found|\b(?:nxdomain|nodata)\b/i.test(
      msg
    )
  );
}

function parseDnsQueryResponse(
  response: DnsResponse | undefined
): ParsedDnsResponse {
  if (response?.code === 1 && Array.isArray(response.data?.records)) {
    return {
      ok: true,
      records: response.data.records,
      error: ""
    };
  }
  if (isEmptyDnsResponse(response)) {
    return { ok: true, records: [], error: "" };
  }
  return {
    ok: false,
    records: [],
    error: response?.msg || "未获取到 DNS 查询结果"
  };
}

function stripTxtQuotes(value: string): string {
  return value.replace(/^"(.*)"$/, "$1");
}

function followCnameRecords(
  start: string,
  records: DnsQueryRecord[],
  visited: Set<string>,
  expected = "",
  maxHops = MAX_CNAME_HOPS
) {
  const hops: string[] = [];
  let current = start;
  let matched = false;
  let loop = false;

  while (hops.length < maxHops) {
    const candidates = records.filter(
      record =>
        record.type === "CNAME" &&
        typeof record.value === "string" &&
        normalizeDnsName(record.value) !== "" &&
        (record.name
          ? normalizeDnsName(record.name) === current
          : current === start)
    );
    if (!candidates.length) break;
    const picked =
      (expected
        ? candidates.find(record => normalizeDnsName(record.value) === expected)
        : undefined) ?? candidates[0];
    const next = normalizeDnsName(picked.value);
    if (!next) break;
    if (visited.has(next)) {
      hops.push(next);
      loop = true;
      break;
    }
    visited.add(next);
    hops.push(next);
    current = next;
    if (expected && next === expected) {
      matched = true;
      break;
    }
  }

  return { hops, current, matched, loop };
}

async function resolveCnameChain(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  owner: string,
  expectedTarget: string
): Promise<{
  checked: boolean | undefined;
  value: string;
  chain: string[];
  error: string;
}> {
  if (!owner || !expectedTarget) {
    return {
      checked: undefined,
      value: "",
      chain: [],
      error: "验证记录尚未就绪"
    };
  }
  const normalizedOwner = normalizeDnsName(owner);
  const normalizedExpected = normalizeDnsName(expectedTarget);
  const chain: string[] = [];
  const visited = new Set<string>([normalizedOwner]);
  let current = normalizedOwner;

  while (chain.length < MAX_CNAME_HOPS) {
    let parsed: ParsedDnsResponse;
    try {
      parsed = parseDnsQueryResponse(await query(current, "CNAME"));
    } catch {
      return {
        checked: undefined,
        value: chain.join(" → "),
        chain,
        error: "检测服务不可用"
      };
    }
    if (!parsed.ok) {
      return {
        checked: undefined,
        value: chain.join(" → "),
        chain,
        error: parsed.error
      };
    }
    const step = followCnameRecords(
      current,
      parsed.records,
      visited,
      normalizedExpected,
      MAX_CNAME_HOPS - chain.length
    );
    if (!step.hops.length) {
      if (!chain.length) {
        return { checked: false, value: "", chain, error: "未检测到" };
      }
      return {
        checked: false,
        value: chain.join(" → "),
        chain,
        error: "CNAME 委托指向不匹配"
      };
    }
    chain.push(...step.hops);
    current = step.current;
    if (step.matched) {
      return { checked: true, value: chain.join(" → "), chain, error: "" };
    }
    if (step.loop) {
      return {
        checked: false,
        value: chain.join(" → "),
        chain,
        error: "CNAME 委托存在循环指向"
      };
    }
  }

  return {
    checked: false,
    value: chain.join(" → "),
    chain,
    error: "CNAME 委托链路过长或指向不匹配"
  };
}

export async function verifyDnsRecord(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  owner: string,
  type: DnsType,
  expected: string,
  direct = type === "CNAME"
) {
  if (!owner || !expected) {
    return {
      checked: undefined,
      value: "",
      error: "验证记录尚未就绪",
      notice: ""
    };
  }
  const normalizedOwner = normalizeDnsName(owner);
  try {
    const parsed = parseDnsQueryResponse(await query(owner, type));
    if (!parsed.ok) {
      return {
        checked: undefined,
        value: "",
        error: parsed.error,
        notice: ""
      };
    }

    if (type === "TXT" && !direct) {
      const visited = new Set<string>([normalizedOwner]);
      const cnameHops = followCnameRecords(
        normalizedOwner,
        parsed.records,
        visited
      ).hops;
      const txtRecords = parsed.records.filter(
        record => record.type === "TXT" && typeof record.value === "string"
      );
      const chainedOwners = [
        ...new Set(
          txtRecords
            .map(record => normalizeDnsName(record.name || ""))
            .filter(name => name && name !== normalizedOwner)
        )
      ];
      let chain = cnameHops.length ? cnameHops : chainedOwners;

      if (!txtRecords.length && !chain.length) {
        try {
          const cnameCheck = parseDnsQueryResponse(await query(owner, "CNAME"));
          if (cnameCheck.ok) {
            chain = followCnameRecords(
              normalizedOwner,
              cnameCheck.records,
              new Set<string>([normalizedOwner])
            ).hops;
          }
        } catch {
          // 补查 CNAME 失败不影响原有未找到 TXT 结论。
        }
      }

      const values = txtRecords.map(record => record.value);
      const checked = values.some(value => stripTxtQuotes(value) === expected);
      if (chain.length) {
        const chainText = `${normalizedOwner} → ${chain.join(" → ")}`;
        return {
          checked,
          value: values.join(", "),
          error: checked
            ? ""
            : values.length
              ? `TXT 记录不匹配（当前经由 CNAME 链 ${chainText} 解析）`
              : `未找到 TXT 记录（当前存在 CNAME 链 ${chainText}）`,
          notice: checked
            ? `检测到当前通过 CNAME 链（${chainText}）解析获取 TXT 记录`
            : `检测到当前通过 CNAME 链（${chainText}）解析，而非直接配置 TXT 记录`
        };
      }
      return {
        checked,
        value: values.join(", "),
        error: checked
          ? ""
          : values.length
            ? "TXT 记录不匹配"
            : "未找到 TXT 记录",
        notice: ""
      };
    }

    const values = parsed.records
      .filter(
        record =>
          record.type === type &&
          typeof record.value === "string" &&
          (!direct || normalizeDnsName(record.name || "") === normalizedOwner)
      )
      .map(record => record.value);
    const checked = values.some(value =>
      type === "CNAME"
        ? normalizeDnsName(value) === normalizeDnsName(expected)
        : stripTxtQuotes(value) === expected
    );
    return {
      checked,
      value: values.join(", "),
      error: checked
        ? ""
        : values.length
          ? `${type} 记录不匹配`
          : `未找到 ${type} 记录`,
      notice: ""
    };
  } catch {
    return {
      checked: undefined,
      value: "",
      error: "检测服务不可用",
      notice: ""
    };
  }
}

export async function verifyDcvDelegation(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  owner: string,
  target: string,
  token: string
) {
  const [cname, targetTxt, ownerTxtRaw] = await Promise.all([
    resolveCnameChain(query, owner, target),
    verifyDnsRecord(query, target, "TXT", token, true),
    owner ? query(owner, "TXT").catch(() => undefined) : undefined
  ]);
  const ownerTxt = !owner
    ? { ok: true, records: [] as DnsQueryRecord[], error: "" }
    : ownerTxtRaw === undefined
      ? {
          ok: false,
          records: [] as DnsQueryRecord[],
          error: "检测服务不可用"
        }
      : parseDnsQueryResponse(ownerTxtRaw);

  const normalizedOwner = normalizeDnsName(owner);
  const normalizedTarget = normalizeDnsName(target);
  const directTxt =
    ownerTxt.ok &&
    ownerTxt.records.some(
      record =>
        record.type === "TXT" &&
        record.value &&
        normalizeDnsName(record.name || "") === normalizedOwner
    );

  let txt = targetTxt;
  if (
    cname.checked === true &&
    token &&
    targetTxt.checked === undefined &&
    ownerTxt.ok
  ) {
    const chainedValues = ownerTxt.records
      .filter(
        record =>
          record.type === "TXT" &&
          typeof record.value === "string" &&
          normalizeDnsName(record.name || "") === normalizedTarget
      )
      .map(record => record.value);
    if (chainedValues.some(value => stripTxtQuotes(value) === token)) {
      txt = {
        checked: true,
        value: chainedValues.join(", "),
        error: "",
        notice: ""
      };
    }
  }
  const txtError =
    txt.checked === false && !txt.value ? "系统尚未写入" : txt.error;

  const checked =
    directTxt || cname.checked === false || txt.checked === false
      ? false
      : ownerTxt.ok && cname.checked === true && txt.checked === true
        ? true
        : undefined;

  let checkError = "";
  if (directTxt) {
    checkError = "存在同名 TXT 记录冲突，请删除后再配置 CNAME";
  } else if (cname.checked === false) {
    checkError = cname.error;
  } else if (!token) {
    checkError = "TXT 验证值尚未就绪";
  } else if (txt.checked === false) {
    checkError = txtError;
  } else if (cname.checked === undefined) {
    checkError = cname.error || "未获取到 CNAME 委托查询结果";
  } else if (txt.checked === undefined) {
    checkError = txtError || "未获取到 TXT 查询结果";
  } else if (!ownerTxt.ok) {
    checkError = ownerTxt.error || "未获取到同名 TXT 查询结果";
  }

  const multiHopText =
    cname.chain.length > 1 ? `${normalizedOwner} → ${cname.value}` : "";
  const checkNotice = multiHopText
    ? cname.checked === true
      ? `检测到当前通过多跳 CNAME 链（${multiHopText}）指向委托目标`
      : `检测到当前存在多跳 CNAME 链（${multiHopText}）`
    : "";

  return {
    checked,
    delegation_cname_checked: cname.checked,
    delegation_cname_detected: cname.value,
    delegation_cname_error: cname.error,
    delegation_txt_checked: txt.checked,
    delegation_txt_detected: txt.value,
    delegation_txt_error: txtError,
    delegation_txt_conflict: directTxt
      ? `检测到 ${owner} 存在同名 TXT 记录，请删除后再配置 CNAME`
      : "",
    // 使用独立字段保存本地检测错误，避免合并时覆写上游 CA 的 item.error。
    check_error: checkError,
    check_notice: checkNotice
  };
}

export async function verifyOrderDnsRow(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  row: OrderDcvRow
) {
  const record = row.record;
  if (row.delegated) {
    if (!record?.value)
      return {
        checked: undefined,
        check_error: "该域名的委托记录尚未就绪",
        check_notice: ""
      };
    return verifyDcvDelegation(query, record.owner, record.value, row.value);
  }
  const result = await verifyDnsRecord(
    query,
    record?.owner || "",
    record?.type ?? "TXT",
    record?.value ?? ""
  );
  return {
    checked: result.checked,
    detected_value: result.value,
    check_error: result.error,
    check_notice: result.notice,
    query: record?.owner
  };
}
