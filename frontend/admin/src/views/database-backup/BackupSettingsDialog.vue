<script setup lang="ts">
import { computed, ref } from "vue";
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElSwitch,
  type FormInstance,
  type FormItemRule,
  type FormRules
} from "element-plus";
import { message } from "@shared/utils";
import {
  getBackupSettings,
  testBackupConnection,
  updateBackupSettings,
  type BackupSettingsUpdate
} from "@/api/databaseBackup";

const emit = defineEmits<{ saved: [] }>();
const visible = ref(false);
const loading = ref(false);
const saving = ref(false);
const testing = ref(false);
const busy = computed(() => saving.value || testing.value);
const testResult = ref<{ type: "success" | "error"; title: string }>();
const credentialsConfigured = ref(false);
const form = ref<BackupSettingsUpdate>();
const formRef = ref<FormInstance>();
const credentialPlaceholder = computed(() =>
  credentialsConfigured.value ? "已配置，留空保留" : "填写腾讯云 API 密钥"
);

const cosFields = [
  "cos_bucket",
  "cos_region",
  "cos_prefix",
  "cos_keep_days",
  "cos_secret_id",
  "cos_secret_key"
];

function retentionRule(min: number, unit: string): FormItemRule {
  return {
    required: true,
    type: "integer",
    min,
    max: 36500,
    message: `请输入 ${min} 到 36500 之间的整数${unit}`
  };
}

function credentialRules(label: string): FormItemRule[] {
  return [
    { required: !credentialsConfigured.value, message: `请输入 ${label}` },
    {
      pattern: /^[A-Za-z0-9]{1,128}$/,
      message: `${label} 须为 1 到 128 位字母或数字`
    }
  ];
}

const rules = computed<FormRules<BackupSettingsUpdate>>(() => ({
  keep_days: retentionRule(0, "天数"),
  min_keep: retentionRule(0, "份数"),
  cos_keep_days: retentionRule(0, "天数"),
  cos_min_keep: retentionRule(0, "份数"),
  cos_keep_local: {
    required: true,
    type: "boolean",
    message: "请选择是否保留本地副本"
  },
  cos_enabled: {
    required: true,
    type: "boolean",
    message: "请选择是否启用 COS"
  },
  cos_bucket: [
    { required: true, message: "请输入存储桶名称" },
    {
      type: "string",
      pattern: /^[a-z0-9][a-z0-9-]*-[0-9]+$/,
      max: 63,
      message: "请输入带 APPID 后缀的存储桶名称，例如 backup-1250000000"
    }
  ],
  cos_region: [
    { required: true, message: "请输入存储桶地域" },
    {
      type: "string",
      pattern: /^[a-z]{2}(?:-[a-z0-9]+)+$/,
      max: 40,
      message: "请输入有效的地域，例如 ap-guangzhou"
    }
  ],
  cos_prefix: [
    { required: true, message: "请输入对象前缀" },
    {
      validator: (_rule, value: string) =>
        !!value &&
        /[^/\s]/.test(value) &&
        !/(?:^|\/)\.{1,2}(?:\/|$)/.test(value) &&
        !Array.from(value).some(char => {
          const code = char.charCodeAt(0);
          return code < 32 || code === 127;
        }),
      message: "请输入有效的对象前缀，例如 database-backups"
    },
    { max: 192, message: "对象前缀最多 192 个字符" }
  ],
  cos_secret_id: credentialRules("SecretId"),
  cos_secret_key: credentialRules("SecretKey")
}));

