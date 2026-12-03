<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from "vue";
import BenchTable from "./BenchTable.vue";
import { dispatchStates, pendingRun } from "../dispatchViews";

const props = defineProps({ tasks: Array, projects: Array, request: Function });
const view = ref("history"), runs = ref([]), ready = ref(false), error = ref(""), openError = ref("");
let disposed = false, timer;
async function load() {
    try {
        const response = await fetch("/codex/dispatches", { headers: { Accept: "application/json" }, cache: "no-store" });
        if (!response.ok) throw Error("无法读取派发记录。");
        const data = await response.json();
        if (disposed) return;
        runs.value = data.runs;
        ready.value = true;
        error.value = "";
    } catch (e) {
        if (!disposed) error.value = e.message;
    } finally {
        if (!disposed) timer = setTimeout(load, 10000);
    }
}
onMounted(load);
onBeforeUnmount(() => { disposed = true; clearTimeout(timer); });
async function openChat(row) {
    openError.value = "";
    try { await props.request("/tasks/" + row.id + "/codex/runs/" + row.run.id + "/open"); }
    catch (e) { openError.value = e.message; }
}
const rows = computed(() => {
    const recent = new Map(runs.value.map(run => [run.task_id, run]));
    const names = new Map(props.projects.map(p => [p.id, p.name]));
    const tasks = props.tasks.map(t => {
        const run = recent.get(t.id);
        return { id: t.id, title: t.title, project: names.get(t.project_id), scheduled: t.scheduled,
            done: t.status === "done", run, state: run ? dispatchStates[run.state] : "未派发", time: run?.created_at };
    });
    return view.value === "history"
        ? tasks.filter(t => t.run).sort((a,b) => b.run.id - a.run.id)
        : tasks.filter(t => !t.done && !pendingRun(t.run));
});
</script>
<template>
    <section class="work-page" aria-label="Codex 派发列表">
        <div class="titlebar"><h1>Codex 派发</h1></div>
        <p v-if="openError" class="alert" role="alert">{{openError}}</p>
        <div class="card">
            <div class="tabs">
                <button :class="{active:view==='history'}" :aria-pressed="view==='history'" @click="view='history'">最近派发</button>
                <button :class="{active:view==='available'}" :aria-pressed="view==='available'" @click="view='available'">可派发任务</button>
            </div>
            <p v-if="error" role="alert" class="page-block">{{error}}</p>
            <p v-else-if="!ready" aria-live="polite" class="page-block">正在读取派发记录…</p>
            <div v-else-if="view==='history' && !rows.length" class="page-block">
                <p>还没有派发记录。</p><button class="textbtn" @click="view='available'">选择任务</button>
            </div>
            <BenchTable v-else :key="view" :rows="rows"
                :columns="[['title','任务'],['project','项目'],['state','派发状态'],view==='history'?['time','最近派发时间']:['scheduled','计划日期']]"
                search-label="搜索任务、项目或派发状态">
                <template #title="{row}"><a class="row-link" :href="'#dispatch/'+row.id">{{row.title}}</a></template>
                <template #state="{row}"><span class="run-state" :class="row.run?.state">{{row.state}}</span></template>
                <template #scheduled="{row}">{{row.scheduled || '未排期'}}</template>
                <template #actions="{row}">
                    <button v-if="view==='history' && row.run.has_session" class="textbtn" @click="openChat(row)">打开会话</button>
                    <a v-else class="textbtn" :href="'#dispatch/'+row.id">{{view==='available' ? '去派发' : '查看派发'}}</a>
                </template>
            </BenchTable>
        </div>
    </section>
</template>
