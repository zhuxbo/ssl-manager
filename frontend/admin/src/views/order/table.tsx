import { ref } from "vue";
import { get as getRootDomain } from "psl";
import {
  formatDnsRecords,
  orderDcvRows,
  orderDnsRecords
} from "@shared/utils/dcv";
import dayjs from "dayjs";
import { DocumentCopy } from "@element-plus/icons-vue";
import { message } from "@shared/utils";
import {
  channel,
  channelType,
  action,
  actionType,
  status,
  statusType
} from "./dictionary";
import { periodLabels } from "@/views/system/dictionary";
import { createUsernameRenderer } from "@/views/system/username";

const expiryColor = (date: string | null) => {
  if (!date) return "";
  const diff = dayjs(date).diff(dayjs(), "day");
  if (diff < 0) return "color: var(--el-color-danger)";
  if (diff < 15) return "color: var(--el-color-warning)";
  return "";
};

export function useOrderTable() {
  const tableRef = ref();
  const selectedIds = ref([]);
  const selectedRows = ref([]);

  const handleSelectionChange = val => {
    selectedIds.value = val.map(v => v.id);
    selectedRows.value = val;
    // 每次选择后重置表格高度
    tableRef.value.setAdaptive();
  };

  const handleCancelSelection = () => {
    selectedIds.value = [];
    tableRef.value.getTableRef().clearSelection();
  };

  const copyDnsRecords = (records: ReturnType<typeof orderDnsRecords>) => {
    navigator.clipboard
      .writeText(formatDnsRecords(records))
      .then(() => {
        message("解析记录已复制到剪贴板", { type: "success" });
      })
      .catch(() => message("复制失败，请手动复制", { type: "error" }));
  };

  const tableColumns: TableColumnList = [
    {
      label: "勾选列",
      type: "selection",
      reserveSelection: true
    },
    {
      label: "ID",
      prop: "id",
      minWidth: 120
    },
    {
      label: "用户名",
      prop: "user.username",
      minWidth: 120,
      cellRenderer: createUsernameRenderer("user.username")
    },
    {
      label: "通用名称",
      prop: "latest_cert.common_name",
      minWidth: 200,
      cellRenderer: ({ row }) => {
        const productName = row.product?.name || "-";
        const commonName = row.latest_cert?.common_name;
        const records = ["unpaid", "pending", "processing"].includes(
          row.latest_cert?.status
        )
          ? orderDnsRecords(
              orderDcvRows(row.latest_cert, row.product, getRootDomain)
            )
          : [];
        return (
          <div class="flex flex-col">
            <div class="flex items-center gap-1">
              <span>{commonName || "-"}</span>
              {records.length > 0 && (
                <el-button
                  link
                  size="small"
                  onClick={(e: { stopPropagation: () => void }) => {
                    e.stopPropagation();
                    copyDnsRecords(records);
                  }}
                  class="p-0! m-0! bg-transparent! border-none! shadow-none! text-gray-500 hover:text-blue-500"
                >
                  <el-icon size="14">
                    <DocumentCopy />
                  </el-icon>
                </el-button>
              )}
            </div>
            <span class="text-xs text-gray-400">{productName}</span>
          </div>
        );
      }
    },
    {
      label: "周期",
      prop: "period",
      minWidth: 100,
      cellRenderer: ({ row }) => (
        <div class="flex flex-col">
          <span>{periodLabels[row.period] || "-"}</span>
          <span class="text-xs text-gray-400">¥{row.amount}</span>
        </div>
      )
    },
    {
      label: "渠道",
      prop: "latest_cert.channel",
      minWidth: 80,
      cellRenderer: ({ row }) => (
        <el-tag type={channelType[row.latest_cert.channel]}>
          {channel[row.latest_cert.channel]}
        </el-tag>
      )
    },
    {
      label: "操作",
      prop: "latest_cert.action",
      minWidth: 80,
      cellRenderer: ({ row }) => (
        <el-tag type={actionType[row.latest_cert.action]}>
          {action[row.latest_cert.action]}
        </el-tag>
      )
    },
    {
      label: "状态",
      prop: "latest_cert.status",
      minWidth: 80,
      cellRenderer: ({ row }) => (
        <el-tag type={statusType[row.latest_cert.status] || "info"}>
          {status[row.latest_cert.status]}
        </el-tag>
      )
    },
    {
      label: "订单周期",
      prop: "period_till",
      minWidth: 170,
      sortable: "custom",
      cellRenderer: ({ row }) => {
        const from = row.period_from
          ? dayjs(row.period_from).format("YYYY-MM-DD HH:mm:ss")
          : row.created_at
            ? dayjs(row.created_at).format("YYYY-MM-DD HH:mm:ss")
            : "-";
        const till = row.period_till
          ? dayjs(row.period_till).format("YYYY-MM-DD HH:mm:ss")
          : "-";
        return (
          <div class="flex flex-col">
            <span style={expiryColor(row.period_till)}>{till}</span>
            <span class="text-xs text-gray-400">{from}</span>
          </div>
        );
      }
    },
    {
      label: "证书周期",
      prop: "expires_at",
      minWidth: 170,
      sortable: "custom",
      cellRenderer: ({ row }) => {
        const issued = row.latest_cert?.issued_at
          ? dayjs(row.latest_cert.issued_at).format("YYYY-MM-DD HH:mm:ss")
          : "-";
        const expires = row.latest_cert?.expires_at
          ? dayjs(row.latest_cert.expires_at).format("YYYY-MM-DD HH:mm:ss")
          : "-";
        return (
          <div class="flex flex-col">
            <span style={expiryColor(row.latest_cert?.expires_at)}>
              {expires}
            </span>
            <span class="text-xs text-gray-400">{issued}</span>
          </div>
        );
      }
    },
    {
      label: "操作",
      fixed: "right",
      width: 140,
      slot: "operation"
    }
  ];

  const handleRowClick = (row: any, _column: any, event: any) => {
    // 通过事件目标判断是否点击了按钮
    const target = event.target as HTMLElement;
    if (
      target.tagName === "BUTTON" ||
      target.closest("button") ||
      target.closest(".el-button")
    ) {
      return;
    }
    // 切换当前行的选中状态
    tableRef.value?.getTableRef().toggleRowSelection(row);
  };

  return {
    tableRef,
    selectedIds,
    selectedRows,
    tableColumns,
    handleSelectionChange,
    handleCancelSelection,
    handleRowClick
  };
}
