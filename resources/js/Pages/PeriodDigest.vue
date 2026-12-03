<script setup>
import { ref, watch, computed } from "vue";
import BenchTable from "./BenchTable.vue";
import { ChevronLeft, ChevronRight } from "lucide-vue-next";

const props = defineProps({ today: String, version: String, projects: Array });
defineEmits(["project","task"]);
const params = new URLSearchParams(location.search);
const initialPeriod = params.get("period");
const period = ref(["month", "week", "day"].includes(initialPeriod) ? initialPeriod : "week");
const initialDate = params.get("date") || "";
const date = ref(/^\d{4}-\d{2}-\d{2}$/.test(initialDate) && !Number.isNaN(Date.parse(initialDate)) ? initialDate : props.today);
watch([period, date], ([unit, anchor]) => {
    const url = new URL(location.href);
    url.searchParams.set("period", unit);
    url.searchParams.set("date", anchor);
    history.replaceState(history.state, "", url);
});
const digest = ref(null);
const error = ref("");
const pending = ref(false);
const selectedGroup = ref(null), workView = ref(false);
const workRows = computed(() => (digest.value?.work || []).map(row=>({...row,project:names.value.get(row.project_id)})));
const periods = { month: "月", week: "周", day: "日" };
const names = computed(() => new Map(props.projects.map(p => [p.id, p.name])));
const groupRows = computed(() => (digest.value?.groups || []).map(g => ({...g,id:g.project_id,name:names.value.get(Number(g.project_id)),day:g.topics[0]?.day,
    overview:g.count>3 ? g.themes.slice(0,3).map(t=>t.name+' '+t.count+' · '+t.example).join(' / ') : g.topics[0]?.topic+' · '+g.topics[0]?.detail })));
const records = computed(() => (groupRows.value.find(g=>g.id===selectedGroup.value)?.topics || []).map((t,id)=>({...t,id,location:t.file?t.source+'/'+t.file+' · '+t.line:t.source})));
watch([period, date, () => props.version], async ([unit, anchor], old, cleanup) => {
    if (!anchor) return;
    const abort = new AbortController();
    cleanup(() => abort.abort());
    if (old[0] !== unit || old[1] !== anchor) {
        digest.value = null;
        selectedGroup.value = null;
    }
    pending.value = true;
    error.value = "";
    try {
        const query = new URLSearchParams({ period: unit, date: anchor });
        const response = await fetch("/knowledge/digest?" + query, { headers: { Accept: "application/json" }, signal: abort.signal });
        if (!response.ok) throw Error("暂时无法读取项目简报。");
        const data = await response.json();
        if (!abort.signal.aborted) digest.value = data;
    } catch (e) {
        if (!abort.signal.aborted) error.value = e.message;
    } finally {
        if (!abort.signal.aborted) pending.value = false;
    }
}, { immediate: true });
</script>
<template>
    <section class="card digest" aria-label="项目简报">
        <div class="cardhead">
            <h2>项目简报</h2>
            <div class="period-switch" aria-label="汇总周期">
                <button v-for="(label, unit) in periods" :key="unit" :aria-pressed="period === unit" @click="period = unit">{{ label }}</button>
            </div>
        </div>
        <div class="period-controls">
            <button class="icon" aria-label="上一期" :disabled="!digest" @click="date = digest.previous"><ChevronLeft :size="17" /></button>
            <strong v-if="digest">{{ digest.start }}<template v-if="digest.end !== digest.start"> 至 {{ digest.end }}</template></strong>
            <button class="icon" aria-label="下一期" :disabled="!digest" @click="date = digest.next"><ChevronRight :size="17" /></button>
            <input type="date" aria-label="跳转到日期" :value="date" @change="date = $event.target.value || today" />
            <button class="textbtn" @click="date = today">本{{ periods[period] }}</button>
        </div>
        <p v-if="error" class="alert" role="alert">{{ error }}</p>
        <p v-if="pending && !digest" class="empty">正在读取简报…</p>
        <template v-if="digest">
            <div class="period-switch report-tabs"><button :aria-pressed="!workView" @click="workView=false">项目进展</button><button :aria-pressed="workView" @click="workView=true">交付与安排 · {{workRows.length}}</button></div>
            <BenchTable v-if="workView" :rows="workRows" :columns="[['title','任务'],['project','项目'],['reason','进展'],['date','日期']]" initial-sort="date" search-label="搜索交付、阻塞或下期安排"><template #title="{row}"><button class="row-link" @click="$emit('task',row.task_id)">{{row.title}}</button></template></BenchTable>
            <template v-else><div v-if="!digest.groups.length" class="empty">这一期没有带日期的项目进展。</div>
            <BenchTable v-if="!selectedGroup" :key="digest.start+period" :rows="groupRows" :columns="[['name','项目'],['overview','本期摘要'],['day','最近日期'],['count','进展数']]" search-label="搜索本期项目或摘要">
                <template #name="{row}"><button class="row-link" @click="$emit('project',row.id)">{{row.name}}</button></template>
                <template #overview="{row}"><details class="row-details"><summary>{{row.overview}}</summary><p>{{row.overview}}</p></details></template>
                <template #actions="{row}"><button class="textbtn" @click="selectedGroup=row.id">明细</button></template>
            </BenchTable>
            <template v-else><div class="cardhead"><h2>{{names.get(Number(selectedGroup))}} · 本期记录</h2><button class="textbtn" @click="selectedGroup=null">返回汇总</button></div>
                <BenchTable :rows="records" :columns="[['day','日期'],['topic','事项'],['detail','进展'],['location','来源']]" initial-sort="day" descending search-label="搜索本期记录"><template #detail="{row}"><details class="row-details"><summary>{{row.detail || '—'}}</summary><p>{{row.detail}}</p></details></template></BenchTable>
            </template>
            <button v-if="digest.latest && (digest.latest < digest.start || digest.latest > digest.end)" class="addline" @click="date = digest.latest">查看最近有知识库进展的{{ periods[period] }} · {{ digest.latest }}</button>
            </template>
        </template>
    </section>
</template>
