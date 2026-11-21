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

  // 正常 HTTP 响应立即采用，只有请求失败才切换节点。
  async function requestDetection(endpoints, body) {
    for (const endpoint of endpoints) {
      let response;
      try {
        response = await fetch(endpoint, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          signal: AbortSignal.timeout(15000),
          body: JSON.stringify(body)
        });
      } catch {
        continue;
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
      checked: result.matched === "true",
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

  async function dnsValues(owner, type, direct) {
    const data = await requestDetection(
      Config.getDnsToolsHosts().map(baseUrl => `${baseUrl}/api/dns/query`),
      { domain: owner, type }
    );
    if (data?.code !== 1 || !Array.isArray(data.data?.records)) {
      throw new Error(data?.msg || "未获取到 DNS 查询结果");
    }
    return data.data.records
      .filter(record => record?.type === type && typeof record.value === "string" &&
        (!direct || dnsName(record.name) === dnsName(owner)))
      .map(record => type === "TXT"
        ? record.value.replace(/^"(.*)"$/, "$1")
        : record.value);
  }

  async function verifyDnsRecord(owner, type, expected, direct) {
    if (!owner || !expected) {
      return { checked: false, detected_value: "", error: "验证记录尚未就绪" };
    }
    try {
      const values = await dnsValues(owner, type, direct);
      const checked = type === "CNAME"
        ? values.some(value => dnsName(value) === dnsName(expected))
        : values.includes(expected);
      return { checked, detected_value: values.join(", "), error: checked ? "" : `${type} 记录不匹配` };
    } catch (error) {
      return { checked: false, detected_value: "", error: error.message };
    }
  }

  async function verifyDnsRow(record) {
    if (!record.is_delegate) {
      const type = record.method.toUpperCase();
      return verifyDnsRecord(record.owner, type, record.value, type === "CNAME" || record.direct_txt);
    }
    const [cname, txt, conflict] = await Promise.all([
      verifyDnsRecord(record.owner, "CNAME", record.delegation_target, true),
      verifyDnsRecord(record.delegation_target, "TXT", record.value, true),
      record.owner
        ? dnsValues(record.owner, "TXT", true)
            .then(records => ({ ok: true, records, error: "" }))
            .catch(error => ({ ok: false, records: [], error: error.message }))
        : Promise.resolve({ ok: true, records: [], error: "" })
    ]);
    return {
      checked: cname.checked && txt.checked && conflict.ok && !conflict.records.length,
      delegation_cname_checked: cname.checked,
      delegation_cname_detected: cname.detected_value,
      delegation_cname_error: cname.error,
      delegation_txt_checked: txt.checked,
      delegation_txt_detected: txt.detected_value,
      delegation_txt_error: txt.error,
      delegation_txt_conflict: conflict.records.length
        ? `检测到 ${record.owner} 存在同名 TXT 记录，请删除后再配置 CNAME` : "",
      error: !conflict.ok ? conflict.error || "未获取到同名 TXT 查询结果" : ""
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
