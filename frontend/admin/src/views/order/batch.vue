<template>
  <div class="batch-buttons">
    <el-button
      v-if="canDownload()"
      type="primary"
      size="small"
      class="ml-2"
      @click="download()"
    >
      下载证书
    </el-button>
    <el-button
      v-if="canView()"
      type="primary"
      size="small"
      class="ml-2"
      @click="view()"
    >
      查看订单
    </el-button>
    <el-button
      v-if="canCopy()"
      type="primary"
      size="small"
      class="ml-2"
      @click="copy()"
    >
      复制解析
    </el-button>
    <el-button
      v-if="canPay()"
      type="primary"
      size="small"
      class="ml-2"
      @click="pay()"
    >
      支付订单
    </el-button>
    <el-button
      v-if="canCommit()"
      type="primary"
      size="small"
      class="ml-2"
      @click="commit()"
    >
      提交订单
    </el-button>
    <el-button
      v-if="canRevalidate()"
      type="primary"
      size="small"
      class="ml-2"
      @click="revalidate()"
    >
      重新验证
    </el-button>
    <el-button
      v-if="canSync()"
      type="primary"
      size="small"
      class="ml-2"
      @click="sync()"
    >
      同步订单
    </el-button>
    <el-button
      v-if="canReissue()"
      type="warning"
      size="small"
      class="ml-2"
      @click="reissue()"
    >
      批量重签
    </el-button>
    <el-dropdown v-if="canDeploy()" class="ml-2" @command="deploy">
      <el-button type="primary" size="small">批量部署</el-button>
      <template #dropdown>
        <el-dropdown-menu>
          <el-dropdown-item command="bt">宝塔面板</el-dropdown-item>
          <el-dropdown-item command="nginx">Nginx / Apache</el-dropdown-item>
          <el-dropdown-item command="iis">IIS</el-dropdown-item>
        </el-dropdown-menu>
      </template>
    </el-dropdown>
    <el-button
      v-if="canCommitCancel()"
      type="danger"
      size="small"
      class="ml-2"
      @click="confirmBatchCancel()"
    >
      取消订单
    </el-button>
    <el-button
      v-if="canBatchRevokeOrderCancellation(getSelectedRows(), now.getTime())"
      type="warning"
      size="small"
      class="ml-2"
      @click="revokeCancel()"
      >批量撤回取消</el-button
    >
  </div>
</template>

<script setup lang="ts">
import { h } from "vue";
import { useNow } from "@vueuse/core";
import {
  BATCH_REISSUE_CONFIRM_MESSAGE,
  batchReissueFailureLines,
  canBatchReissueOrder,
  type BatchReissueResult
} from "@shared/utils/orderReissue";
import { get as getRootDomain } from "psl";
import {
  formatDnsRecords,
  orderDcvRows,
  orderDnsRecords
} from "@shared/utils/dcv";
import {
  canRevokeOrderCancellation,
  canBatchRevokeOrderCancellation
} from "@shared/utils/orderCancellation";
import { ElMessageBox } from "element-plus";
import { message } from "@shared/utils";
import * as OrderApi from "@/api/order";
import { useDetail } from "./detail";
import dayjs from "dayjs";
import { confirmOrderCancellation } from "@shared/utils/orderConfirmation";

const now = useNow({ interval: 1000 });

const { toDetail } = useDetail();

// 定义props和emits
const props = defineProps<{
  selectedRows: any[];
  tableRef: any;
}>();

const emit = defineEmits<{
  (e: "refresh"): void;
}>();

// 获取选中的行数据
const getSelectedRows = () => {
  return props.selectedRows || [];
};

// 获取选中的IDs
const getSelectionIds = () => {
  return getSelectedRows().map(row => row.id);
};

// 判断按钮是否显示的方法
const canDownload = () => {
  return getSelectedRows().some(row => row.latest_cert?.status === "active");
};

const canView = () => {
  return getSelectedRows().length > 0;
};

const recordsToCopy = (row: any) =>
  ["unpaid", "pending", "processing"].includes(row.latest_cert?.status)
    ? orderDnsRecords(orderDcvRows(row.latest_cert, row.product, getRootDomain))
    : [];

const canCopy = () =>
  getSelectedRows().some(row => recordsToCopy(row).length > 0);

const canPay = () => {
  return getSelectedRows().some(row => row.latest_cert?.status === "unpaid");
};

