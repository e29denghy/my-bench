<script setup>
import {
    ref,
    computed,
    onMounted,
    onBeforeUnmount,
    nextTick,
    watch,
} from "vue";
import {
    ListTodo,
    PanelLeft,
    LayoutDashboard,
    FolderOpen,
    History,
    MessagesSquare,
    Layers3,
    ArrowUpRight,
    ArrowRight,
    ArrowUp,
    CalendarDays,
    Check,
    ChevronRight,
    Clock3,
    Flag,
    Plus,
    Paperclip,
    X,
    RefreshCw,
    Terminal,
    Undo2,
    Menu,
    Inbox,
    MessageSquareText,
    Activity,
} from "lucide-vue-next";
import BenchTable from "./BenchTable.vue";
import Attention from "./Attention.vue";
import FollowupEditor from "./FollowupEditor.vue";
import FollowupList from "./FollowupList.vue";
import CodexDispatch from "./CodexDispatch.vue";
import DispatchCenter from "./DispatchCenter.vue";
import TaskDetail from "./TaskDetail.vue";
import PeriodDigest from "./PeriodDigest.vue";
import KnowledgeProject from "./KnowledgeProject.vue";
import { matchesTaskView, selectTasks } from "../taskViews";

const props = defineProps({ bench: Object });
const db = ref(props.bench),
    panel = ref("today"),
    todayView = ref("focus"),
    listView = ref("all"),
    selected = ref(null),
    mobile = ref(false);
const followupEdit = ref(null), editMode = ref("remind"), attentionVersion = ref(0), attentionTarget = ref("");
const nav = [
    ["attention", "需要我处理", Inbox],
    ["today", "今日工作台", LayoutDashboard],
    ["followups", "当前跟进", Flag],
    ["tasks", "任务清单", ListTodo],
    ["dispatch", "Codex 派发", Terminal],
    ["reports", "项目简报", CalendarDays],
    ["projects", "所有项目", FolderOpen],
    ["chat", "安排助手", MessagesSquare],
    ["history", "工作记录", History],
];
const statuses = {
    todo: "待办",
    doing: "进行中",
    blocked: "执行受阻",
    review: "待我验收",
    done: "已完成",
};
const tabs = [
    ["all", "全部"],
    ["upcoming", "未来排期"],
    ["unscheduled", "未排期"],
    ["done", "已完成"],
];
const dateLabel = computed(() =>
    new Intl.DateTimeFormat("zh-CN", {
        month: "long",
        day: "numeric",
        weekday: "long",
    }).format(new Date(db.value.today + "T12:00:00")),
);
const dayShort = (s) => s?.slice(5).replace("-", "/");
const project = (id) =>
    db.value.projects.find((p) => p.id === id)?.name || "未分组";
const tasksFor = (id) => db.value.tasks.filter((t) => t.project_id === id);
const displayed = computed(() =>
    panel.value === "today"
        ? selectTasks(db.value.tasks, todayView.value, db.value.today)
        : selectTasks(db.value.tasks, listView.value, db.value.today),
);
const projectTasks = computed(() => tasksFor(selected.value));
const busy = ref(false),
    syncing = ref(false),
    problem = ref(""),
    notice = ref(""),
    undoItem = ref(null),
    showProject = ref(false),
    projectName = ref("");
const projectFiles = new Map();
const chat = ref(""),
    files = ref([]),
    fileInput = ref(),
    chatProject = ref(db.value.projects[0]?.id || ""),
    drafts = ref({}),
    formRef = ref(),
    chatBottom = ref();
