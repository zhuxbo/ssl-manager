<template>
  <div v-if="props.placement === 'toolbar'" class="order-actions">
    <template v-if="canRegainAccess">
      <el-button
        size="small"
        type="primary"
        plain
        :loading="regainingAccess"
        @click="regainAccess"
        >重发激活邮件</el-button
      >
      <el-divider direction="vertical" class="order-actions-divider" />
    </template>
    <el-button size="small" @click="get(true)">刷新</el-button>
    <el-button
      v-if="['processing', 'active', 'approving'].includes(status)"
      size="small"
      @click="sync(true)"
      >同步</el-button
    >
    <el-button
      v-if="canReissue"
      size="small"
      @click="openAction('reissue', order.id)"
      >重签</el-button
    >
    <el-button
      v-if="canRenew"
      size="small"
      @click="openAction('renew', order.id)"
      >续费</el-button
    >
    <el-button
      v-if="['processing', 'active'].includes(status)"
      type="warning"
      plain
      size="small"
      @click="archive"
      >归档</el-button
    >
    <el-button
      v-if="status === 'archived'"
      type="warning"
      plain
      size="small"
      :loading="revokingArchive"
      @click="revokeArchive"
      >撤销归档</el-button
    >
    <el-button
      v-if="allowCancel"
      type="danger"
      plain
      size="small"
      @click="commitCancel"
      >取消</el-button
    >
    <el-button
      v-if="canRevokeOrderCancellation(order, now.getTime())"
      type="warning"
      plain
      size="small"
      @click="revokeCancel"
      >撤回</el-button
    >
    <el-button
      v-if="canRevokeOrderCancellation(order, now.getTime())"
      type="warning"
      plain
      size="small"
      :loading="retryingCancel"
      @click="retryCancel"
      >重试</el-button
    >
  </div>
  <el-button
    v-else-if="props.placement === 'commit' && status === 'pending'"
    type="primary"
    link
    size="small"
    @click="commit"
    >提交</el-button
  >
  <el-button
    v-else-if="props.placement === 'send' && status === 'active'"
    type="primary"
    link
    @click="sendEmailDialog = true"
    >发送邮件</el-button
  >
  <el-button
    v-else-if="props.placement === 'transfer' && status === 'active'"
    type="primary"
    link
    size="small"
    @click="transferDialog = true"
    >过户</el-button
  >
  <el-dialog v-model="sendEmailDialog" title="发送邮件" width="400px">
    <el-form-item label="邮箱" :label-width="50" class="ml-3 mr-3">
      <el-input v-model="email" autocomplete="off" />
    </el-form-item>
    <template #footer>
      <span class="dialog-footer">
        <el-button @click="sendEmailDialog = false">{{ "取消" }}</el-button>
        <el-button type="primary" @click="send()">{{ "发送" }}</el-button>
      </span>
    </template>
  </el-dialog>
  <el-dialog v-model="transferDialog" title="过户证书" width="400px">
    <el-form-item label="新用户" :label-width="100" class="ml-3 mr-3">
      <re-remote-select
        v-model="transferUserId"
        uri="/user"
        searchField="quickSearch"
        labelField="username"
        valueField="id"
        itemsField="items"
        totalField="total"
        placeholder="请选择要过户到的用户"
        style="width: 100%"
      />
    </el-form-item>
    <template #footer>
      <span class="dialog-footer">
        <el-button @click="transferDialog = false">{{ "取消" }}</el-button>
        <el-button type="primary" @click="transferCert()">{{
          "确定"
        }}</el-button>
      </span>
    </template>
  </el-dialog>
  <OrderAction
    v-model:visible="action.visible"
    :actionType="action.type"
    :orderId="action.id"
    @success="get(true)"
  />
</template>

<script setup lang="ts">
import { useNow } from "@vueuse/core";
import { ElMessageBox } from "element-plus";
import { canRevokeOrderCancellation } from "@shared/utils/orderCancellation";
import {
  canRegainOrderAccess,
  REGAIN_ACCESS_CONFIRM_MESSAGE,
  REGAIN_ACCESS_CONFIRM_TITLE,
  REGAIN_ACCESS_SUCCESS_MESSAGE
} from "@shared/utils/orderRegainAccess";
import { ref, inject, reactive, computed } from "vue";
import { buildUUID } from "@pureadmin/utils";
import router from "@/router";
import * as OrderApi from "@/api/order";
import { message } from "@shared/utils";
import { useOrderAction } from "@/views/order/action";
import OrderAction from "@/views/order/action.vue";
import { useMultiTagsStoreHook } from "@/store/modules/multiTags";
import { useRoute } from "vue-router";
import { useDetail } from "@/views/order/detail";
import ReRemoteSelect from "@shared/components/ReRemoteSelect";
import dayjs from "dayjs";
import {
  cancellationMessage,
  confirmOrderAction,
  confirmOrderCancellation,
  archiveMessage
} from "@shared/utils/orderConfirmation";

const now = useNow({ interval: 1000 });

const props = withDefaults(
  defineProps<{ placement?: "toolbar" | "send" | "transfer" | "commit" }>(),
  { placement: "toolbar" }
);

