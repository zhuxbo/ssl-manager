const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '..');

function setup(responses) {
  const calls = [];
  const elements = new Map();
  const document = {
    getElementById(id) {
      if (!elements.has(id)) elements.set(id, {
        style: {}, textContent: '', replaceChildren() {}, appendChild() {}, classList: { add() {}, remove() {}, toggle() {} }
      });
      return elements.get(id);
    },
    createElement() { return {}; },
    querySelectorAll() { return []; }
  };
  const window = { appState: {
    cert: { dcv: { ca: 'sectigo' } },
    validation: { domain: '*.example.com', method: 'txt' }
  } };
  const context = vm.createContext({
    window, document, AbortSignal, URL,
    Config: { getDnsToolsHosts: () => ['https://one', 'https://two', ''] },
    fetch: async (url, options) => {
      calls.push({ url, body: JSON.parse(options.body) });
      const response = responses.shift();
      if (response instanceof Error) throw response;
      return { ok: true, json: async () => response };
    },
    setLoading() {}, showToast() {}
  });
  vm.runInContext(fs.readFileSync(path.join(root, 'js/api.js'), 'utf8'), context);
  return { api: window.API, calls, document, window, context };
}

function diagnosis(state, overrides = {}) {
  return {
    state, dnskey: { status: 'present' }, ds: { status: 'present' },
    match: 'matched', validation: 'validated', reason: 'validated', ...overrides
  };
}

function packet(dnssec, valid = true) {
  const result = {
    domain: '*.example.com', valid, dnssec,
    caa_records: valid ? null : [{ tag: 'issue', value: 'pki.goog' }]
  };
  return valid ? { code: 1, data: { results: [result] } } : { code: 0, errors: [result] };
}

const verify = api => api.verifyIssuance('*.example.com', 'sectigo');

test('未启用隐藏，有效显示成功，通配符原样传递且不追加重复查询', async () => {
  const { api, calls } = setup([
    packet(diagnosis('insecure', { dnskey: { status: 'absent' }, ds: { status: 'absent' }, match: 'not_applicable', validation: 'not_applicable', reason: 'not_enabled' })),
    packet(diagnosis('secure'))
  ]);
  assert.equal((await verify(api)).dnssec, null);
  const result = await verify(api);
  assert.equal(result.dnssec.state, 'secure');
  assert.equal(result.dnssec.message, '有效 DNSSEC');
  assert.equal(calls.length, 2);
  assert.equal(calls[0].body.domains, '*.example.com');
});

test('配置错误保留原因和针对性建议，CAA 独立提示', async () => {
  const action = '请在 DNS 托管商处关闭签名配置（移除 DNSKEY）';
  const { api } = setup([packet(diagnosis('bogus', {
    ds: { status: 'absent' }, match: 'not_applicable', validation: 'unknown',
    reason: 'missing_ds', message: 'DNSSEC 配置错误：存在 DNSKEY，但父区缺少 DS', action
  }), false)]);
  const result = await verify(api);
  assert.equal(result.dnssec.state, 'bogus');
  assert.ok(result.dnssec.message.includes(action));
  assert.match(result.dnssec.message, /父区缺少 DS/);
  assert.match(result.caa, /sectigo/);
  assert.match(result.caa, /删除已有 CAA/);
});

test('记录匹配但信任链未确认时不显示有效或删除建议', async () => {
  const { api } = setup([packet(diagnosis('indeterminate', {
    validation: 'unknown', reason: 'validation_unconfirmed',
    message: '记录匹配，但信任链尚未通过验证', action: '不应显示的删除建议'
  }))]);
  const result = await verify(api);
  assert.equal(result.dnssec.state, 'indeterminate');
  assert.match(result.dnssec.message, /信任链尚未通过验证/);
  assert.doesNotMatch(result.dnssec.message, /删除|有效 DNSSEC/);
});

test('请求失败时切换节点，服务失败或无效响应显示无法判定', async () => {
  const first = setup([new Error('offline'), packet(diagnosis('secure'))]);
  assert.equal((await verify(first.api)).dnssec.state, 'secure');
  assert.equal(first.calls.length, 2);
  for (const responses of [[new Error('offline'), null], [packet(null), packet(null)]]) {
    const { api } = setup(responses);
    const result = await verify(api);
    assert.equal(result.dnssec.state, 'indeterminate');
    assert.match(result.dnssec.message, /检测服务不可用/);
  }
});

