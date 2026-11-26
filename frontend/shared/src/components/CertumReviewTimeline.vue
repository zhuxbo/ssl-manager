<template>
  <section v-if="groups.length" class="review-timeline" aria-label="审核事件">
    <h3>审核事件</h3>
    <details v-for="[reference, application] in groups" :key="reference" open>
      <summary>
        {{ application[0].current ? "当前申请" : "历史申请" }}
        <small>{{ reference }}</small>
      </summary>
      <ul>
        <li v-for="event in application" :key="event.event_id">
          <strong>{{ labels[event.type] }}</strong>
          <time :datetime="event.time">
            {{ new Date(event.time).toLocaleString() }}
          </time>
          <span v-if="event.historical">（历史补录）</span>
          <p>{{ event.customer_text }}</p>
          <ul v-if="admin && event.channels?.length">
            <li v-for="channel in event.channels" :key="channel.channel">
              {{ channel.channel === "mail" ? "邮件" : "回调" }} ·
              {{ channel.status }}
            </li>
          </ul>
        </li>
      </ul>
    </details>
    <p v-if="error">审核历史暂时无法读取，请重试。</p>
    <el-button
      v-if="nextAfter !== null"
      size="small"
      :loading="loading"
      @click="load(nextAfter)"
    >
      加载更多
    </el-button>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { http } from "../utils";
import { groupCertumReviews } from "./certumReviewGroups";

const props = defineProps<{
  orderId: string | number;
  certId?: string | number;
  admin?: boolean;
}>();

const labels = {
  accepted: "已受理",
  supplement_required: "要求补件",
  supplement_resolved: "已解除补件要求",
  rejected: "申请已拒绝",
  retracted: "审核通知已撤回"
};

interface ReviewEvent {
  event_id: string;
  application_ref: string;
  current: boolean;
  type: keyof typeof labels;
  time: string;
  customer_text: string;
  historical: boolean;
  channels?: { channel: string; status: string }[];
}

interface ReviewPage {
  code: number;
  data: { items: ReviewEvent[]; next_after: number | null };
}

const events = ref<ReviewEvent[]>([]);
const nextAfter = ref<number | null>(null);
const loading = ref(false);
const error = ref(false);
let generation = 0;

const groups = computed(() => groupCertumReviews(events.value));

async function load(after: number | null) {
  const request = ++generation;
  loading.value = true;
  error.value = false;
  try {
    const result = await http.get<ReviewPage, { after: number }>(
      `/order/certum-review-timeline/${props.orderId}`,
      { params: { after: after ?? 0 } }
    );
    if (generation === request && result?.code === 1) {
      events.value.push(...result.data.items);
      nextAfter.value = result.data.next_after;
    }
  } catch {
    if (generation === request) error.value = true;
  } finally {
    if (generation === request) loading.value = false;
  }
}

watch(
  () => [props.orderId, props.certId],
  () => {
    events.value = [];
    nextAfter.value = null;
    void load(null);
  },
  { immediate: true }
);
</script>

<style scoped>
.review-timeline {
  margin-top: 16px;
  overflow-wrap: anywhere;
}
.review-timeline time,
.review-timeline small {
  margin-left: 8px;
  color: var(--el-text-color-secondary);
}
</style>
