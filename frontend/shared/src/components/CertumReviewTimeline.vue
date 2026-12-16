<template>
  <section
    v-if="error || groups.length || health?.isolated || health?.waiting"
    class="review-timeline"
    aria-label="审核事件"
  >
    <h3>审核事件</h3>
    <p v-if="admin && (health?.isolated || health?.waiting)">
      已隔离 {{ health.isolated }} 条，待关联 {{ health.waiting }} 条。
    </p>
    <details
      v-for="[reference, application] in groups"
      :key="reference"
      :open="application[0].current"
    >
      <summary>
        {{ reviewGroupTitle(application, earliestTimes[reference]) }}
      </summary>
      <ul class="review-events">
        <li v-for="event in application" :key="event.event_id">
          <div class="review-event-header">
            <strong>{{ event.label ?? reviewEventLabels[event.type] }}</strong>
            <span v-if="event.state">{{ states[event.state] }}</span>
            <time :datetime="event.time">
              {{ new Date(event.time).toLocaleString() }}
            </time>
            <span v-if="event.historical">历史补录</span>
          </div>
          <p class="review-text">{{ event.customer_text }}</p>
          <ul v-if="admin && event.channels?.length" class="review-channels">
            <li v-for="channel in event.channels" :key="channel.channel">
              {{ channel.channel === "mail" ? "邮件" : "回调" }} ·
              {{ channelStatusLabel(channel.status) }}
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
import {
  channelStatusLabel,
  groupCertumReviews,
  reviewEventLabels,
  reviewGroupTitle
} from "./certumReviewGroups";

const props = defineProps<{
  orderId: string | number;
  certId?: string | number;
  syncKey?: string | number;
  admin?: boolean;
}>();

const states = {
  superseded: "已替代",
  resolved: "已解决",
  retracted: "已撤回"
};

interface ReviewHealth {
  isolated: number;
  waiting: number;
}

interface ReviewEvent {
  event_id: string;
  application_ref: string;
  current: boolean;
  type: keyof typeof reviewEventLabels;
  label?: string;
  state?: keyof typeof states | null;
  time: string;
  customer_text: string;
  historical: boolean;
  channels?: { channel: string; status: string }[];
}

interface ReviewPage {
  code: number;
  data: {
    items: ReviewEvent[];
    application_earliest_times?: Record<string, string>;
    next_after: number | null;
    health?: ReviewHealth;
  };
}

const events = ref<ReviewEvent[]>([]);
const earliestTimes = ref<Record<string, string>>({});
const nextAfter = ref<number | null>(null);
const health = ref<ReviewHealth>();
const loading = ref(false);
const error = ref(false);
let generation = 0;

const groups = computed(() => groupCertumReviews(events.value));

async function load(after: number | null, replace = false) {
  const request = ++generation;
  loading.value = true;
  error.value = false;
  try {
    const result = await http.get<ReviewPage, { after: number }>(
      `/order/certum-review-timeline/${props.orderId}`,
      { params: { after: after ?? 0 } }
    );
    if (generation !== request) return;
    if (result?.code === 1) {
      health.value = result.data.health;
      if (replace) {
        earliestTimes.value = result.data.application_earliest_times
          ? { ...result.data.application_earliest_times }
          : {};
        events.value = [...result.data.items];
      } else {
        if (result.data.application_earliest_times) {
          Object.assign(
            earliestTimes.value,
            result.data.application_earliest_times
          );
        }
        events.value.push(...result.data.items);
      }
      nextAfter.value = result.data.next_after;
    } else {
      error.value = true;
    }
  } catch {
    if (generation === request) error.value = true;
  } finally {
    if (generation === request) loading.value = false;
  }
}

watch(
  () => [props.orderId, props.certId, props.syncKey],
  ([orderId, certId], oldValue) => {
    const sameTarget =
      oldValue !== undefined &&
      oldValue[0] === orderId &&
      oldValue[1] === certId;
    if (!sameTarget) {
      events.value = [];
      earliestTimes.value = {};
      health.value = undefined;
      nextAfter.value = null;
    }
    void load(null, sameTarget);
  },
  { immediate: true }
);
</script>

<style scoped>
.review-timeline {
  margin-block: 16px;
  font-size: var(--el-font-size-base);
  line-height: 1.6;
  color: var(--el-text-color-regular);
  overflow-wrap: anywhere;
}

.review-timeline h3 {
  margin: 0 0 8px;
  font-size: inherit;
  font-weight: 600;
}

.review-timeline summary {
  width: fit-content;
  cursor: pointer;
}

.review-timeline details + details {
  margin-top: 8px;
}

.review-events {
  display: grid;
  gap: 12px;
  padding: 0 0 0 16px;
  margin: 8px 0 0;
  list-style: none;
}

.review-event-header {
  display: flex;
  flex-wrap: wrap;
  column-gap: 8px;
  align-items: baseline;
}

.review-event-header span,
.review-event-header time,
.review-channels {
  font-size: var(--el-font-size-small);
  color: var(--el-text-color-secondary);
}

.review-channels {
  display: flex;
  flex-wrap: wrap;
  column-gap: 12px;
  padding: 0;
  margin: 4px 0 0;
  list-style: none;
}

.review-timeline .review-text {
  margin: 4px 0 0;
  white-space: pre-wrap;
}
</style>
