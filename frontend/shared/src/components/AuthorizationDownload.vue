<template>
  <el-button size="small" :disabled="disabled || generating" @click="open">
    下载授权书
  </el-button>
  <el-dialog
    v-model="visible"
    title="下载授权书"
    width="min(460px, 92vw)"
    append-to-body
  >
    <div class="instructions">
      <div>1，上传身份证不是法定代表人时需要签署授权书</div>
      <div>2，请手写清晰可辨识授权人姓名</div>
      <div>3，拍照上传，不要扫描。</div>
    </div>
    <el-form label-width="auto">
      <el-form-item label="授权单位">{{ fields?.organization }}</el-form-item>
      <el-form-item label="被授权人">{{ fields?.applicant }}</el-form-item>
      <el-form-item label="授权人职位">
        <el-select v-model="title" :disabled="generating">
          <el-option v-for="item in titles" :key="item" :value="item" />
        </el-select>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button
        type="primary"
        :loading="generating"
        :disabled="disabled || !fields"
        @click="download"
      >
        确认下载
      </el-button>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { ElMessage } from "element-plus";
import dayjs from "dayjs";
import {
  authorizationFields,
  titles,
  type AuthorizationOrder
} from "../utils/authorization";

const props = defineProps<{ order: AuthorizationOrder; disabled: boolean }>();
const visible = ref(false);
const generating = ref(false);
const title = ref(titles[0]);
const fields = computed(() => authorizationFields(props.order));

watch(
  () => props.order.id,
  () => {
    visible.value = false;
  }
);

function open() {
  if (!fields.value) {
    ElMessage.warning("订单缺少授权单位或联系人姓名，无法生成授权书");
    return;
  }
  title.value = titles[0];
  visible.value = true;
}

async function download() {
  if (!fields.value || generating.value || props.disabled) return;
  generating.value = true;
  const orderId = props.order.id;
  const data = fields.value;
  try {
    const { createAuthorizationPdf } =
      await import("../utils/authorizationPdf");
    const pdf = await createAuthorizationPdf(
      data,
      title.value,
      dayjs().format("YYYY-MM-DD")
    );
    if (!visible.value || props.disabled || orderId !== props.order.id) return;
    const link = document.createElement("a");
    link.href = URL.createObjectURL(pdf);
    link.download = `Certum授权书-${orderId}.pdf`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 30000);
    visible.value = false;
  } catch {
    ElMessage.error("授权书生成失败，请重试");
  } finally {
    generating.value = false;
  }
}
</script>

<style scoped>
.instructions {
  margin-bottom: 16px;
  line-height: 1.9;
}
</style>
