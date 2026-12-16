/**
 * API 调用模块
 * @version 1.0.0
 */
window.API = (function () {
  "use strict";

  // 请求基础方法
  async function request(url, options = {}) {
    const baseURL = Config.getConfig("baseURL") || "/api/easy";
    const defaultOptions = {
      method: "GET",
      headers: {
        "Content-Type": "application/json"
      },
      ...options
    };

    // 如果有 body 且是对象，转换为 JSON
    if (defaultOptions.body && typeof defaultOptions.body === "object") {
      defaultOptions.body = JSON.stringify(defaultOptions.body);
    }

    try {
      const response = await fetch(baseURL + url, defaultOptions);
      let data;
      try {
        data = await response.json();
      } catch (_) {
        throw new Error("服务器响应异常");
      }

      if (data.code === 1) {
        return data;
      } else {
        throw new Error(data.msg || "请求失败");
      }
    } catch (error) {
      if (error.message === "Failed to fetch") {
        throw new Error("网络连接失败");
      }
      throw error;
    }
  }

  // 申请证书
  async function apply(data) {
    return request("/apply", {
      method: "POST",
      body: data
    });
  }

  // 检查订单状态
  async function check(tid, email) {
    return request("/check", {
      method: "POST",
      body: { tid, email }
    });
  }

  function createTimeoutSignal(ms) {
    if (
      typeof AbortSignal !== "undefined" &&
      typeof AbortSignal.timeout === "function"
    ) {
      return { signal: AbortSignal.timeout(ms), cancel() {} };
    }
    if (typeof AbortController !== "undefined") {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), ms);
      return { signal: controller.signal, cancel: () => clearTimeout(timer) };
    }
    return { signal: undefined, cancel() {} };
  }

  // 正常 HTTP 响应立即采用，只有请求失败才切换节点。
  async function requestDetection(endpoints, body) {
    for (const endpoint of endpoints) {
      let response;
      const timeout = createTimeoutSignal(15000);
      try {
        const fetchOptions = {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(body)
        };
        if (timeout.signal) fetchOptions.signal = timeout.signal;
        response = await fetch(endpoint, fetchOptions);
      } catch {
        continue;
      } finally {
        timeout.cancel();
      }
      if (!response.ok) continue;
      try {
        return await response.json();
      } catch {
        return null;
      }
    }
    throw new Error("检测服务不可用");
  }

  function readDcvResult(data, domain) {
    return (
      data?.data?.results?.[domain] ||
      (Array.isArray(data?.errors)
        ? data.errors.find(error => error?.domain === domain)
        : null)
    );
  }

  // DCV 验证检测
  async function verifyDCV(validation) {
    const requestData = {
      domain: validation.domain,
      method: validation.method.toLowerCase()
    };
    if (["file", "http", "https"].includes(requestData.method)) {
      const protocol =
        requestData.method === "file" ? "" : requestData.method + ":";
      const name = validation.file_name || validation.name || "";
      requestData.link =
        validation.link ||
        `${protocol}//${validation.domain}/.well-known/pki-validation/${name}`;
      requestData.name = name;
      requestData.content = validation.file_content || validation.content;
    }
    const data = await requestDetection(Config.getDCVEndpoints(), [
      requestData
    ]);
    const result = readDcvResult(data, validation.domain);
    if (!result) throw new Error(data?.msg || "未获取到验证结果");
    return {
      checked:
        result.matched === "true"
          ? true
          : result.matched === "false"
            ? false
            : undefined,
      error:
        result.error ||
        (result.matched === "true"
          ? ""
          : result.matched === "false"
            ? "验证失败"
            : data?.msg || "验证结果无法判定"),
      detected_value: result.value || result.content || "",
      query: result.query,
      query_sub: result.query_sub,
      value_sub: result.value_sub,
      link: result.link || result.link_https || result.link_http
    };
  }

  function dnsName(name) {
    const normalized = (name || "").trim().toLowerCase().replace(/\.$/, "");
    if (!normalized || /[/\\?#:@]/.test(normalized)) return normalized;
    try {
      return new URL("http://" + normalized).hostname;
    } catch {
      return normalized;
    }
  }

  const MAX_CNAME_HOPS = 8;

  function isEmptyDnsResponse(data) {
    if (!data) return false;
    if (
      data.data?.nxdomain === true ||
      data.data?.nodata === true ||
      /^(?:NOT_FOUND|NXDOMAIN|NODATA)$/i.test(String(data.error_code || ""))
    ) {
      return true;
    }
    const msg = typeof data.msg === "string" ? data.msg.trim() : "";
    const isFailureMsg =
      /(?:超时|timeout|不可用|unavailable|失败|fail|不合法|invalid|格式错误|频繁|rate\s*limit)/i.test(
        msg
      );
    if (
      data.code === 0 &&
      Array.isArray(data.data?.records) &&
      data.data.records.length === 0 &&
      !isFailureMsg
    ) {
      return true;
    }
    return (
      data.code === 0 &&
      msg !== "" &&
      !isFailureMsg &&
      /(?:(?:未找到|没有找到|未查询到|不存在).*(?:DNS|解析|记录)|(?:查无|暂无|并无|无相关|^无)\s*(?:DNS\s*)?(?:解析)?记录)|no\s+(?:dns\s+)?records?\b|record\s+not\s+found|\b(?:nxdomain|nodata)\b/i.test(
        msg
      )
    );
  }

  function parseDnsQueryResponse(data) {
    if (data?.code === 1 && Array.isArray(data.data?.records)) {
      return {
        ok: true,
        records: data.data.records,
        error: ""
      };
    }
    if (isEmptyDnsResponse(data)) {
      return { ok: true, records: [], error: "" };
    }
    return {
      ok: false,
      records: [],
      error: data?.msg || "未获取到 DNS 查询结果"
    };
  }

  function stripTxtQuotes(value) {
    return value.replace(/^"(.*)"$/, "$1");
  }

  async function queryDnsRecords(owner, type) {
    try {
      const data = await requestDetection(
        Config.getDnsToolsHosts().map(baseUrl => `${baseUrl}/api/dns/query`),
        { domain: owner, type }
      );
      return parseDnsQueryResponse(data);
    } catch (error) {
      return {
        ok: false,
        records: [],
        error: error.message || "检测服务不可用"
      };
    }
  }

  function followCnameRecords(
    start,
    records,
    visited,
    expected = "",
    maxHops = MAX_CNAME_HOPS
  ) {
    const hops = [];
    let current = start;
    let matched = false;
    let loop = false;

    while (hops.length < maxHops) {
      const candidates = records.filter(
        record =>
          record?.type === "CNAME" &&
          typeof record.value === "string" &&
          dnsName(record.value) !== "" &&
          (record.name ? dnsName(record.name) === current : current === start)
      );
      if (!candidates.length) break;
      const picked =
        (expected
          ? candidates.find(record => dnsName(record.value) === expected)
          : null) || candidates[0];
      const next = dnsName(picked.value);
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

  async function resolveCnameChain(owner, expectedTarget) {
    if (!owner || !expectedTarget) {
      return { checked: undefined, detected_value: "", chain: [], error: "验证记录尚未就绪" };
    }
    const normalizedOwner = dnsName(owner);
    const normalizedExpected = dnsName(expectedTarget);
    const chain = [];
    const visited = new Set([normalizedOwner]);
    let current = normalizedOwner;

    while (chain.length < MAX_CNAME_HOPS) {
      const parsed = await queryDnsRecords(current, "CNAME");
      if (!parsed.ok) {
        return {
          checked: undefined,
          detected_value: chain.join(" → "),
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
          return { checked: false, detected_value: "", chain, error: "未检测到" };
        }
        return {
          checked: false,
          detected_value: chain.join(" → "),
          chain,
          error: "CNAME 委托指向不匹配"
        };
      }
      chain.push(...step.hops);
      current = step.current;
      if (step.matched) {
        return { checked: true, detected_value: chain.join(" → "), chain, error: "" };
      }
      if (step.loop) {
        return {
          checked: false,
          detected_value: chain.join(" → "),
          chain,
          error: "CNAME 委托存在循环指向"
        };
      }
    }

    return {
      checked: false,
      detected_value: chain.join(" → "),
      chain,
      error: "CNAME 委托链路过长或指向不匹配"
    };
  }

  async function verifyDnsRecord(owner, type, expected, direct) {
    if (!owner || !expected) {
      return { checked: undefined, detected_value: "", error: "验证记录尚未就绪", notice: "" };
    }
    const normalizedOwner = dnsName(owner);
    const parsed = await queryDnsRecords(owner, type);
    if (!parsed.ok) {
      return { checked: undefined, detected_value: "", error: parsed.error, notice: "" };
    }

    if (type === "TXT" && !direct) {
      const visited = new Set([normalizedOwner]);
      const cnameHops = followCnameRecords(
        normalizedOwner,
        parsed.records,
        visited
      ).hops;
      const txtRecords = parsed.records.filter(
        record => record?.type === "TXT" && typeof record.value === "string"
      );
      const chainedOwners = [
        ...new Set(
          txtRecords
            .map(record => dnsName(record.name || ""))
            .filter(name => name && name !== normalizedOwner)
        )
      ];
      let chain = cnameHops.length ? cnameHops : chainedOwners;

      if (!txtRecords.length && !chain.length) {
        const cnameCheck = await queryDnsRecords(owner, "CNAME");
        if (cnameCheck.ok) {
          chain = followCnameRecords(
            normalizedOwner,
            cnameCheck.records,
            new Set([normalizedOwner])
          ).hops;
        }
      }

      const values = txtRecords.map(record => stripTxtQuotes(record.value));
      const checked = values.includes(expected);
      if (chain.length) {
        const chainText = `${normalizedOwner} → ${chain.join(" → ")}`;
        return {
          checked,
          detected_value: values.join(", "),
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
        detected_value: values.join(", "),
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
          record?.type === type &&
          typeof record.value === "string" &&
          (!direct || dnsName(record.name) === normalizedOwner)
      )
      .map(record =>
        type === "TXT" ? stripTxtQuotes(record.value) : record.value
      );
    const checked =
      type === "CNAME"
        ? values.some(value => dnsName(value) === dnsName(expected))
        : values.includes(expected);
    return {
      checked,
      detected_value: values.join(", "),
      error: checked
        ? ""
        : values.length
          ? `${type} 记录不匹配`
          : `未找到 ${type} 记录`,
      notice: ""
    };
  }

  async function verifyDnsRow(record) {
    if (!record.is_delegate) {
      const type = record.method.toUpperCase();
      return verifyDnsRecord(
        record.owner,
        type,
        record.value,
        type === "CNAME" || record.direct_txt
      );
    }
    if (!record.delegation_target) {
      return {
        checked: undefined,
        delegation_cname_checked: undefined,
        delegation_cname_detected: "",
        delegation_cname_error: "",
        delegation_txt_checked: undefined,
        delegation_txt_detected: "",
        delegation_txt_error: "",
        delegation_txt_conflict: "",
        error: "该域名的委托记录尚未就绪",
        notice: ""
      };
    }
    const [cname, targetTxt, ownerTxt] = await Promise.all([
      resolveCnameChain(record.owner, record.delegation_target),
      verifyDnsRecord(record.delegation_target, "TXT", record.value, true),
      record.owner
        ? queryDnsRecords(record.owner, "TXT")
        : Promise.resolve({ ok: true, records: [], error: "" })
    ]);
    const normalizedOwner = dnsName(record.owner);
    const normalizedTarget = dnsName(record.delegation_target);
    const directTxt =
      ownerTxt.ok &&
      ownerTxt.records.some(
        item =>
          item?.type === "TXT" &&
          typeof item.value === "string" &&
          item.value &&
          dnsName(item.name) === normalizedOwner
      );

    let txt = targetTxt;
    if (
      cname.checked === true &&
      record.value &&
      targetTxt.checked === undefined &&
      ownerTxt.ok
    ) {
      const chainedValues = ownerTxt.records
        .filter(
          item =>
            item?.type === "TXT" &&
            typeof item.value === "string" &&
            dnsName(item.name) === normalizedTarget
        )
        .map(item => stripTxtQuotes(item.value));
      if (chainedValues.includes(record.value)) {
        txt = {
          checked: true,
          detected_value: chainedValues.join(", "),
          error: "",
          notice: ""
        };
      }
    }
    const txtError =
      txt.checked === false && !txt.detected_value
        ? "系统尚未写入"
        : txt.error;

    const checked =
      directTxt || cname.checked === false || txt.checked === false
        ? false
        : ownerTxt.ok && cname.checked === true && txt.checked === true
          ? true
          : undefined;

    let error = "";
    if (directTxt) {
      error = "存在同名 TXT 记录冲突，请删除后再配置 CNAME";
    } else if (cname.checked === false) {
      error = cname.error;
    } else if (!record.value) {
      error = "TXT 验证值尚未就绪";
    } else if (txt.checked === false) {
      error = txtError;
    } else if (cname.checked === undefined) {
      error = cname.error || "未获取到 CNAME 委托查询结果";
    } else if (txt.checked === undefined) {
      error = txtError || "未获取到 TXT 查询结果";
    } else if (!ownerTxt.ok) {
      error = ownerTxt.error || "未获取到同名 TXT 查询结果";
    }

    const multiHopText =
      cname.chain.length > 1
        ? `${normalizedOwner} → ${cname.detected_value}`
        : "";
    const notice = multiHopText
      ? cname.checked === true
        ? `检测到当前通过多跳 CNAME 链（${multiHopText}）指向委托目标`
        : `检测到当前存在多跳 CNAME 链（${multiHopText}）`
      : "";

    return {
      checked,
      delegation_cname_checked: cname.checked,
      delegation_cname_detected: cname.detected_value,
      delegation_cname_error: cname.error,
      delegation_txt_checked: txt.checked,
      delegation_txt_detected: txt.detected_value,
      delegation_txt_error: txtError,
      delegation_txt_conflict: directTxt
        ? `检测到 ${record.owner} 存在同名 TXT 记录，请删除后再配置 CNAME`
        : "",
      error,
      notice
    };
  }

  // 签发诊断独立于 DCV；仅外部 DNS Tools 提供此接口。
  async function verifyIssuance(domain, brand) {
    const warnings = { caa: "", dnssec: null };
    if (domain.includes(":") || /^\d+\.\d+\.\d+\.\d+$/.test(domain)) {
      return warnings;
    }
    warnings.dnssec = {
      state: "indeterminate",
      message: "DNSSEC 暂无法判定：检测服务不可用，请重新检测"
    };
    if (!brand) {
      warnings.dnssec.message = "DNSSEC 暂无法判定：缺少证书 CA 信息";
      return warnings;
    }
    for (const host of Config.getDnsToolsHosts().filter(Boolean)) {
      try {
        const data = await requestDetection(
          [`${host}/api/domain/issue-verify`],
          { brand, domains: domain }
        );
        const results = data?.code === 1 ? data.data?.results : data?.errors;
        const normalize = value => String(value || "").toLowerCase().replace(/\.$/, "");
        const result = Array.isArray(results)
          ? results.find(item =>
              normalize(item?.domain) === normalize(domain) ||
              normalize(item?.display_domain) === normalize(domain)
            )
          : null;
        if (!result || typeof result.valid !== "boolean") continue;

        const caaConflict = result.valid === false &&
          Array.isArray(result.caa_records) && result.caa_records.length > 0;
        warnings.caa = caaConflict
          ? `检测到 ${domain} 的 CAA 记录不允许当前 CA（${brand}）签发，请删除已有 CAA 记录，或添加允许该 CA 签发的 CAA 记录`
          : "";

        const info = result.dnssec;
        if (!info || !["insecure", "secure", "bogus", "indeterminate"].includes(info.state)) {
          continue;
        }
        if (info.state === "insecure") {
          warnings.dnssec = null;
        } else if (info.state === "secure") {
          warnings.dnssec = { state: "secure", message: "有效 DNSSEC" };
        } else if (info.state === "bogus") {
          const detail = typeof info.message === "string" ? info.message : "";
          const action = typeof info.action === "string" ? info.action : "";
          warnings.dnssec = {
            state: "bogus",
            message: [detail.startsWith("DNSSEC 配置错误")
              ? detail : `DNSSEC 配置错误${detail ? `：${detail}` : ""}`, action]
              .filter(Boolean).join("；")
          };
        } else {
          warnings.dnssec = {
            state: "indeterminate",
            message: `DNSSEC 暂无法判定${typeof info.message === "string" && info.message ? `：${info.message}` : ""}，请重新检测`
          };
        }
        return warnings;
      } catch {
        // 节点不可用时继续尝试下一节点。
      }
    }
    return warnings;
  }

  return {
    request,
    apply,
    check,
    verifyDCV,
    verifyDnsRow,
    verifyIssuance
  };
})();
