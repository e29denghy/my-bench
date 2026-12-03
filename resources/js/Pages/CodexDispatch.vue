<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from "vue";
import { ArrowLeft, ArrowUpRight, ExternalLink } from "lucide-vue-next";
import { dispatchStates, pendingRun } from "../dispatchViews";

const props = defineProps({ task: Object, project: String, request: Function });
const emit = defineEmits(["changed"]);
const runs = ref([]), ready = ref(false), error = ref(""), busy = ref(false);
const historyPage = ref(1);
const pageSize = 5;
const historyPages = computed(() => Math.ceil((runs.value.length - 1) / pageSize));
const olderRuns = computed(() => {
    const start = 1 + (historyPage.value - 1) * pageSize;
    return runs.value.slice(start, start + pageSize);
});
const form = ref(null), preview = ref(null), instructions = ref(""), notifyResult = ref(false);
const projectWorkspace = ref(""), workspace = ref(""), workspaceSource = ref(""), editWorkspace = ref(false);
const editor = ref(null), instructionsField = ref(null);
const latest = computed(() => runs.value[0]);
const resumable = computed(() => runs.value.find(run => run.thread_id && !pendingRun(run)));
const active = computed(() => runs.value.some(pendingRun));
const canDispatch = computed(() => props.task.status !== "done" && !active.value);
const parent = computed(() => form.value?.parent);
const continuing = computed(() => !!parent.value);
const displayWorkspace = computed(() => continuing.value ? parent.value.workspace : workspace.value);
const formHeading = computed(() => continuing.value ? "继续派发" : latest.value ? "新开会话" : "首次派发");
let timer, disposed = false, sequence = 0;

async function load() {
    clearTimeout(timer);
    const current = ++sequence;
    try {
        const response = await fetch("/tasks/" + props.task.id + "/codex", {headers:{Accept:"application/json"}, cache:"no-store"});
        if (!response.ok) throw Error("无法读取派发记录。");
        const data = await response.json();
        if (disposed || current !== sequence) return;
        const previous = latest.value;
        runs.value = data.runs;
        projectWorkspace.value = data.workspace || "";
        workspaceSource.value = data.workspace_source;
        if (!form.value && !latest.value && canDispatch.value) start(null, false);
        if (previous?.id !== latest.value?.id) historyPage.value = 1;
        if (previous && (previous.id !== latest.value?.id || previous.state !== latest.value?.state)) emit("changed");
        if (active.value) { form.value = null; preview.value = null; }
        ready.value = true;
    } catch (e) {
        if (!disposed && current === sequence) error.value = e.message;
    } finally {
        if (!disposed && current === sequence) timer = setTimeout(load, active.value ? 3500 : 15000);
    }
}
onMounted(load);
onBeforeUnmount(() => { disposed = true; clearTimeout(timer); });