const canCommit = () => {
  return getSelectedRows().some(row => row.latest_cert?.status === "pending");
};

const canRevalidate = () => {
  return getSelectedRows().some(
    row =>
      row.latest_cert?.status === "processing" &&
      row.latest_cert?.domain_verify_status != 2
  );
};

const canSync = () => {
  return getSelectedRows().some(row =>
    ["processing", "active", "approving"].includes(row.latest_cert?.status)
  );
};

const canReissue = () =>
  getSelectedRows().some(row => canBatchReissueOrder(row));

const canDeploy = () => {
  return getSelectedRows().some(
    row =>
      row.latest_cert?.status === "active" &&
      row.product?.product_type === "ssl"
  );
};

const canCommitCancel = () => {
  return getSelectedRows().some(row => {
    if (["unpaid", "pending"].includes(row.latest_cert?.status)) {
      return true;
    }
    return (
      ["processing", "approving", "active"].includes(row.latest_cert?.status) &&
      dayjs().diff(dayjs(row.created_at), "seconds") <
        row.product.refund_period * 86400
    );
  });
};

const download = () => {
  props.tableRef.clearSelection();

  const filteredIds: number[] = [];

  getSelectedRows().forEach(row => {
    if (row.latest_cert.status == "active") {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个已签发证书", {
      type: "error"
    });
    return;
  }

  OrderApi.download(filteredIds.toString());
};

const view = () => {
  const ids = getSelectionIds();
  toDetail({ ids: ids.join(",") }, "params");
};

const copy = () => {
  const filteredIds: number[] = [];

  const rows = [...getSelectedRows()];
  props.tableRef.clearSelection();

  rows.forEach(row => {
    if (recordsToCopy(row).length) {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个符合要求的证书 1.未签发 2.使用解析验证", {
      type: "error"
    });
    return;
  }

  OrderApi.batchShow(filteredIds)
    .then(res => {
      const copied = formatDnsRecords(res.data.flatMap(recordsToCopy));
      if (!copied) {
        message("暂无可复制的解析记录", { type: "warning" });
        return;
      }
      navigator.clipboard
        .writeText(copied)
        .then(() => {
          message("复制成功", {
            type: "success"
          });
        })
        .catch(() => {
          message("复制失败", {
            type: "error"
          });
        });
    })
    .catch(() => {
      message("复制失败", {
        type: "error"
      });
    });
};