async function open() {
  if (loading.value) return;
  visible.value = true;
  form.value = undefined;
  testResult.value = undefined;
  loading.value = true;
  try {
    const response = await getBackupSettings();
    if (!response.data) return;
    const { cos_configured, ...settings } = response.data;
    credentialsConfigured.value = cos_configured;
    form.value = { ...settings, cos_secret_id: "", cos_secret_key: "" };
  } catch {
    // 由 HTTP 拦截器显示错误。
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (!form.value || busy.value) return;
  saving.value = true;
  try {
    if (!(await formRef.value?.validate().catch(() => false))) return;
    await updateBackupSettings(form.value);
    message("备份设置已保存", { type: "success" });
    visible.value = false;
    emit("saved");
  } catch {
    // 保留填写内容，由 HTTP 拦截器显示错误。
  } finally {
    saving.value = false;
  }
}

async function testConnection() {
  if (!form.value?.cos_enabled || busy.value) return;
  testing.value = true;
  testResult.value = undefined;
  try {
    if (!(await formRef.value?.validateField(cosFields).catch(() => false)))
      return;
    const {
      cos_bucket,
      cos_region,
      cos_prefix,
      cos_keep_days,
      cos_secret_id,
      cos_secret_key
    } = form.value;
    await testBackupConnection({
      cos_bucket,
      cos_region,
      cos_prefix,
      cos_keep_days,
      cos_secret_id,
      cos_secret_key
    });
    testResult.value = { type: "success", title: "腾讯云 COS 存储桶可访问" };
  } catch (error) {
    const response = (error as { response?: { data?: BaseResponse } })
      ?.response;
    testResult.value = {
      type: "error",
      title: response?.data?.msg || "连接测试失败，请稍后重试"
    };
  } finally {
    testing.value = false;
  }
}
</script>

<template>
  <el-button :loading="loading" @click="open">备份设置</el-button>
  <el-dialog
    v-model="visible"
    title="备份设置"
    width="min(560px, calc(100vw - 32px))"
    append-to-body
    :close-on-click-modal="false"
    :close-on-press-escape="!busy"
    :show-close="!busy"
    @closed="form = undefined"
  >
    <div v-loading="loading" class="min-h-24">
      <el-form
        v-if="form"
        ref="formRef"
        :model="form"
        :rules="rules"
        label-position="top"
        :disabled="busy"
        @input="testResult = undefined"
        @submit.prevent="save"
      >
        <div class="grid gap-x-4 sm:grid-cols-2">
          <el-form-item label="本地保留天数" prop="keep_days">
            <el-input-number
              v-model="form.keep_days"
              :min="0"
              :max="36500"
              :precision="0"
              aria-label="本地保留天数"
              class="!w-full"
            />
            <span class="text-xs text-gray-500">设为 0 时不清理过期备份</span>
          </el-form-item>
          <el-form-item label="本地最少保留份数" prop="min_keep">
            <el-input-number
              v-model="form.min_keep"
              :min="0"
              :max="36500"
              :precision="0"
              aria-label="本地最少保留份数"
              class="!w-full"
            />
          </el-form-item>
        </div>
        <el-form-item label="上传副本到腾讯云 COS" prop="cos_enabled">
          <el-switch
            v-model="form.cos_enabled"
            aria-label="上传副本到腾讯云 COS"
            @change="testResult = undefined"
          />
        </el-form-item>
        <template v-if="form.cos_enabled">
          <div class="grid gap-x-4 sm:grid-cols-2">
            <el-form-item label="存储桶名称" prop="cos_bucket">
              <el-input
                v-model.trim="form.cos_bucket"
                placeholder="backup-1250000000"
              />
            </el-form-item>
            <el-form-item label="地域" prop="cos_region">
              <el-input
                v-model.trim="form.cos_region"
                placeholder="ap-guangzhou"
              />
            </el-form-item>
          </div>
          <div class="grid gap-x-4 sm:grid-cols-2">
            <el-form-item label="COS 保留天数" prop="cos_keep_days">
              <el-input-number
                v-model="form.cos_keep_days"
                :min="0"
                :max="36500"
                :precision="0"
                aria-label="COS 保留天数"
                class="!w-full"
                @change="testResult = undefined"
              />
              <span class="text-xs text-gray-500">设为 0 时不清理过期备份</span>
            </el-form-item>
            <el-form-item label="COS 最少保留份数" prop="cos_min_keep">
              <el-input-number
                v-model="form.cos_min_keep"
                :min="0"
                :max="36500"
                :precision="0"
                aria-label="COS 最少保留份数"
                class="!w-full"
              />
            </el-form-item>
          </div>
          <el-form-item label="保留本地副本" prop="cos_keep_local">
            <el-switch
              v-model="form.cos_keep_local"
              aria-label="保留本地副本"
            />
            <span class="ml-2 text-xs text-gray-500"
              >关闭后，新备份通过 COS 校验即清理本地副本。</span
            >
          </el-form-item>
          <el-form-item label="对象前缀" prop="cos_prefix">
            <el-input
              v-model.trim="form.cos_prefix"
              placeholder="例如 database-backups"
            />
          </el-form-item>
          <div class="grid gap-x-4 sm:grid-cols-2">
            <el-form-item label="SecretId" prop="cos_secret_id">
              <el-input
                v-model.trim="form.cos_secret_id"
                type="password"
                autocomplete="new-password"
                :placeholder="credentialPlaceholder"
              />
            </el-form-item>
            <el-form-item label="SecretKey" prop="cos_secret_key">
              <el-input
                v-model.trim="form.cos_secret_key"
                type="password"
                autocomplete="new-password"
                :placeholder="credentialPlaceholder"
              />
            </el-form-item>
          </div>
          <p class="text-xs text-gray-500">
            备份成功后按天数与最少保留份数滚动清理。清理超期本地备份前，会校验对应的
            COS 副本，或确认云端已有不少于最少保留份数的更新完整备份。
          </p>
          <el-alert
            v-if="testResult"
            v-bind="testResult"
            :closable="false"
            show-icon
          />
        </template>
      </el-form>
      <el-button v-else-if="!loading" @click="open">重新加载</el-button>
    </div>
    <template #footer>
      <el-button :disabled="busy" @click="visible = false">取消</el-button>
      <el-button
        v-if="form?.cos_enabled"
        :loading="testing"
        :disabled="saving"
        @click="testConnection"
      >
        测试连接
      </el-button>
      <el-button
        type="primary"
        :loading="saving"
        :disabled="!form || testing"
        @click="save"
      >
        保存
      </el-button>
    </template>
  </el-dialog>
</template>