test('IP 跳过，缺少 CA 提示无法检测', async () => {
  const { api, calls } = setup([]);
  for (const domain of ['192.0.2.1', '2001:db8::1']) {
    assert.equal((await api.verifyIssuance(domain, 'sectigo')).dnssec, null);
  }
  assert.match((await api.verifyIssuance('example.com', '')).dnssec.message, /缺少证书 CA/);
  assert.equal(calls.length, 0);
});

test('弹窗颜色与状态对应，重检清除提示，保持 DCV 状态和 TXT 冲突独立', async () => {
  const { api, document, window, context } = setup([
    packet(diagnosis('bogus', { reason: 'ds_mismatch', match: 'mismatched', validation: 'unknown', action: '删除 DS' })),
    packet(diagnosis('secure')),
    packet(diagnosis('indeterminate', { validation: 'unknown', reason: 'validation_unconfirmed' })),
    packet(diagnosis('insecure', { dnskey: { status: 'absent' }, ds: { status: 'absent' }, match: 'not_applicable', validation: 'not_applicable', reason: 'not_enabled' }))
  ]);
  // 执行真实弹窗与检测函数，仅替换外部依赖，避免启动页面初始化及自动轮询。
  const main = fs.readFileSync(path.join(root, 'js/main.js'), 'utf8');
  const start = main.indexOf('  function updateCheckDialog(');
  vm.runInContext(main.slice(start, main.indexOf('  // 关闭弹窗', start)), context);
  context.API = {
    verifyIssuance: api.verifyIssuance,
    verifyDnsRow: async row => row.is_delegate
      ? { checked: false, delegation_txt_conflict: '同名 TXT 冲突' }
      : { checked: true }
  };
  const validation = window.appState.validation;
  validation.owner = '_pki-validation.example.com';
  window.appState.dnsRecords = [validation];
  for (const color of ['danger', 'success', 'warning']) {
    await context.performVerification();
    assert.equal(document.getElementById('check-dnssec-row').style.display, 'table-row');
    assert.equal(document.getElementById('check-dnssec').style.color, `var(--${color}-color)`);
    assert.equal(window.appState.validation.checked, true);
  }
  validation.is_delegate = true;
  window.appState.cert.dcv.is_delegate = true;
  await context.performVerification();
  assert.equal(document.getElementById('check-dnssec-row').style.display, 'none');
  assert.equal(document.getElementById('check-dnssec').textContent, '');
  assert.equal(document.getElementById('check-txt-conflict-row').style.display, 'table-row');
});

test('根域和 www 分别复制并检测，任意一条失败不显示整单通过', async () => {
  const { window, document, context } = setup([]);
  const main = fs.readFileSync(path.join(root, 'js/main.js'), 'utf8');
  for (const [from, until] of [
    ['  function updateCheckDialog(', '  // 关闭弹窗'],
    ['  // 与主程序 orderDnsRecords', '  // 更新验证方法']
  ]) {
    const start = main.indexOf(from);
    vm.runInContext(main.slice(start, main.indexOf(until, start)), context);
  }
  const records = ['example.com', 'www.example.com'].map((domain, index) => ({
    domain, method: 'txt', zone: 'example.com', owner: '_certum.' + domain,
    host: index ? '_certum.www' : '_certum', is_delegate: true,
    delegation_target: 'frozen-' + index + '.proxy.test', value: 'Token' + index
  }));
  const state = window.appState;
  state.dnsRecords = records;
  state.cert.dcv.is_delegate = true;
  const checked = [];
  context.API = {
    verifyIssuance: async () => ({}),
    verifyDnsRow: async record => {
      checked.push(record);
      return { checked: record === records[0] };
    }
  };
  let clipboard = '';
  context.copyToClipboard = async text => { clipboard = text; };
  context.copyAllDNSRecords();
  assert.ok(clipboard.includes('主机记录: _certum\n记录类型: CNAME\n记录值: frozen-0.proxy.test'));
  assert.ok(clipboard.includes('主机记录: _certum.www\n记录类型: CNAME\n记录值: frozen-1.proxy.test'));
  let allPassed;
  document.getElementById('test-validation-btn').classList.toggle = (_, value) => { allPassed = value; };
  await context.performVerification();
  assert.deepEqual(checked, records);
  assert.equal(allPassed, false);
  assert.match(document.getElementById('check-record-label').textContent, /1\/2 通过/);
  context.updateCheckDialog(records[1]);
  assert.equal(document.getElementById('check-cname-host').textContent, '_certum.www.example.com');
  assert.equal(document.getElementById('check-cname-expected').textContent, records[1].delegation_target);
  assert.equal(document.getElementById('check-txt-expected').textContent, 'Token1');
});