function start(run, focus = true) {
    error.value = "";
    preview.value = null;
    form.value = { parent:run };
    instructions.value = "";
    notifyResult.value = !!(run || latest.value)?.notify_result;
    workspace.value = projectWorkspace.value;
    editWorkspace.value = !workspace.value;
    if (focus) nextTick(() => instructionsField.value?.focus());
}
async function openChat(run) {
    error.value = "";
    try { await props.request("/tasks/" + props.task.id + "/codex/runs/" + run.id + "/open"); }
    catch (e) { error.value = e.message; }
}
async function submit() {
    if (busy.value || !canDispatch.value) return;
    const base = "/tasks/" + props.task.id + "/codex/";
    error.value = "";
    busy.value = true;
    try {
        if (!preview.value) {
            const target = continuing.value ? { resume_run_id:parent.value.id } : { workspace:workspace.value };
            preview.value = await props.request(base + "preview", "POST", { ...target, revision:props.task.revision,
                instructions:instructions.value.trim(), notify_result:notifyResult.value });
            await nextTick();
            editor.value?.focus();
        } else {
            await props.request(base + "dispatch", "POST", {approval:preview.value.approval});
            preview.value = null;
            form.value = null;
            emit("changed");
            await load();
        }
    } catch (e) { error.value = e.message; emit("changed"); }
    finally { busy.value = false; }
}
</script>
<template>
    <article class="work-page dispatch-page" aria-label="任务派发">
        <div class="page-links">
            <a href="#dispatch"><ArrowLeft :size="15" />派发列表</a>
            <a :href="'#tasks/' + task.id">任务详情<ArrowUpRight :size="15" /></a>
        </div>
        <div class="page-heading">
            <div class="page-meta">{{ project }}</div>
            <h1>{{task.title}}</h1>
        </div>
        <p v-if="error" class="alert" role="alert">{{error}}</p>
        <p v-if="!ready" role="status">正在读取派发记录…</p>
        <template v-else>
            <section v-if="latest" class="card page-block run-overview">
                <div class="block-title">
                    <h2>最近派发</h2>
                    <button v-if="latest.thread_id" type="button" class="textbtn" @click="openChat(latest)">
                        在 Codex 桌面端打开<ExternalLink :size="14" /></button>
                </div>
                <div class="run-line" role="status">
                    <span class="run-state" :class="latest.state">{{dispatchStates[latest.state]}}</span>
                    <span>{{latest.resume_run_id ? '继续会话' : '新会话'}}</span><time>{{latest.created_at}}</time>
                </div>
                <div v-if="canDispatch && !form" class="dispatch-actions">
                    <button v-if="resumable" class="primary" @click="start(resumable)">继续派发</button>
                    <button :class="resumable ? 'secondary' : 'primary'" @click="start(null)">新开会话</button>
                </div>
            </section>
            <form v-if="form && canDispatch" class="card page-block dispatch-form" @submit.prevent="submit">
                <div class="block-title">
                    <h2 ref="editor" tabindex="-1">{{preview ? '确认派发内容' : formHeading}}</h2>
                    <button v-if="latest" class="textbtn" type="button" :disabled="busy" @click="form=null; preview=null">取消</button>
                </div>
                <p v-if="continuing" class="form-context">接续 {{parent.created_at}} 的 Codex 会话，沿用该会话的执行目录。</p>
                <template v-if="!preview">
                    <div class="field">
                        <span>执行目录</span>
                        <div v-if="continuing || !editWorkspace" class="workspace-line">
                            <code>{{displayWorkspace}}</code>
                            <button v-if="!continuing" class="textbtn" type="button" @click="editWorkspace=true">更改</button>
                        </div>
                        <template v-else>
                            <input v-model.trim="workspace" aria-label="本地执行目录" required maxlength="2048" placeholder="项目的本机绝对路径" />
                            <button v-if="projectWorkspace" class="textbtn" type="button" @click="workspace=projectWorkspace; editWorkspace=false">恢复项目目录</button>
                            <small v-else>{{workspaceSource}}</small>
                        </template>
                    </div>
                    <label class="field">{{continuing ? '本次新增要求' : '补充任务安排说明（选填）'}}
                        <textarea ref="instructionsField" v-model="instructions" rows="4" maxlength="8000" :required="continuing"
                            :placeholder="continuing ? '接下来希望 Codex 做什么？' : '执行顺序、参考文件或验收要求'" />
                    </label>
                    <label class="notify-option"><input v-model="notifyResult" type="checkbox" />完成时提醒我</label>
                </template>
                <template v-else>
                    <p class="form-context">{{preview.workspace}} · 允许在该项目内修改文件</p>
                    <pre class="prompt-preview">{{preview.prompt}}</pre>
                </template>
                <div class="dispatch-actions">
                    <button class="primary" :disabled="busy || (continuing && !instructions.trim())">{{busy ? '处理中…' : preview ? '确认派发' : '预览派发内容'}}</button>
                    <button v-if="preview" class="secondary" type="button" :disabled="busy" @click="preview=null; nextTick(() => instructionsField?.focus())">返回修改</button>
                </div>
            </form>
            <p v-if="task.status==='done'" class="form-context">任务已完成。需要再派发时，可到任务详情更改状态。</p>
            <section v-if="runs.length>1" class="card">
                <div class="cardhead"><h2>更早的派发</h2><small>{{runs.length - 1}} 条</small></div>
                <ul class="run-history">
                    <li v-for="run in olderRuns" :key="run.id">
                        <time>{{run.created_at}}</time><span>{{run.resume_run_id ? '继续会话' : '新会话'}}</span>
                        <span class="run-state" :class="run.state">{{dispatchStates[run.state]}}</span>
                        <button v-if="run.thread_id" class="textbtn" @click="openChat(run)">打开会话</button>
                    </li>
                </ul>
                <div v-if="historyPages > 1" class="list-pages">
                    <button :disabled="historyPage === 1" @click="historyPage--">上一页</button>
                    <span>{{historyPage}} / {{historyPages}}</span>
                    <button :disabled="historyPage >= historyPages" @click="historyPage++">下一页</button>
                </div>
            </section>
        </template>
    </article>
</template>