const { toDetail } = useDetail();
const route = useRoute();
const currentPath = route.path;
const params = route.params;

const order = inject("order") as any;
const sync = inject("sync") as Function;
const get = inject("get") as Function;

const status = computed(() => order.latest_cert?.status);
const allowCancel = computed(
  () =>
    ["unpaid", "pending"].includes(status.value) ||
    (["processing", "approving", "active"].includes(status.value) &&
      dayjs().diff(dayjs(order.created_at), "seconds") <=
        86400 * order.product.refund_period)
);
const supportsActions = computed(() =>
  ["ssl", "smime"].includes(order.product.product_type)
);
const withinPeriod = computed(
  () => !!order.period_till && dayjs(order.period_till).isAfter(dayjs())
);
const canReissue = computed(
  () =>
    supportsActions.value &&
    !!order.product.reissue &&
    withinPeriod.value &&
    ["active", "expired"].includes(status.value)
);
const canRenew = computed(
  () =>
    supportsActions.value &&
    !!order.product.renew &&
    !!order.product.status &&
    status.value === "active" &&
    withinPeriod.value &&
    dayjs(order.period_till).diff(dayjs(), "day") <= 30
);

const canRegainAccess = computed(() => canRegainOrderAccess(order));
const regainingAccess = ref(false);
const regainAccess = async () => {
  if (regainingAccess.value || !canRegainAccess.value) return;
  try {
    await ElMessageBox.confirm(
      REGAIN_ACCESS_CONFIRM_MESSAGE,
      REGAIN_ACCESS_CONFIRM_TITLE,
      {
        confirmButtonText: "确认申请",
        cancelButtonText: "取消",
        type: "warning"
      }
    );
  } catch {
    return;
  }
  regainingAccess.value = true;
  try {
    const res = await OrderApi.regainAccess(order.id);
    message(res.msg || REGAIN_ACCESS_SUCCESS_MESSAGE, { type: "success" });
  } finally {
    regainingAccess.value = false;
  }
};

// 打开操作抽屉
const { action, openAction } = useOrderAction();

const email = ref(order?.user?.email);
const sendEmailDialog = ref(false);
const send = () => {
  OrderApi.sendActive(order.id, email.value).then(() => {
    sendEmailDialog.value = false;
    message("发送成功", { type: "success" });
  });
};
const commit = () => {
  OrderApi.commit(order.id).then(() => {
    message("提交成功", { type: "success" });
    get();
  });
};
const commitCancel = async () => {
  const previousStatus = status.value;
  const confirmed = await confirmOrderCancellation(
    [previousStatus],
    cancellationMessage(order),
    () => OrderApi.commitCancel(order.id)
  );
  if (!confirmed) return;
  message(
    ["unpaid", "pending"].includes(previousStatus)
      ? "取消成功"
      : "取消申请已提交",
    { type: "success" }
  );
  if (previousStatus === "unpaid") {
    useMultiTagsStoreHook().handleTags("splice", currentPath);
    // 如果参数是多个id 则去除当前id再打开新的详情
    let ids = params.ids.toString().split(",");
    if (ids.length > 1) {
      // 从ids中去除当前id
      ids = ids.filter(id => id !== order.id.toString());
      toDetail({ ids: ids.join(",") }, "params");
    } else {
      router.push({ name: "Order" });
    }
  } else {
    OrderApi.show(order.id).then(res => {
      res.data.sync = buildUUID();
      Object.assign(order, reactive(res.data));
    });
  }
};

const archive = async () => {
  if (
    await confirmOrderAction("archive", archiveMessage, () =>
      OrderApi.archive(order.id)
    )
  ) {
    message("归档成功", { type: "success" });
    get(true);
  }
};

const revokingArchive = ref(false);
const revokeArchive = async () => {
  if (revokingArchive.value) return;
  revokingArchive.value = true;
  try {
    await OrderApi.revokeArchive(order.id);
    message("已撤销归档，正在同步订单状态；自动续费和自动重签仍保持关闭", {
      type: "success"
    });
    await get(true);
  } finally {
    revokingArchive.value = false;
  }
};

const transferUserId = ref("");
const transferDialog = ref(false);
const transferCert = () => {
  if (!transferUserId.value) {
    message("请选择用户", { type: "error" });
    return;
  }
  OrderApi.transfer({
    order_id: order.id,
    user_id: transferUserId.value
  }).then(() => {
    message("过户成功", { type: "success" });
    get();
    transferDialog.value = false;
  });
};
const revokeCancel = async () => {
  await OrderApi.revokeCancel(order.id);
  message("撤回取消成功，正在同步订单状态", { type: "success" });
  get(true);
};
const retryingCancel = ref(false);
const retryCancel = async () => {
  if (retryingCancel.value) return;
  retryingCancel.value = true;
  try {
    await OrderApi.retryCancel(order.id);
    message("取消任务已重新提交", { type: "success" });
    await get(true);
  } finally {
    retryingCancel.value = false;
  }
};
</script>

<style scoped lang="scss">
.order-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  justify-content: flex-end;
  transform: translateY(2px);

  .el-button {
    margin: 0;
  }

  .order-actions-divider {
    height: 16px;
    margin: 0 2px;
  }
}
</style>