test('简易申请弹窗本地 check_error 与上游 CA validation.error 隔离，重检清空旧错且冲突查询失败不误判通过', async () => {
  const caError = { type: 'caa', detail: 'CA 校验失败' };
  const { window, document, context } = setup([]);
  const main = fs.readFileSync(path.join(root, 'js/main.js'), 'utf8');
  const start = main.indexOf('  function updateCheckDialog(');
  vm.runInContext(main.slice(start, main.indexOf('  // 关闭弹窗', start)), context);

  // 文件验证行自带上游 CA error 对象，检测中与检测后都不应覆盖 validation.error 或渲染 [object Object]
  window.appState.cert = { dcv: { method: 'http', file: { name: 'a.txt', content: 'expected' } } };
  window.appState.validation = { domain: 'example.com', method: 'http', error: caError };
  window.appState.dnsRecords = [];

  let resolveDcv;
  context.API = {
    verifyIssuance: async () => ({}),
    verifyDCV: () => new Promise(resolve => { resolveDcv = resolve; })
  };

  const pending = context.performVerification();
  // 检测进行中：不显示上游 CA error 对象，状态为待检测
  assert.equal(document.getElementById('check-status').textContent, '待检测');
  assert.equal(document.getElementById('check-error-row').style.display, 'none');

  resolveDcv({ checked: false, error: '验证失败', detected_value: 'wrong' });
  await pending;

  assert.deepEqual(window.appState.validation.error, caError);
  assert.equal(window.appState.validation.check_error, '验证失败');
  assert.equal(document.getElementById('check-error-row').style.display, 'table-row');
  assert.equal(document.getElementById('check-error').textContent, '验证失败');

  // 重检开始时立即清空旧 check_error，不再残留上次失败信息
  let resolveSecond;
  context.API.verifyDCV = () => new Promise(resolve => { resolveSecond = resolve; });
  const second = context.performVerification();
  assert.equal(document.getElementById('check-error-row').style.display, 'none');
  resolveSecond({ checked: true, error: '' });
  await second;
  assert.deepEqual(window.appState.validation.error, caError);
  assert.equal(document.getElementById('check-error-row').style.display, 'none');

  // 委托验证同名 TXT 冲突查询失败时不能误判通过
  const { api } = setup([
    { code: 1, data: { records: [{ name: '_certum.example.com', type: 'CNAME', value: 'id1.proxy.test.' }] } },
    { code: 1, data: { records: [{ name: 'id1.proxy.test', type: 'TXT', value: 'Token' }] } },
    { code: 0, msg: '上游 DNS 超时' }
  ]);
  const delegated = await api.verifyDnsRow({
    domain: 'example.com', method: 'txt', owner: '_certum.example.com',
    is_delegate: true, delegation_target: 'id1.proxy.test', value: 'Token'
  });
  assert.equal(delegated.checked, undefined);
  assert.equal(delegated.delegation_cname_checked, true);
  assert.equal(delegated.delegation_txt_checked, true);
  assert.match(delegated.error, /上游 DNS 超时/);
});

test('简易申请并发重检隐式丢弃旧结果，且 showToast 使用纯文本防 XSS', async () => {
  const { window, document, context } = setup([]);
  const appended = [];
  document.createElement = tag => ({
    tag, className: '', textContent: '', children: [],
    appendChild(child) { this.children.push(child); },
    addEventListener() {}, remove() {}
  });
  document.getElementById('toast-container').appendChild = el => appended.push(el);

  const main = fs.readFileSync(path.join(root, 'js/main.js'), 'utf8');
  const toastStart = main.indexOf('  // Toast 提示');
  vm.runInContext(main.slice(toastStart, main.indexOf('  // 设置加载状态', toastStart)), context);
  context.setTimeout = () => 0;
  context.showToast('<img src=x onerror=alert(1)>', 'error');
  assert.equal(appended.length, 1);
  assert.equal(appended[0].children[0].textContent, '<img src=x onerror=alert(1)>');
  assert.equal('innerHTML' in appended[0], false);

  const start = main.indexOf('  function updateCheckDialog(');
  vm.runInContext(main.slice(start, main.indexOf('  // 关闭弹窗', start)), context);
  const row = { domain: 'example.com', method: 'txt', owner: '_pki-validation.example.com', value: 'Token' };
  window.appState.cert = { dcv: { method: 'txt', is_delegate: false } };
  window.appState.validation = row;
  window.appState.dnsRecords = [row];

  const resolvers = [];
  context.API = {
    verifyIssuance: async () => ({}),
    verifyDnsRow: () => new Promise(resolve => resolvers.push(resolve))
  };

  const firstRun = context.performVerification();
  const secondRun = context.performVerification();
  assert.equal(resolvers.length, 2);

  // 新一轮先返回通过，旧一轮晚返回失败，旧结果不得覆盖新结果
  resolvers[1]({ checked: true, detected_value: 'Token', error: '', notice: '' });
  await secondRun;
  assert.equal(row.checked, true);
  assert.equal(window.appState.verifyingDns, false);

  resolvers[0]({ checked: false, detected_value: 'Old', error: '旧失败', notice: '' });
  await firstRun;
  assert.equal(row.checked, true);
  assert.equal(row.detected_value, 'Token');
  assert.equal(row.check_error, '');
});