const projectNotes = computed(() => db.value.notes.filter(note => {
    if (note.project_id != null) return note.project_id === chatProject.value;
    const linked = db.value.tasks.filter(task => task.note_id === note.id);
    return linked.length ? linked.some(task => task.project_id === chatProject.value) : chatProject.value === db.value.projects[0]?.id;
}));
watch(chatProject, (id, previous) => {
    if(previous) projectFiles.set(previous,files.value);
    files.value=projectFiles.get(id) || [];
    try { chat.value=localStorage.getItem("bench-draft-"+id) || ""; } catch { chat.value=""; }
}, {immediate:true, flush:"sync"});
watch(chat, value=>{
    if(!chatProject.value)return;
    try {
        const key="bench-draft-"+chatProject.value;
        if(value)localStorage.setItem(key,value);else localStorage.removeItem(key);
    } catch {}
}, {flush:"sync"});
function visit(key, id = null) {
    if (key !== "reports" && location.search) {
        const url = new URL(location.href);
        url.searchParams.delete("period");
        url.searchParams.delete("date");
        history.replaceState(history.state, "", url);
    }
    panel.value = key;
    selected.value = id;
    mobile.value = false;
    problem.value = "";
    location.hash = key + (id ? "/" + id : "");
}
function route() {
    let [key, id] = location.hash.slice(1).split("/");
    panel.value = key === "today" && new URLSearchParams(location.search).has("period")
        ? "reports" : nav.some((n) => n[0] === key) ? key : "attention";
    selected.value = ["projects", "tasks", "dispatch"].includes(key) && id ? Number(id) : null;
    attentionTarget.value = key === "attention" && id ? decodeURIComponent(id) : "";
    mobile.value = false;
    window.scrollTo(0, 0);
}
let benchTag="", refreshSequence=0;
async function refresh() {
    const sequence=++refreshSequence;
    const headers={Accept:"application/json"};
    if(benchTag)headers["If-None-Match"]=benchTag;
    const res=await fetch("/",{headers,cache:"no-store"});
    if(res.status===304)return;
    if (!res.ok) throw Error("无法刷新工作台。");
    const data=await res.json();
    if(sequence!==refreshSequence)return;
    benchTag=res.headers.get("ETag") || "";
    db.value=data;
    if (!chatProject.value) chatProject.value = db.value.projects[0]?.id;
}
let timer;
onMounted(() => {
    route();
    window.addEventListener("hashchange", route);
    timer = setInterval(() => {
        if (!document.hidden && !busy.value && !syncing.value)
            refresh().catch(() => {});
    }, 20000);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    window.removeEventListener("hashchange", route);
});
watch(
    () => db.value.notes,
    (notes) => {
        for (const note of notes) {
            if (note.state === "draft" && !drafts.value[note.id])
                drafts.value[note.id] = structuredClone(
                    JSON.parse(JSON.stringify(note.draft)),
                );
        }
    },
    { immediate: true },
);
async function request(url, method = "POST", body = {}) {
    const isForm = body instanceof FormData;
    const res = await fetch(url, {
        method,
        headers: {
            Accept: "application/json",
            "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]')
                .content,
            ...(isForm ? {} : { "Content-Type": "application/json" }),
        },
        body: isForm ? body : JSON.stringify(body),
    });
    let data = {};
    try {
        data = await res.json();
    } catch {}
    if (!res.ok)
        throw Error(
            Object.values(data.errors || {}).flat()[0] ||
                data.message ||
                "请求失败，请重试。",
        );
    return data;
}
async function act(fn) {
    if (busy.value) return;
    busy.value = true;
    problem.value = "";
    notice.value = "";
    try {
        await fn();
        await refresh();
        attentionVersion.value++;
    } catch (e) {
        problem.value = e.message;
    } finally {
        busy.value = false;
    }
}
function update(t, values) {
    act(async () => {
        await request("/tasks/" + t.id, "PATCH", {
            revision: t.revision,
            ...values,
        });
        undoItem.value = { id: t.id, revision: t.revision + 1 };
        notice.value = "任务已更新";
    });
}
function undo() {
    if (!undoItem.value) return;
    act(async () => {
        const t = undoItem.value;
        await request("/tasks/" + t.id + "/undo", "POST", {
            revision: t.revision,
        });
        undoItem.value = null;
        notice.value = "已撤销上一次更改";
    });
}
function addFiles(list) {
    const incoming = Array.from(list);
    if (
        files.value.length + incoming.length > 5 ||
        incoming.some((f) => f.size > 8 * 1024 * 1024)
    ) {
        problem.value = "每条消息最多 5 个附件，单个文件上限 8 MB。";
        return;
    }
    files.value.push(...incoming);
    problem.value = "";
}
function paste(e) {
    const images = [...e.clipboardData.items]
        .filter((i) => i.kind === "file")
        .map((i) => i.getAsFile())
        .filter(Boolean);
    if (images.length) addFiles(images);
}
function send() {
    if ((!chat.value.trim() && !files.value.length) || !chatProject.value)
        return;
    act(async () => {
        const f = new FormData();
        f.set("body", chat.value);
        f.set("project_id", chatProject.value);
        files.value.forEach((file) => f.append("files[]", file));
        await request("/messages", "POST", f);
        chat.value = "";
        files.value = [];
        visit("chat");
        await refresh();
        await nextTick();
        chatBottom.value?.scrollIntoView({ behavior: "smooth", block: "end" });
    });
}
function confirmNote(n) {
    act(async () => {
        await request("/messages/" + n.id + "/confirm", "POST", {
            tasks: drafts.value[n.id],
        });
        notice.value = "已加入任务清单";
    });
}
function addProject() {
    if (!projectName.value.trim()) return;
    act(async () => {
        const p = await request("/projects", "POST", {
            name: projectName.value,
        });
        projectName.value = "";
        showProject.value = false;
        chatProject.value = p.id;
        visit("projects", p.id);
    });
}
async function sync(local = false) {
    if (syncing.value) return;
    syncing.value = true;
    problem.value = "";
    try {
        const data = await request(local ? "/knowledge/sync" : "/sync");
        notice.value = local ? "已读取 " + data.projects + " 个本地项目，更新 " + data.changed + " 个" : "已同步 " + data.count + " 项 Codex 工作";
    } catch (e) {
        problem.value = e.message;
    } finally {
        await refresh().catch(() => {});
        syncing.value = false;
    }
}
function openTask(task) {
    visit("tasks", task.id);
}
const activeTask = computed(() => db.value.tasks.find(task => task.id === selected.value));
const todayViews = [
    ["focus", "待推进", Flag, "green"],
    ["doing", "进行中", Clock3, "amber"],
    ["review", "待我确认", Inbox, "lilac"],
    ["todayDone", "今日完成", Check, "blue"],
];
const stats = computed(() =>
    todayViews.map(([key, label, icon, color]) => ({
        key,
        label,
        icon,
        color,
        count: db.value.tasks.filter((task) =>
            matchesTaskView(task, key, db.value.today),
        ).length,
    })),
);
const knowledgeByProject = computed(() => new Map((db.value.knowledge || []).map(k => [k.project_id, k])));
const followupCount = computed(() => (db.value.knowledge || []).filter(k => k.available).reduce((sum,k) => sum + k.count, 0));
function editFollowup(row, mode = "remind") {
    if (mode === "arrange" && row.task_id) { showTask(row.task_id); return; }
    followupEdit.value = row;
    editMode.value = mode;
}
async function showTask(id) {
    await refresh();
    const t = db.value.tasks.find(t=>t.id===id);
    if (t) openTask(t);
    attentionVersion.value++;
}
const taskRows = computed(() => (panel.value === "projects" ? projectTasks.value : displayed.value).map(t => ({
    ...t, project:project(t.project_id), state:statuses[t.status],
})));
const projectRows = computed(() => db.value.projects.map(p => ({
    ...p, summary:knowledgeByProject.value.get(p.id)?.summary || recentFor(p.id)?.label || "暂无记录",
    count:knowledgeByProject.value.get(p.id)?.count || 0, tasks:tasksFor(p.id).length,
})));
const historyRows = computed(() => db.value.events.map(e => ({
    ...e, project:project(e.project_id), sourceName:e.source === "codex" ? "Codex" : "工作台",
})));
const todayHeading = computed(() => todayViews.find(([key]) => key === todayView.value)[1]);
const recentFor = (id) => db.value.events.find((e) => e.project_id === id);
function keydown(e) {
    if (e.key === "Escape") {
        showProject.value = false;
        mobile.value = false;
    }
}
onMounted(() => window.addEventListener("keydown", keydown));
onBeforeUnmount(() => window.removeEventListener("keydown", keydown));
</script>
<template>
    <div class="shell">
        <button
            v-if="mobile"
            class="scrim"
            aria-label="关闭导航"
            @click="mobile = false"
        ></button>
        <aside class="sidebar" :class="{ opened: mobile }">
            <a class="brand" href="#today" @click="visit('today')"
                ><span class="brandmark"><Layers3 :size="22" /></span
                ><b>my-bench</b></a
            >
            <div class="workspace">
                <span class="avatar">M</span>
                <div>
                    <strong>个人工作空间</strong><small>本地工作台</small>
                </div>
            </div>
            <nav aria-label="工作台导航">
                <button
                    v-for="[key, title, Icon] in nav"
                    :key="key"
                    :class="{ current: panel === key }"
                    @click="visit(key)"
                >
                    <component :is="Icon" :size="18" />{{ title
                    }}<i v-if="panel === key"></i>
                </button>
            </nav>
            <div class="sideprojects">
                <div class="sideheading">
                    项目<button
                        class="icon"
                        title="新建项目"
                        @click="showProject = true"
                    >
                        <Plus :size="15" />
                    </button>
                </div>
                <button
                    v-for="p in db.projects.slice(0, 5)"
                    :key="p.id"
                    @click="visit('projects', p.id)"
                >
                    <span class="projectdot"></span>{{ p.name }}
                </button>
            </div>
            <div class="connection">
                <div class="connecttitle"><FolderOpen :size="15" /> 本地知识库</div>
                <small>{{ db.knowledgeError || (db.knowledgeSyncAt ? "上次同步 " + new Date(db.knowledgeSyncAt).toLocaleString("zh-CN", {month:"numeric",day:"numeric",hour:"2-digit",minute:"2-digit"}) : "尚未同步") }}</small>
                <small>每小时自动同步</small><button @click="sync(true)" :disabled="syncing"><RefreshCw :size="13" />{{ syncing ? "正在同步…" : "立即同步本地项目" }}</button>
                <details class="cloudsync"><summary>Codex Cloud</summary>
                    <small>{{ db.syncError || (db.syncAt ? "上次同步 " + new Date(db.syncAt).toLocaleString("zh-CN") : "尚未同步") }}</small>
                    <button @click="sync(false)" :disabled="syncing">同步云端项目</button>
                </details>
            </div>
        </aside>
        <main>
            <header>
                <div class="crumb">
                    <button
                        class="icon mobilemenu"
                        aria-label="打开导航"
                        @click="mobile = true"
                    >
                        <Menu :size="20" /></button
                    ><PanelLeft :size="16" class="deskicon" /><span
                        >工作空间</span
                    ><ChevronRight :size="13" /><strong>{{
                        nav.find((n) => n[0] === panel)?.[1]
                    }}</strong>
                </div>
                <span class="avatar headavatar">M</span>
            </header>
            <div class="content">
                <div v-if="problem" class="alert" role="alert">
                    {{ problem
                    }}<button
                        class="icon"
                        aria-label="关闭错误提示"
                        @click="problem = ''"
                    >
                        <X :size="15" />
                    </button>
                </div>
                <div v-if="notice" class="toast" role="status">
                    <Check :size="16" />{{ notice
                    }}<button v-if="undoItem" @click="undo">
                        <Undo2 :size="14" />撤销</button
                    ><button
                        class="icon"
                        aria-label="关闭提示"
                        @click="notice = ''"
                    >
                        <X :size="14" />
                    </button>
                </div>
                <template v-if="selected !== null && (panel === 'tasks' || panel === 'dispatch')">
                    <TaskDetail v-if="activeTask && panel === 'tasks'" :key="activeTask.id" :task="activeTask"
                        :project="project(activeTask.project_id)" :statuses="statuses" :busy="busy"
                        :note="db.notes.find(n => n.id === activeTask.note_id)" @save="values => update(activeTask, values)" />
                    <CodexDispatch v-else-if="activeTask" :key="activeTask.id" :task="activeTask"
                        :project="project(activeTask.project_id)" :request="request" @changed="refresh" />
                    <section v-else class="card page-block"><h1>找不到这项任务</h1>
                        <a class="textbtn" href="#tasks">返回任务清单</a></section>
                </template>
                <DispatchCenter v-if="panel === 'dispatch' && selected === null" :tasks="db.tasks" :projects="db.projects" :request="request" />
                <Attention v-if="panel==='attention'" :projects="db.projects" :request="request" :target="attentionTarget" :today="db.today" :version="attentionVersion" @task="showTask" @followup="editFollowup" />
                <template v-if="panel === 'followups'">
                    <div class="titlebar"><h1>当前跟进</h1></div>
                    <FollowupList :projects="db.projects" :version="(db.knowledgeSyncAt || '') + attentionVersion" :request="request" @arrange="row=>editFollowup(row,'arrange')" @remind="editFollowup" />
                </template>
                <template v-if="panel === 'reports'">
                    <div class="titlebar"><h1>项目简报</h1></div>
                    <PeriodDigest @task="showTask" :today="db.today" :projects="db.projects" :version="(db.knowledgeSyncAt || '') + '-' + (db.events[0]?.id || '')" @project="visit('projects', Number($event))" />
                </template>
                <div v-if="panel === 'today' || panel === 'tasks'" v-show="selected === null">
                    <div class="titlebar">
                        <div><div v-if="panel === 'today'" class="date"><CalendarDays :size="14" />{{ dateLabel }}</div>
                            <h1>{{ panel === 'today' ? '今日工作台' : '任务清单' }}</h1></div>
                        <button class="primary" @click="visit('chat'); nextTick(() => formRef?.focus())"><Plus :size="16" />安排工作</button>
                    </div>
                    <div v-if="panel === 'today'" class="stats">
                        <button v-for="stat in stats" :key="stat.key" :aria-pressed="todayView === stat.key" @click="todayView = stat.key">
                            <span class="statline"><span class="statIcon" :class="stat.color"><component :is="stat.icon" :size="16" /></span>{{stat.label}}</span>
                            <strong>{{stat.count}}</strong>
                        </button>
                    </div>
                    <section class="card queue">
                        <div v-if="panel === 'today'" class="cardhead"><h2>{{todayHeading}}</h2><button class="textbtn" @click="visit('followups')">当前跟进 · {{followupCount}} 项 <ArrowRight :size="14"/></button></div>
                        <div v-else class="tabs"><button v-for="[key,label] in tabs" :key="key" :class="{active:key===listView}" :aria-pressed="key===listView" @click="listView=key">{{label}}</button><button @click="visit('followups')">知识库待办 ↗</button></div>
                        <BenchTable :key="panel + ':' + (panel==='today'?todayView:listView)" :rows="taskRows" :columns="[['title','任务'],['project','项目'],['scheduled','计划日期'],['state','状态']]" initial-sort="scheduled" search-label="搜索任务、项目或状态">
                            <template #title="{row}"><button class="row-link" @click="openTask(row)">{{row.title}}</button></template>
                            <template #scheduled="{row}">{{row.scheduled || '未排期'}}</template>
                        </BenchTable>
                    </section>
                </div>
                <template v-if="panel === 'projects'">
                    <div class="titlebar">
                        <div>
                            <button
                                v-if="selected"
                                class="textbtn"
                                @click="visit('projects')"
                            >
                                ‹ 所有项目
                            </button>
                            <h1>
                                {{ selected ? project(selected) : "所有项目" }}
                            </h1>
                        </div>
                        <button class="primary" @click="showProject = true">
                            <Plus :size="16" />新建项目
                        </button>
                    </div>
                    <section v-if="!selected" class="card"><BenchTable :rows="projectRows" :columns="[['name','项目'],['summary','最近进展'],['count','当前跟进'],['tasks','任务数']]" search-label="搜索项目或进展">
                        <template #name="{row}"><button class="row-link" @click="visit('projects',row.id)">{{row.name}}</button></template>
                        <template #summary="{row}"><details class="row-details"><summary>{{row.summary}}</summary><p>{{row.summary}}</p></details></template>
                    </BenchTable></section>
                    <template v-else>
                        <KnowledgeProject v-if="knowledgeByProject.has(selected)" :id="selected" :version="db.knowledgeSyncAt" />
                        <template v-if="knowledgeByProject.get(selected)?.count"><h2 class="list-subtitle">当前跟进</h2><FollowupList :key="selected" :project-id="selected" :projects="db.projects" :version="(db.knowledgeSyncAt || '') + attentionVersion" :request="request" @arrange="row=>editFollowup(row,'arrange')" @remind="editFollowup" /></template>
                        <section class="card"><div class="cardhead"><h2>工作台任务</h2><button class="textbtn" @click="chatProject=selected;visit('chat')">安排新工作</button></div>
                            <BenchTable :rows="taskRows" :columns="[['title','任务'],['scheduled','计划日期'],['state','状态']]" search-label="搜索项目任务"><template #title="{row}"><button class="row-link" @click="openTask(row)">{{row.title}}</button></template></BenchTable>
                        </section>
                    </template>
                </template>
                <template v-if="panel === 'history'">
                    <div class="titlebar"><h1>工作记录</h1></div><section class="card">
                        <BenchTable :rows="historyRows" :columns="[['created_at','日期'],['project','项目'],['label','记录'],['sourceName','来源']]" initial-sort="created_at" descending search-label="搜索近期工作记录" />
                    </section>
                </template>
                <template v-if="panel === 'chat'"
                    ><div class="titlebar"><h1>安排助手</h1></div>
                    <div v-if="!projectNotes.length" class="chatintro">
                        <span class="agenticon"
                            ><MessagesSquare :size="22"
                        /></span>
                        <h2>今天想推进什么？</h2>
                        <p>描述一项工作，或粘贴截图、上传相关文件。</p>
                    </div>
                    <article
                        class="conversation"
                        v-for="n in projectNotes"
                        :key="n.id"
                    >
                        <div class="userbubble">
                            <p v-if="n.body">{{ n.body }}</p>
                            <a v-for="f in n.files" :href="f.url" :key="f.url"
                                ><Paperclip :size="13" />{{ f.name }}</a
                            >
                        </div>
                        <div class="answer">
                            <span class="agenticon"
                                ><Layers3 :size="16"
                            /></span>
                            <div>
                                <b>安排助手</b>
                                <p>{{ n.reply }}</p>
                            </div>
                        </div>
                        <form
                            v-if="n.state === 'draft'"
                            class="draft card"
                            @submit.prevent="confirmNote(n)"
                        >
                            <div class="cardhead">
                                <h2>工作安排草稿</h2>
                                <span class="badge review">待确认</span>
                            </div>
                            <div
                                v-for="(d, i) in drafts[n.id]"
                                :key="i"
                                class="draftitem"
                            >
                                <label
                                    >任务<input
                                        v-model="d.title"
                                        required
                                        maxlength="200"
                                /></label>
                                <div class="fields">
                                    <label
                                        >项目<select v-model="d.project_id">
                                            <option
                                                v-for="p in db.projects"
                                                :value="p.id"
                                                :key="p.id"
                                            >
                                                {{ p.name }}
                                            </option>
                                        </select></label
                                    ><label
                                        >计划日期<input
                                            type="date"
                                            v-model="d.scheduled"
                                    /></label>
                                </div>
                                <label
                                    >完成条件<input
                                        v-model="d.criteria"
                                        maxlength="2000"
                                        placeholder="怎样算完成？"
                                /></label>
                            </div>
                            <button class="primary" :disabled="busy">
                                <Check :size="15" />确认安排
                            </button>
                        </form>
                        <div
                            v-else-if="n.state === 'confirmed'"
                            class="confirmed"
                        >
                            <Check :size="15" />已加入任务清单
                            <button v-for="t in db.tasks.filter(t => t.note_id === n.id)" :key="t.id"
                                type="button" class="textbtn" @click="openTask(t)">打开任务 · {{t.title}}</button>
                        </div>
                    </article>
                    <div ref="chatBottom"></div
                ></template>
                <section
                    class="composerSection"
                    v-if="panel === 'chat'"
                >
                    <div v-if="panel === 'today'" class="sectionname">
                        <MessageSquareText :size="18" />
                        <h2>安排助手</h2>
                    </div>
                    <form
                        class="compose"
                        @submit.prevent="send"
                        @dragover.prevent
                        @drop.prevent="addFiles($event.dataTransfer.files)"
                    >
                        <textarea
                            aria-label="工作安排消息"
                            ref="formRef"
                            v-model="chat" :disabled="busy"
                            @paste="paste"
                            @keydown.ctrl.enter.prevent="send"
                            @keydown.meta.enter.prevent="send"
                            placeholder="写下新的工作，或粘贴一张截图…"
                            rows="3"
                        ></textarea>
                        <div class="attachments" v-if="files.length">
                            <button
                                type="button"
                                v-for="(f, i) in files"
                                :disabled="busy" @click="files.splice(i, 1)"
                                :key="i"
                            >
                                <Paperclip :size="13" />{{ f.name
                                }}<X :size="13" />
                            </button>
                        </div>
                        <div class="tools">
                            <input
                                type="file"
                                hidden
                                ref="fileInput"
                                multiple
                                @change="
                                    addFiles($event.target.files);
                                    $event.target.value = '';
                                "
                            /><button
                                type="button"
                                class="icon"
                                title="上传附件"
                                aria-label="上传附件"
                                :disabled="busy" @click="fileInput.click()"
                            >
                                <Paperclip :size="18" /></button
                            ><select
                                aria-label="安排到项目"
                                v-model="chatProject" :disabled="busy"
                            >
                                <option
                                    v-for="p in db.projects"
                                    :value="p.id"
                                    :key="p.id"
                                >
                                    {{ p.name }}
                                </option></select
                            ><span class="mode">{{
                                db.hasModel
                                    ? "AI 规划 · 将发送消息及附件"
                                    : "本地整理"
                            }}</span
                            ><button
                                class="send"
                                aria-label="发送安排"
                                :disabled="
                                    busy || (!chat.trim() && !files.length)
                                "
                            >
                                <ArrowUp :size="18" />
                            </button>
                        </div>
                    </form>
                </section>
            </div>
        </main>
        <FollowupEditor v-if="followupEdit" :row="followupEdit" :mode="editMode" :notifications-enabled="db.notificationsEnabled" @settings="followupEdit=null; visit('attention','settings')" :project="project(followupEdit.project_id)" :request="request" @close="followupEdit=null" @saved="attentionVersion++" @task="showTask" />
        <div v-if="showProject" class="overlay" @click.self="showProject = false">
            <section class="modal" role="dialog" aria-modal="true" aria-label="新建项目">
                <button class="icon close" aria-label="关闭" @click="showProject = false"><X :size="18" /></button>
                <form @submit.prevent="addProject">
                    <h2>新建项目</h2>
                    <label
                        >项目名称<input
                            v-model="projectName"
                            placeholder="输入项目名称"
                            required
                            maxlength="100"
                            autofocus /></label
                    ><button class="primary" :disabled="busy">创建项目</button>
                </form>
            </section>
        </div>
    </div>
</template>
