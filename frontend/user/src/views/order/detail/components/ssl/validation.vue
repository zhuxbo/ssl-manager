<template>
  <div v-if="dnsRecords.length" class="descriptions">
    <table>
      <thead>
        <tr>
          <th>主机记录</th>
          <th>解析类型</th>
          <th>记录值</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(record, index) in dnsRecords" :key="index">
          <td>
            <el-input :model-value="record.host" spellcheck="false">
              <template #suffix><Copy :copied="record.host" /></template>
              <template v-if="record.host !== record.owner" #append
                >.{{ record.zone }}</template
              >
            </el-input>
          </td>
          <td>{{ record.type }}</td>
          <td>
            <el-input :model-value="record.value" spellcheck="false">
              <template #suffix><Copy :copied="record.value" /></template>
            </el-input>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
  <div
    v-if="
      ['file', 'http', 'https'].includes(cert.dcv?.method) &&
      cert.dcv?.file?.content
    "
    class="descriptions"
  >
    <div style="margin-top: 18px">
      <el-form-item label="文件名：" label-width="82px">
        <el-input :model-value="cert.dcv?.file?.name" spellcheck="false">
          <template #suffix>
            <Copy :copied="cert.dcv?.file?.name" />
          </template>
        </el-input>
      </el-form-item>
      <el-form-item label="文件内容：" label-width="82px">
        <el-input
          :rows="3"
          type="textarea"
          class="file-content"
          :model-value="cert.dcv?.file?.content"
          spellcheck="false"
        />
        <Copy
          :copied="cert.dcv?.file?.content"
          style="position: absolute; right: 12px; bottom: 7px"
        />
      </el-form-item>
      <el-form-item label="路径：" label-width="82px">
        <el-input :model-value="cert.dcv?.file?.path" spellcheck="false">
          <template #suffix>
            <Copy :copied="cert.dcv?.file?.path" />
          </template>
          <template #prepend>
            <el-button
              type="primary"
              @click="OrderApi.downloadValidateFile(order.id)"
              >下 载</el-button
            >
          </template>
        </el-input>
      </el-form-item>
    </div>
  </div>
  <div
    v-if="['unpaid', 'pending', 'processing'].includes(cert.status)"
    class="descriptions"
  >
    <div style="margin: 10px 0">
      <ValidationMethods
        v-model="validationMethod"
        :methods="order.product.validation_methods"
      />
      <el-button
        :disabled="
          !['unpaid', 'pending', 'processing'].includes(cert.status) ||
          allVerified
        "
        style="
          border-left: 0;
          border-top-left-radius: 0;
          border-bottom-left-radius: 0;
        "
        @click="updateValidationMethod(validationMethod)"
        >修改</el-button
      >
      <el-button
        v-if="
          ['processing'].includes(cert.status) &&
          ![
            'admin',
            'administrator',
            'postmaster',
            'hostmaster',
            'webmaster'
          ].includes(cert.dcv?.['method'])
        "
        :disabled="allVerified"
        type="primary"
        style="margin-left: 16px"
        @click="revalidate()"
        >验证</el-button
      >
      <el-button
        v-if="
          dnsRecords.length &&
          ['unpaid', 'pending', 'processing'].includes(cert.status) &&
          !allVerified
        "
        type="primary"
        style="margin-left: 16px"
        @click="copyAllRecords()"
        >复制解析</el-button
      >
      <el-button
        v-if="
          validationRows.length > 1 &&
          (['cname', 'txt', 'file', 'http', 'https'].includes(
            cert.dcv?.method
          ) ||
            cert.dcv?.is_delegate) &&
          !allVerified &&
          (['cname', 'txt'].includes(cert.dcv?.method) ||
            cert.dcv?.file?.content ||
            cert.dcv?.is_delegate) &&
          ['unpaid', 'pending', 'processing'].includes(cert.status)
        "
        :disabled="isChecking"
        type="primary"
        :loading="isChecking"
        @click="startBatchVerify"
      >
        检测所有
      </el-button>
      <el-button
        v-if="['unpaid'].includes(cert.status)"
        type="warning"
        @click="pay"
      >
        支付
      </el-button>
      <el-button
        v-if="['pending'].includes(cert.status)"
        type="warning"
        @click="commit"
      >
        提交
      </el-button>
    </div>
  </div>
  <div class="descriptions">
    <table style="width: 100%">
      <tbody>
        <tr>
          <td v-if="validationRows.length > 1" class="index">序号</td>
          <td class="domain">域名</td>
          <td :style="{ 'text-align': 'right' }">状态</td>
        </tr>
        <tr v-for="(item, index) in validationRows" :key="index">
          <td v-if="validationRows.length > 1">{{ Number(index) + 1 }}</td>
          <td>
            {{ item.domain }}
            <el-button
              v-if="
                ![
                  'admin',
                  'administrator',
                  'postmaster',
                  'hostmaster',
                  'webmaster'
                ].includes(item.method) &&
                ['unpaid', 'pending', 'processing'].includes(cert.status) &&
                (['cname', 'txt'].includes(cert.dcv?.method) ||
                  cert.dcv?.file?.content ||
                  cert.dcv?.is_delegate)
              "
              link
              @click="checkSingleValidation(item)"
            >
              <el-icon
                v-if="item.checked"
                color="var(--el-color-success)"
                :size="18"
                style="vertical-align: middle"
                ><Check
              /></el-icon>
              <el-button v-else type="primary" link>检测</el-button>
            </el-button>
          </td>
          <td :style="{ 'text-align': 'right' }">
            <template
              v-if="
                item.verified == 1 ||
                ['active', 'approving'].includes(cert.status)
              "
            >
              <el-icon
                color="var(--el-color-success)"
                :size="18"
                style="vertical-align: middle"
                ><SuccessFilled
              /></el-icon>
            </template>
            <template
              v-else-if="
                ['unpaid', 'pending', 'processing'].includes(cert.status)
              "
            >
              <el-tooltip
                v-if="item.verified == 2 && item.error"
                placement="top"
              >
                <template #content>
                  <div
                    v-for="(val, key) in typeof item.error === 'string'
                      ? { error: item.error }
                      : item.error"
                    :key="key"
                  >
                    {{ key }}: {{ val }}
                  </div>
                </template>
                <el-icon
                  color="var(--el-color-warning)"
                  :size="18"
                  style="vertical-align: middle"
                >
                  <WarningFilled />
                </el-icon>
              </el-tooltip>
              <el-icon
                v-else-if="item.verified == 2"
                color="var(--el-color-warning)"
                :size="18"
                style="vertical-align: middle"
              >
                <WarningFilled />
              </el-icon>
              <el-icon
                v-if="item.verified != 2"
                class="is-loading"
                :size="18"
                style="vertical-align: middle"
                ><Loading
              /></el-icon>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
  <el-dialog
    v-model="checkDialogVisible"
    title="验证检测结果"
    class="validation-check-dialog"
  >
    <div v-if="currentCheckItem" class="check-result-dialog">
      <el-descriptions :column="1" border>
        <el-descriptions-item label="域名" label-align="right">
          {{ currentCheckItem.domain }}
        </el-descriptions-item>
        <el-descriptions-item label="验证方式" label-align="right">
          {{
            currentCheckItem.delegated
              ? "委托验证 (CNAME)"
              : currentCheckItem.method
          }}
        </el-descriptions-item>
        <!-- 委托验证：CNAME 委托记录 + TXT 验证记录 -->
        <template v-if="currentCheckItem.delegated">
          <!-- CNAME 委托记录检测 -->
          <el-descriptions-item label="CNAME 委托" label-align="right">
            <el-tag
              size="small"
              :type="
                currentCheckItem.delegation_cname_checked === true
                  ? 'success'
                  : currentCheckItem.delegation_cname_checked === false
                    ? 'danger'
                    : 'info'
              "
            >
              {{
                currentCheckItem.delegation_cname_checked === true
                  ? "正确"
                  : currentCheckItem.delegation_cname_checked === false
                    ? "异常"
                    : "待检测"
              }}
            </el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="查询主机" label-align="right">
            {{ currentCheckItem.record?.owner }}
          </el-descriptions-item>
          <el-descriptions-item label="期望指向" label-align="right">
            {{ currentCheckItem.delegation_target }}
          </el-descriptions-item>
          <el-descriptions-item
            v-if="currentCheckItem.delegation_cname_checked !== undefined"
            label="实际指向"
            label-align="right"
          >
            <template v-if="currentCheckItem.delegation_cname_detected">
              {{ currentCheckItem.delegation_cname_detected }}
            </template>
            <span v-else style="color: var(--el-text-color-placeholder)">
              未检测到
            </span>
          </el-descriptions-item>
          <el-descriptions-item
            v-if="currentCheckItem.delegation_cname_error"
            label="错误"
            label-align="right"
          >
            <span style="color: var(--el-color-danger)">
              {{ currentCheckItem.delegation_cname_error }}
            </span>
          </el-descriptions-item>
          <!-- TXT 验证记录检测（仅在有 TXT 值时显示） -->
          <template v-if="currentCheckItem.value">
            <el-descriptions-item label="TXT 记录" label-align="right">
              <el-tag
                size="small"
                :type="
                  currentCheckItem.delegation_txt_checked === true
                    ? 'success'
                    : currentCheckItem.delegation_txt_checked === false
                      ? 'danger'
                      : 'info'
                "
              >
                {{
                  currentCheckItem.delegation_txt_checked === true
                    ? "正确"
                    : currentCheckItem.delegation_txt_checked === false
                      ? "异常"
                      : "待检测"
                }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="查询主机" label-align="right">
              {{ currentCheckItem.delegation_target }}
            </el-descriptions-item>
            <el-descriptions-item label="期望值" label-align="right">
              {{ currentCheckItem.value }}
            </el-descriptions-item>
            <el-descriptions-item
              v-if="currentCheckItem.delegation_txt_detected"
              label="检测到的值"
              label-align="right"
            >
              {{ currentCheckItem.delegation_txt_detected }}
            </el-descriptions-item>
            <el-descriptions-item
              v-if="currentCheckItem.delegation_txt_error"
              label="错误"
              label-align="right"
            >
              <span style="color: var(--el-color-danger)">
                {{ currentCheckItem.delegation_txt_error }}
              </span>
            </el-descriptions-item>
          </template>
          <!-- TXT 冲突警告 -->
          <el-descriptions-item
            v-if="currentCheckItem.delegation_txt_conflict"
            label="冲突警告"
            label-align="right"
          >
            <span style="color: var(--el-color-warning)">
              {{ currentCheckItem.delegation_txt_conflict }}
            </span>
          </el-descriptions-item>
        </template>
        <template
          v-else-if="
            ['cname', 'txt'].includes(currentCheckItem.method?.toLowerCase())
          "
        >
          <el-descriptions-item label="验证记录" label-align="right">
            {{ currentCheckItem.query || currentCheckItem.record?.owner }}
          </el-descriptions-item>
          <el-descriptions-item label="需要的值" label-align="right">
            {{ currentCheckItem.value }}
          </el-descriptions-item>
          <el-descriptions-item
            v-if="currentCheckItem.checked !== undefined"
            label="检测到的值"
            label-align="right"
          >
            <template v-if="currentCheckItem.detected_value">
              {{ currentCheckItem.detected_value }}
            </template>
            <span v-else style="color: var(--el-text-color-placeholder)">
              未检测到
            </span>
          </el-descriptions-item>
          <el-descriptions-item
            v-if="currentCheckItem.query_sub"
            label="子域查询"
            label-align="right"
          >
            {{ currentCheckItem.query_sub }}
            <span v-if="currentCheckItem.value_sub">
              → {{ currentCheckItem.value_sub }}</span
            >
          </el-descriptions-item>
        </template>
        <template
          v-if="
            ['file', 'http', 'https'].includes(
              currentCheckItem.method?.toLowerCase()
            )
          "
        >
          <el-descriptions-item label="验证链接" label-align="right">
            {{
              currentCheckItem.link ||
              `${currentCheckItem.method === "file" ? "https:" : currentCheckItem.method + ":"}//${currentCheckItem.domain}/.well-known/pki-validation/${cert.dcv?.file?.name}`
            }}
          </el-descriptions-item>
          <el-descriptions-item label="需要的内容" label-align="right">
            {{ currentCheckItem.content || cert.dcv?.file?.content }}
          </el-descriptions-item>
          <el-descriptions-item
            v-if="currentCheckItem.detected_value"
            label="检测到的内容"
            label-align="right"
          >
            <div
              style="max-height: 200px; overflow-y: auto; word-break: break-all"
            >
              {{ currentCheckItem.detected_value }}
            </div>
          </el-descriptions-item>
        </template>
        <el-descriptions-item label="检测状态" label-align="right">
          <el-tag
            :type="
              currentCheckItem.checked === undefined
                ? 'info'
                : currentCheckItem.checked
                  ? 'success'
                  : 'danger'
            "
          >
            {{
              currentCheckItem.checked === undefined
                ? "未能确认"
                : currentCheckItem.checked
                  ? "验证通过"
                  : "验证失败"
            }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item
          v-if="currentCheckItem.error"
          label="错误信息"
          label-align="right"
        >
          <div style="color: var(--el-color-danger)">
            {{ currentCheckItem.error }}
          </div>
        </el-descriptions-item>
      </el-descriptions>
    </div>
    <template #footer>
      <el-button @click="checkDialogVisible = false">关闭</el-button>
      <el-button
        type="primary"
        :loading="isChecking"
        @click="debouncedVerifyItem"
        >重新检测</el-button
      >
    </template>
  </el-dialog>
</template>
<script setup lang="ts">
import { ref, inject, computed, onMounted, watch } from "vue";
import Copy from "./copy.vue";
import {
  SuccessFilled,
  WarningFilled,
  Loading,
  Check
} from "@element-plus/icons-vue";
import { get as getRootDomain } from "psl";
import * as OrderApi from "@/api/order";
import ValidationMethods from "./validationMethods.vue";
import axios from "axios";
import {
  cachedDcvDnsQuery,
  formatDnsRecords,
  orderDcvRows,
  orderDnsRecords,
  verifyOrderDnsRow,
  verifyDcvWithFallback
} from "@shared/utils/dcv";
import { debounce } from "lodash-es";
import { useRoute } from "vue-router";
import { message } from "@shared/utils";
import { getConfig } from "@/config";

const get = inject("get") as Function;
const order = inject("order") as any;
const cert = inject("cert") as any;
const validationRows = ref<ReturnType<typeof orderDcvRows>>([]);
watch(
  () => orderDcvRows(cert.value, order.product, getRootDomain),
  rows => {
    validationRows.value = rows;
  },
  { immediate: true }
);
const dnsRecords = computed(() => orderDnsRecords(validationRows.value));
const allVerified = computed(() =>
  validationRows.value.every(item => item.verified == 1)
);

// 获取显示用的验证方法（考虑委托验证标记）
const getDisplayMethod = (dcv: any) => {
  if (dcv?.is_delegate) return "delegation";
  return dcv?.method;
};

const validationMethod = ref(getDisplayMethod(cert.value.dcv));

// 添加监听器监听cert.value的变化
watch(
  () => cert.value,
  newVal => {
    if (newVal) {
      validationMethod.value = getDisplayMethod(newVal.dcv);
    }
  }
);

const loading = ref(false);

const route = useRoute();
const issue_verify = Boolean(
  Number(
    route.query.issue_verify ??
      route.query.verify ??
      (route.query.pay !== undefined ? 0 : 1)
  )
);

const pay = () => {
  OrderApi.pay(order.id, { commit: true, issue_verify: issue_verify }).then(
    res => {
      message(res.msg ? res.msg : "支付成功", { type: "success" });
      get();
    }
  );
};

const commit = () => {
  OrderApi.commit(order.id).then(res => {
    message(res.msg ? res.msg : "提交成功", { type: "success" });
    get();
  });
};

const revalidate = () => {
  if (loading.value) return;
  loading.value = true;
  OrderApi.revalidate(order.id)
    .then(res => {
      message(res.msg ? res.msg : "开始验证，请等待几分钟后刷新页面查看结果", {
        type: "success"
      });
    })
    .finally(() => {
      loading.value = false;
    });
};

const updateValidationMethod = (method: string) => {
  if (loading.value) return;
  loading.value = true;
  OrderApi.updateDCV(order.id, method)
    .then(res => {
      message(res.msg ? res.msg : "修改成功", { type: "success" });
      get();
    })
    .finally(() => {
      loading.value = false;
    });
};

// 复制所有解析记录（支持委托验证和普通 DNS 验证）
const copyAllRecords = () => {
  const text = formatDnsRecords(dnsRecords.value);
  navigator.clipboard
    .writeText(text)
    .then(() => {
      message("解析记录已复制到剪贴板", { type: "success" });
    })
    .catch(() => {
      message("复制失败，请手动复制", { type: "error" });
    });
};

async function batchVerifyValidation(validation: any[]) {
  const hosts = getConfig()?.DnsTools || [];
  const post = async (url: string, data: unknown, timeout: number) =>
    (await axios.post(url, data, { timeout })).data;
  const query = cachedDcvDnsQuery(hosts, post);
  const checks = new Map();
  const normalItems = [];
  for (const item of validation) {
    if (
      item.delegated ||
      ["txt", "cname"].includes(item.method?.toLowerCase())
    ) {
      checks.set(item, await verifyOrderDnsRow(query, item));
    } else {
      normalItems.push(item);
    }
  }

  // 准备普通验证的请求数据
  const requestData = normalItems.map((item: any) => {
    const baseData: any = {
      domain: item.domain,
      method: item.method?.toLowerCase()
    };

    // 根据验证方法添加相应字段
    if (["file", "http", "https"].includes(baseData.method)) {
      const protocol = baseData.method === "file" ? "" : baseData.method + ":";
      baseData.link =
        item.link ||
        `${protocol}//${item.domain}/.well-known/pki-validation/${cert.value.dcv?.file?.name}`;
      baseData.name = item.name || cert.value.dcv?.file?.name;
      baseData.content = item.content || cert.value.dcv?.file?.content;
    }

    return baseData;
  });

  const normalResults = await verifyDcvWithFallback(hosts, requestData, post);

  return validation.map((item: any) => {
    if (checks.has(item)) return { ...item, ...checks.get(item) };

    // 普通验证项使用普通验证结果
    const checkResult = normalResults[item.domain];
    if (checkResult) {
      const updateData: any = {
        ...item,
        checked:
          checkResult.matched === "unknown"
            ? undefined
            : checkResult.matched === "true",
        error:
          checkResult.error ||
          (checkResult.matched === "false" ? "验证失败" : "")
      };

      // 根据验证方法设置检测值和额外信息
      if (["file", "http", "https"].includes(item.method?.toLowerCase())) {
        // 对于文件验证，content 可能已被截断
        updateData.detected_value = checkResult.content || "";
        // 保存链接信息
        updateData.link =
          checkResult.link ||
          checkResult.link_https ||
          checkResult.link_http ||
          item.link;
      }

      return updateData;
    }

    return item;
  });
}

// 添加状态变量
const checkDialogVisible = ref(false);
const currentCheckItem = ref<any>(null);
const isChecking = ref(false);

// 添加检测单条记录的函数
async function checkSingleValidation(item: any) {
  currentCheckItem.value = item;
  checkDialogVisible.value = true;

  // 如果检测失败，自动重新检测一次
  if (!item.checked) {
    await debouncedVerifyItem();
  }
}

// 单条验证检测函数
async function verifyItem() {
  if (!currentCheckItem.value) return;

  const item = currentCheckItem.value;
  const currentCert = cert.value;
  const validation = validationRows.value;
  isChecking.value = true;
  try {
    const result = await batchVerifyValidation([item]);
    if (
      result[0] &&
      currentCheckItem.value === item &&
      cert.value === currentCert &&
      validationRows.value === validation
    ) {
      const newItem = result[0];

      // 如果检测成功，清除错误相关字段
      if (newItem.checked) {
        newItem.error = "";
        newItem.detected_value = newItem.detected_value || "";
        newItem.errors = undefined;
      }

      const index = validation.indexOf(item);
      if (index !== -1) {
        validation[index] = newItem;
        currentCheckItem.value = newItem;
      }
    }
  } catch {
    message("检测失败，请稍后重试", { type: "error" });
  } finally {
    isChecking.value = false;
  }
}

// 监听弹窗状态，关闭时清理当前项
watch(checkDialogVisible, newValue => {
  if (!newValue) {
    currentCheckItem.value = null;
    isChecking.value = false;
  }
});

const debouncedVerifyItem = debounce(verifyItem, 500);

// 启动批量检测
async function startBatchVerify() {
  if (
    !validationRows.value.length ||
    (!["cname", "txt", "file", "http", "https"].includes(
      cert.value.dcv?.method
    ) &&
      !cert.value.dcv?.is_delegate) ||
    allVerified.value ||
    (!["txt", "cname"].includes(cert.value.dcv?.method) &&
      !cert.value.dcv?.file?.content &&
      !cert.value.dcv?.is_delegate) ||
    !["unpaid", "pending", "processing"].includes(cert.value.status)
  ) {
    return;
  }

  try {
    isChecking.value = true;
    const currentCert = cert.value;
    const validation = validationRows.value;
    const checked = await batchVerifyValidation(validation);
    if (cert.value === currentCert && validationRows.value === validation) {
      validationRows.value = checked;
    }
  } catch {
  } finally {
    isChecking.value = false;
  }
}

onMounted(async () => {
  await startBatchVerify();
});
</script>
<style lang="scss">
.validation-check-dialog {
  .el-dialog {
    width: fit-content !important;
    min-width: 400px !important;
    max-width: 80vw !important;
  }

  .el-dialog__body {
    min-width: 400px;
    padding: 20px;
  }

  /* 优化长文本显示 */
  .el-descriptions__cell {
    word-break: break-all;
    white-space: pre-wrap;
  }
}
</style>
<style scoped lang="scss">
.box {
  float: left;
  padding: 20px;
  margin: 10px;
  border: 1px solid var(--ba-border-color);
}

.title {
  margin-bottom: 20px;
  color: var(--el-text-color-regular);

  span,
  button {
    vertical-align: middle;
  }
}

.descriptions {
  width: 100%;
  padding: 5px 0 5px 20px;
  margin-bottom: 10px;
  font-size: 14px;
  line-height: 28px;
  white-space: nowrap;
  border-left: 4px solid var(--el-border-color);

  td {
    height: 40px;
    padding: 0 5px;
  }
}

.index {
  width: 50px;
}

.type {
  width: 240px;
}

::v-deep(.el-input-group__prepend) .el-button--primary {
  color: #fff !important;
  background-color: var(--el-color-primary) !important;
  border-color: var(--el-color-primary) !important;
  border-radius: 4px 0 0 4px !important;
}

:deep(.el-textarea__inner) {
  resize: none;
  scrollbar-width: none;
}

:deep(.el-textarea__inner::-webkit-scrollbar) {
  display: none;
}

.check-result-dialog {
  max-height: 60vh;
  overflow-y: auto;
}
</style>