test('简易申请 DNS 展示与复制对齐主程序：按 (owner, type, value) 去重、按 (type, value) 归组并过滤未就绪记录', () => {
  const { window, context } = setup([]);
  const main = fs.readFileSync(path.join(root, 'js/main.js'), 'utf8');
  const start = main.indexOf('  // 与主程序 orderDnsRecords');
  vm.runInContext(main.slice(start, main.indexOf('  // 更新验证方法', start)), context);

  // 1. Certum 委托根域与 www 指向同一 CNAME 目标 -> 合并为 1 组、含 2 条主机记录
  const sameTarget = [
    { domain: 'example.com', zone: 'example.com', owner: '_certum.example.com', host: '_certum', method: 'txt', is_delegate: true, delegation_target: 'shared.proxy.test', value: 'Token0' },
    { domain: 'www.example.com', zone: 'example.com', owner: '_certum.www.example.com', host: '_certum.www', method: 'txt', is_delegate: true, delegation_target: 'shared.proxy.test', value: 'Token1' },
    // 未就绪记录（缺少 delegation_target）应被过滤，不展示空块
    { domain: 'api.example.com', zone: 'example.com', owner: '_certum.api.example.com', host: '_certum.api', method: 'txt', is_delegate: true, delegation_target: '', value: '' }
  ];
  const groups = context.groupDnsRecords(sameTarget);
  assert.equal(groups.length, 1);
  assert.deepEqual(Array.from(groups[0], r => r.host), ['_certum', '_certum.www']);
  assert.equal(groups[0][0].type, 'CNAME');
  assert.equal(groups[0][0].value, 'shared.proxy.test');

  // 2. 单域双 SAN 共用根域 TXT 主机且值相同 -> 展示与复制均去重为 1 条
  const duplicated = [
    { domain: 'example.com', zone: 'example.com', owner: '_certum.example.com', host: '_certum', method: 'txt', is_delegate: false, value: 'SameToken' },
    { domain: 'www.example.com', zone: 'example.com', owner: '_certum.example.com', host: '_certum', method: 'txt', is_delegate: false, value: 'SameToken' }
  ];
  assert.equal(context.displayDnsRecords(duplicated).length, 1);
  window.appState.dnsRecords = duplicated;
  let clipboard = '';
  context.copyToClipboard = async text => { clipboard = text; };
  context.copyAllDNSRecords();
  assert.equal(clipboard, '域名: example.com\n主机记录: _certum\n记录类型: TXT\n记录值: SameToken');
});

test('简易申请弹窗展示普通 TXT 的 CNAME 链解析提示并在重检时清空', async () => {
  const { window, document, context } = setup([]);
  const main = fs.readFileSync(path.join(root, 'js/main.js'), 'utf8');
  const start = main.indexOf('  function updateCheckDialog(');
  vm.runInContext(main.slice(start, main.indexOf('  // 关闭弹窗', start)), context);

  const row = { domain: 'example.com', method: 'txt', owner: '_pki-validation.example.com', value: 'Token' };
  window.appState.cert = { dcv: { method: 'txt', is_delegate: false } };
  window.appState.validation = row;
  window.appState.dnsRecords = [row];

  context.API = {
    verifyIssuance: async () => ({}),
    verifyDnsRow: async () => ({
      checked: true,
      detected_value: 'Token',
      error: '',
      notice: '检测到当前通过 CNAME 链（_pki-validation.example.com → target.proxy.test）解析获取 TXT 记录'
    })
  };
  await context.performVerification();
  assert.equal(document.getElementById('check-notice-row').style.display, 'table-row');
  assert.match(document.getElementById('check-notice').textContent, /CNAME 链/);

  // 重检改为直接 TXT，旧提示应被清空
  context.API.verifyDnsRow = async () => ({ checked: true, detected_value: 'Token', error: '', notice: '' });
  await context.performVerification();
  assert.equal(document.getElementById('check-notice-row').style.display, 'none');
  assert.equal(document.getElementById('check-notice').textContent, '');
});