const deploy = (type: string) => {
  const filteredIds: number[] = [];

  props.tableRef.clearSelection();

  getSelectedRows().forEach(row => {
    if (
      row.latest_cert.status === "active" &&
      row.product?.product_type === "ssl"
    ) {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个已签发的 SSL 证书", { type: "error" });
    return;
  }

  OrderApi.deployCommands(filteredIds.join(",")).then(res => {
    if (res.code === 1) {
      const cmd =
        type === "iis"
          ? res.data.iis_deploy
          : type === "bt"
            ? res.data.bt_deploy
            : res.data.deploy;
      navigator.clipboard
        .writeText(cmd)
        .then(() => {
          message("部署命令已复制", { type: "success" });
        })
        .catch(() => {
          message("复制失败", { type: "error" });
        });
    }
  });
};

const pay = () => {
  const filteredIds: number[] = [];

  props.tableRef.clearSelection();

  getSelectedRows().forEach(row => {
    if (row.latest_cert.status == "unpaid") {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个未支付的订单", {
      type: "error"
    });
    return;
  }

  OrderApi.batchPay(filteredIds).then(() => {
    message("支付成功", {
      type: "success"
    });
    emit("refresh");
  });
};

const commit = () => {
  const filteredIds: number[] = [];

  props.tableRef.clearSelection();

  getSelectedRows().forEach(row => {
    if (row.latest_cert.status == "pending") {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个待提交的订单", {
      type: "error"
    });
    return;
  }

  OrderApi.batchCommit(filteredIds.toString()).then(() => {
    message("提交成功", {
      type: "success"
    });
    emit("refresh");
  });
};

const revalidate = () => {
  const filteredIds: number[] = [];

  props.tableRef.clearSelection();

  getSelectedRows().forEach(row => {
    if (
      row.latest_cert.status == "processing" &&
      row.latest_cert?.domain_verify_status != 2
    ) {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message(
      "请至少选择一个符合要求的证书 1.状态是处理中 2.所有域名尚未完成验证",
      {
        type: "error"
      }
    );
    return;
  }

  OrderApi.batchRevalidate(filteredIds.toString()).then(() => {
    message("开始验证，请等待几分钟后刷新页面查看结果", {
      type: "success"
    });
    emit("refresh");
  });
};

const sync = () => {
  const filteredIds: number[] = [];

  props.tableRef.clearSelection();

  getSelectedRows().forEach(row => {
    if (
      ["processing", "active", "approving"].includes(row.latest_cert.status)
    ) {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个待验证、已签发或待审核的证书", {
      type: "error"
    });
    return;
  }

  OrderApi.batchSync(filteredIds.toString()).then(() => {
    message("同步成功", {
      type: "success"
    });
    emit("refresh");
  });
};

const confirmBatchCancel = () => commitCancel();

const reissue = async () => {
  const rows = [...getSelectedRows()];
  const filteredIds: number[] = [];

  props.tableRef.clearSelection();

  rows.forEach(row => {
    if (canBatchReissueOrder(row)) {
      filteredIds.push(row.id);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message("请至少选择一个未到期且已签发或已过期的 SSL 证书", {
      type: "error"
    });
    return;
  }

  let res: { data?: BatchReissueResult } | undefined;
  let submitting = false;
  try {
    await ElMessageBox.confirm(
      BATCH_REISSUE_CONFIRM_MESSAGE,
      `批量重签（${filteredIds.length} 个订单）`,
      {
        type: "warning",
        confirmButtonText: "确认重签",
        cancelButtonText: "取消",
        beforeClose: async (action, instance, done) => {
          if (submitting) return;
          if (action !== "confirm") {
            done();
            return;
          }
          submitting = true;
          instance.confirmButtonLoading = true;
          try {
            res = await OrderApi.batchReissue(filteredIds);
            instance.action = "confirm";
            done();
          } catch {
            // HTTP 拦截器已提示错误，关闭确认弹窗避免卡死
            instance.action = "cancel";
            done();
          } finally {
            submitting = false;
            instance.confirmButtonLoading = false;
          }
        }
      }
    );
  } catch {
    return;
  }

  emit("refresh");
  const failureLines = batchReissueFailureLines(res?.data);
  if (failureLines.length) {
    ElMessageBox.alert(
      h(
        "div",
        failureLines.map(line => h("p", { style: "margin: 0 0 4px" }, line))
      ),
      "部分订单重签失败",
      { type: "warning" }
    ).catch(() => {});
    return;
  }
  message("重签成功，请确认验证就绪后提交订单", { type: "success" });
};

const commitCancel = async () => {
  const filteredIds: number[] = [];
  const statuses: string[] = [];

  props.tableRef.clearSelection();

  getSelectedRows().forEach(row => {
    if (
      ["unpaid", "pending"].includes(row.latest_cert.status) ||
      (["processing", "approving", "active"].includes(row.latest_cert.status) &&
        dayjs().diff(dayjs(row.created_at), "seconds") <
          row.product.refund_period * 86400)
    ) {
      filteredIds.push(row.id);
      statuses.push(row.latest_cert.status);
      props.tableRef.toggleRowSelection(row);
    }
  });

  if (!filteredIds.length) {
    message(
      "只有待支付、待提交、待验证、待审核、已签发并在退款期限内的订单可以取消",
      {
        type: "error"
      }
    );
    return;
  }

  if (
    await confirmOrderCancellation(
      statuses,
      "将取消选中的可取消订单：未支付申请删除，待提交申请按规则退款；已提交上游的订单立即提交取消处理，成功后按规则退款，证书可能失效。仍在取消中且证书最后更新满1分钟时可撤回。",
      () => OrderApi.batchCommitCancel(filteredIds.toString())
    )
  ) {
    message("取消申请已提交", {
      type: "success"
    });
    emit("refresh");
  }
};
const revokeCancel = async () => {
  const rows = getSelectedRows();
  if (!canBatchRevokeOrderCancellation(rows)) return;
  const ids = rows
    .filter(row => canRevokeOrderCancellation(row))
    .map(row => row.id);
  await OrderApi.batchRevokeCancel(ids.join(","));
  message("批量撤回取消成功，正在同步订单状态", { type: "success" });
  emit("refresh");
};
</script>
<style scoped lang="scss">
.batch-buttons {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.ml-2 {
  margin-left: 8px;
}
</style>
