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

interface DnsResponse {
  code?: number;
  msg?: string;
  data?: { records?: { type: string; value: string; name?: string }[] };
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

function validationZone(
  name: string,
  root: string,
  single: boolean,
  ca: string | undefined,
  method: string
) {
  return single &&
    (ca?.toLowerCase() !== "certum" ||
      (method === "txt" && name === `www.${root}`))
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
      { domain, method: "cname", host: prefix, value: target },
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

export async function verifyDnsRecord(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  owner: string,
  type: DnsType,
  expected: string,
  direct = type === "CNAME"
) {
  if (!owner || !expected) {
    return { checked: undefined, value: "", error: "验证记录尚未就绪" };
  }
  try {
    const response = await query(owner, type);
    if (response.code !== 1 || !Array.isArray(response.data?.records)) {
      return {
        checked: undefined,
        value: "",
        error: response.msg || "未获取到 DNS 查询结果"
      };
    }
    const values = response.data.records
      .filter(
        record =>
          record.type === type &&
          typeof record.value === "string" &&
          (!direct ||
            normalizeDnsName(record.name || "") === normalizeDnsName(owner))
      )
      .map(record => record.value);
    const checked = values.some(value =>
      type === "CNAME"
        ? normalizeDnsName(value) === normalizeDnsName(expected)
        : value.replace(/^"(.*)"$/, "$1") === expected
    );
    return {
      checked,
      value: values.join(", "),
      error: checked ? "" : `${type} 记录不匹配`
    };
  } catch {
    return { checked: undefined, value: "", error: "检测服务不可用" };
  }
}

export async function verifyDcvDelegation(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  owner: string,
  target: string,
  token: string
) {
  const [cname, txt, conflict] = await Promise.all([
    verifyDnsRecord(query, owner, "CNAME", target),
    verifyDnsRecord(query, target, "TXT", token, true),
    owner ? query(owner, "TXT").catch(() => undefined) : undefined
  ]);
  const records = conflict?.data?.records;
  const directTxt =
    conflict?.code === 1 &&
    Array.isArray(records) &&
    records.some(
      record =>
        record.type === "TXT" &&
        record.value &&
        normalizeDnsName(record.name || "") === normalizeDnsName(owner)
    );

  return {
    checked:
      directTxt || cname.checked === false || txt.checked === false
        ? false
        : conflict?.code === 1 && Array.isArray(records)
          ? cname.checked && txt.checked
          : undefined,
    delegation_cname_checked: cname.checked,
    delegation_cname_detected: cname.value,
    delegation_cname_error: cname.error,
    delegation_txt_checked: txt.checked,
    delegation_txt_detected: txt.value,
    delegation_txt_error: txt.error,
    delegation_txt_conflict: directTxt
      ? `检测到 ${owner} 存在同名 TXT 记录，请删除后再配置 CNAME`
      : "",
    // 使用独立字段保存本地检测错误，避免合并时覆写上游 CA 的 item.error。
    check_error: !token
      ? "TXT 验证值尚未就绪"
      : !Array.isArray(records) || conflict?.code !== 1
        ? "未获取到同名 TXT 查询结果"
        : ""
  };
}

export async function verifyOrderDnsRow(
  query: ReturnType<typeof cachedDcvDnsQuery>,
  row: OrderDcvRow
) {
  const record = row.record;
  if (row.delegated) {
    if (!record?.value)
      return { checked: undefined, check_error: "该域名的委托记录尚未就绪" };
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
    query: record?.owner
  };
}
