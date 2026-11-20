<template>
  <div v-if="groups.length">
    <div v-for="[key, group] in groups" :key="key" class="dns-record-group">
      <el-form-item label="主机记录：" label-width="82px">
        <div class="dns-record-hosts">
          <el-input
            v-for="record in group"
            :key="record.owner"
            :model-value="record.host"
            spellcheck="false"
          >
            <template #suffix>
              <slot name="copy" :value="record.host" />
            </template>
            <template v-if="record.host !== record.owner" #append
              >.{{ record.zone }}</template
            >
          </el-input>
        </div>
      </el-form-item>
      <el-form-item label="解析类型：" label-width="82px">
        <el-input :model-value="group[0].type" disabled style="width: 73px" />
      </el-form-item>
      <el-form-item label="记录值：" label-width="82px">
        <el-input :model-value="group[0].value" spellcheck="false">
          <template #suffix>
            <slot name="copy" :value="group[0].value" />
          </template>
        </el-input>
      </el-form-item>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue";
import type { DnsRecord } from "../utils/dcv";

const props = defineProps<{ records: DnsRecord[] }>();

const groups = computed(() => {
  const byTypeAndValue = new Map<string, DnsRecord[]>();
  for (const record of props.records) {
    const key = `${record.type}:${record.value}`;
    const group = byTypeAndValue.get(key);
    if (group) group.push(record);
    else byTypeAndValue.set(key, [record]);
  }
  return [...byTypeAndValue];
});
</script>

<style scoped>
.dns-record-group {
  margin-top: 18px;
}

.dns-record-hosts {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
}
</style>
