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
const props = defineProps({ bench: Object });
const db = ref(props.bench),
    panel = ref("today"),
    filter = ref("focus"),
    selected = ref(null),
    mobile = ref(false);
const nav = [
    ["today", "今日工作台", LayoutDashboard],
    ["projects", "所有项目", FolderOpen],
    ["chat", "安排助手", MessagesSquare],
    ["history", "工作记录", History],
];
const statuses = {
    todo: "待办",
    doing: "进行中",
    review: "待我确认",
    done: "已完成",
};
const tabs = [
    ["focus", "待推进"],
    ["review", "待我确认"],
    ["done", "已完成"],
    ["all", "全部"],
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
const inFocus = (t) =>
    t.status !== "done" &&
    t.status !== "review" &&
    ((t.scheduled && t.scheduled <= db.value.today) || t.status === "doing");
const tasksFor = (id) => db.value.tasks.filter((t) => t.project_id === id);
const liveTasks = computed(() =>
    db.value.tasks
        .filter(
            (t) =>
                filter.value === "all" ||
                (filter.value === "focus"
                    ? inFocus(t)
                    : t.status === filter.value),
        )
        .sort(
            (a, b) =>
                (a.scheduled || "9999").localeCompare(b.scheduled || "9999") ||
                b.id - a.id,
        ),
);
const todayDone = computed(
    () =>
        db.value.tasks.filter(
            (t) =>
                t.status === "done" &&
                t.completed_at?.startsWith(db.value.today),
        ).length,
);
const projectTasks = computed(() => tasksFor(selected.value));
const busy = ref(false),
    syncing = ref(false),
    problem = ref(""),
    notice = ref(""),
    undoItem = ref(null),
    showProject = ref(false),
    projectName = ref(""),
    detail = ref(null),
    dateEdit = ref("");
const chat = ref(""),
    files = ref([]),
    fileInput = ref(),
    chatProject = ref(db.value.projects[0]?.id || ""),
    drafts = ref({}),
    formRef = ref(),
    chatBottom = ref();
function visit(key, id = null) {
    panel.value = key;
    selected.value = id;
    mobile.value = false;
    detail.value = null;
    problem.value = "";
    location.hash = key + (id ? "/" + id : "");
}
function route() {
    let [key, id] = location.hash.slice(1).split("/");
    panel.value = nav.some((n) => n[0] === key) ? key : "today";
    selected.value = id ? Number(id) : null;
    mobile.value = false;
    detail.value = null;
}
async function refresh() {
    const res = await fetch("/", { headers: { Accept: "application/json" } });
    if (!res.ok) throw Error("无法刷新工作台。");
    db.value = await res.json();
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
        detail.value = null;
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
async function sync() {
    if (syncing.value) return;
    syncing.value = true;
    problem.value = "";
    try {
        const data = await request("/sync");
        notice.value = "已同步 " + data.count + " 项 Codex 工作";
    } catch (e) {
        problem.value = e.message;
    } finally {
        await refresh().catch(() => {});
        syncing.value = false;
    }
}
function openTask(t) {
    detail.value = t.id;
    dateEdit.value = t.scheduled || db.value.today;
}
const activeTask = computed(() =>
    db.value.tasks.find((t) => t.id === detail.value),
);
const stats = computed(() => [
    ["待推进", db.value.tasks.filter(inFocus).length, Flag, "green"],
    [
        "进行中",
        db.value.tasks.filter((t) => t.status === "doing").length,
        Clock3,
        "amber",
    ],
    [
        "待我确认",
        db.value.tasks.filter((t) => t.status === "review").length,
        Inbox,
        "lilac",
    ],
    ["今日完成", todayDone.value, Check, "blue"],
]);
function jumpStat(i) {
    filter.value = ["focus", "doing", "review", "done"][i];
    if (i === 3) filter.value = "todayDone";
}
const displayed = computed(() =>
    filter.value === "todayDone"
        ? db.value.tasks.filter(
              (t) =>
                  t.status === "done" &&
                  t.completed_at?.startsWith(db.value.today),
          )
        : liveTasks.value,
);
const recentFor = (id) => db.value.events.find((e) => e.project_id === id);
function keydown(e) {
    if (e.key === "Escape") {
        detail.value = null;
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
                    v-for="p in db.projects"
                    :key="p.id"
                    @click="visit('projects', p.id)"
                >
                    <span class="projectdot"></span>{{ p.name }}
                </button>
            </div>
            <div class="connection">
                <div class="connecttitle">
                    <Terminal :size="15" /> Codex Cloud
                </div>
                <small>{{
                    db.syncError
                        ? "上次同步失败"
                        : db.syncAt
                          ? "最近同步 " +
                            new Date(db.syncAt).toLocaleTimeString("zh-CN", {
                                hour: "2-digit",
                                minute: "2-digit",
                            })
                          : "尚未同步"
                }}</small
                ><button @click="sync" :disabled="syncing">
                    <RefreshCw :size="13" :class="{ spin: syncing }" />{{
                        syncing ? "正在同步…" : "同步项目进展"
                    }}
                </button>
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
                <template v-if="panel === 'today'">
                    <div class="titlebar">
                        <div>
                            <div class="date">
                                <CalendarDays :size="14" />{{ dateLabel }}
                            </div>
                            <h1>今日工作台</h1>
                        </div>
                        <button
                            class="primary"
                            @click="
                                visit('chat');
                                nextTick(() => formRef?.focus());
                            "
                        >
                            <Plus :size="16" />安排工作
                        </button>
                    </div>
                    <div class="stats">
                        <button
                            v-for="([label, value, Icon, color], i) in stats"
                            :key="label"
                            @click="jumpStat(i)"
                        >
                            <span class="statline"
                                ><span class="statIcon" :class="color"
                                    ><component :is="Icon" :size="16" /></span
                                >{{ label }}</span
                            ><strong>{{ value }}</strong>
                        </button>
                    </div>
                    <div class="columns">
                        <section class="card queue">
                            <div class="cardhead">
                                <h2>任务清单</h2>
                                <CalendarDays :size="17" />
                            </div>
                            <div class="tabs">
                                <button
                                    v-for="[key, label] in tabs"
                                    :key="key"
                                    :class="{ active: key === filter }"
                                    @click="filter = key"
                                >
                                    {{ label }}</button
                                ><span
                                    v-if="
                                        filter === 'doing' ||
                                        filter === 'todayDone'
                                    "
                                    class="selectedtag"
                                    >{{
                                        filter === "doing"
                                            ? "进行中"
                                            : "今日完成"
                                    }}</span
                                >
                            </div>
                            <div v-if="displayed.length">
                                <button
                                    v-for="t in displayed"
                                    :key="t.id"
                                    class="taskrow"
                                    @click="openTask(t)"
                                >
                                    <span class="taskicon" :class="t.status"
                                        ><Check
                                            v-if="t.status === 'done'"
                                            :size="12" /><span
                                            v-else-if="t.status === 'doing'"
                                        ></span></span
                                    ><span class="tasktext"
                                        ><b>{{ t.title }}</b
                                        ><small
                                            >{{ project(t.project_id) }}
                                            <span v-if="t.scheduled">
                                                ·
                                                {{
                                                    dayShort(t.scheduled)
                                                }}</span
                                            ></small
                                        ></span
                                    ><span class="badge" :class="t.status">{{
                                        statuses[t.status]
                                    }}</span
                                    ><ChevronRight :size="14" />
                                </button>
                            </div>
                            <div v-else class="empty">
                                <Check :size="22" /><b>这一栏已经清空</b
                                ><small>可以从安排助手添加新的工作。</small>
                            </div>
                            <button
                                class="addline"
                                @click="
                                    visit('chat');
                                    nextTick(() => formRef?.focus());
                                "
                            >
                                <Plus :size="15" />添加任务
                            </button>
                        </section>
                        <section class="card projectsCard">
                            <div class="cardhead">
                                <h2>项目进展</h2>
                                <button
                                    class="icon"
                                    title="查看所有项目"
                                    @click="visit('projects')"
                                >
                                    <ArrowUpRight :size="17" />
                                </button>
                            </div>
                            <button
                                v-for="p in db.projects.slice(0, 4)"
                                :key="p.id"
                                class="projectrow"
                                @click="visit('projects', p.id)"
                            >
                                <span class="folder"
                                    ><FolderOpen :size="18"
                                /></span>
                                <div>
                                    <b>{{ p.name }}</b
                                    ><small>{{
                                        recentFor(p.id)?.label || "暂无工作记录"
                                    }}</small>
                                </div>
                                <ChevronRight :size="14" /></button
                            ><button
                                class="addline"
                                @click="showProject = true"
                            >
                                <Plus :size="15" />新建项目
                            </button>
                        </section>
                    </div></template
                >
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
                    <div v-if="!selected" class="projectgrid">
                        <button
                            class="card overview"
                            v-for="p in db.projects"
                            :key="p.id"
                            @click="visit('projects', p.id)"
                        >
                            <span class="folder"
                                ><FolderOpen :size="22"
                            /></span>
                            <h2>{{ p.name }}</h2>
                            <p>
                                {{ recentFor(p.id)?.label || "暂无工作记录" }}
                            </p>
                            <small
                                >{{
                                    tasksFor(p.id).filter(
                                        (t) => t.status === "done",
                                    ).length
                                }}
                                / {{ tasksFor(p.id).length }} 项已完成</small
                            ><progress
                                :value="
                                    tasksFor(p.id).filter(
                                        (t) => t.status === 'done',
                                    ).length
                                "
                                :max="tasksFor(p.id).length || 1"
                            ></progress>
                        </button>
                    </div>
                    <section v-else class="card">
                        <div class="cardhead">
                            <h2>项目任务</h2>
                            <button
                                class="textbtn"
                                @click="
                                    chatProject = selected;
                                    visit('chat');
                                "
                            >
                                安排新工作 <ArrowRight :size="14" />
                            </button>
                        </div>
                        <button
                            class="taskrow"
                            v-for="t in projectTasks"
                            :key="t.id"
                            @click="openTask(t)"
                        >
                            <span class="tasktext"
                                ><b>{{ t.title }}</b
                                ><small
                                    >{{
                                        t.codex_id ? "Codex Cloud" : "个人安排"
                                    }}
                                    · {{ t.scheduled || "未排期" }}</small
                                ></span
                            ><span class="badge" :class="t.status">{{
                                statuses[t.status]
                            }}</span
                            ><ChevronRight :size="14" />
                        </button>
                        <div class="empty" v-if="!projectTasks.length">
                            这个项目还没有任务
                        </div>
                    </section></template
                >
                <template v-if="panel === 'history'"
                    ><div class="titlebar"><h1>工作记录</h1></div>
                    <section class="card">
                        <div class="cardhead">
                            <h2>最近动态</h2>
                            <Activity :size="17" />
                        </div>
                        <div v-for="e in db.events" :key="e.id" class="event">
                            <span class="folder"
                                ><component
                                    :is="
                                        e.source === 'codex'
                                            ? Terminal
                                            : History
                                    "
                                    :size="16"
                            /></span>
                            <div>
                                <b>{{ e.label }}</b
                                ><small
                                    >{{ project(e.project_id) }} ·
                                    {{ e.created_at.slice(0, 16) }} ·
                                    {{
                                        e.source === "codex"
                                            ? "Codex"
                                            : "工作台"
                                    }}</small
                                >
                            </div>
                        </div>
                        <div class="empty" v-if="!db.events.length">
                            暂无工作记录
                        </div>
                    </section></template
                >
                <template v-if="panel === 'chat'"
                    ><div class="titlebar"><h1>安排助手</h1></div>
                    <div v-if="!db.notes.length" class="chatintro">
                        <span class="agenticon"
                            ><MessagesSquare :size="22"
                        /></span>
                        <h2>今天想推进什么？</h2>
                        <p>描述一项工作，或粘贴截图、上传相关文件。</p>
                    </div>
                    <article
                        class="conversation"
                        v-for="n in db.notes"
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
                        </div>
                    </article>
                    <div ref="chatBottom"></div
                ></template>
                <section
                    class="composerSection"
                    v-if="panel === 'chat' || panel === 'today'"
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
                            v-model="chat"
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
                                @click="files.splice(i, 1)"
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
                                @click="fileInput.click()"
                            >
                                <Paperclip :size="18" /></button
                            ><select
                                aria-label="安排到项目"
                                v-model="chatProject"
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
        <div
            v-if="showProject || activeTask"
            class="overlay"
            @click.self="
                showProject = false;
                detail = null;
            "
        >
            <section
                class="modal"
                role="dialog"
                aria-modal="true"
                :aria-label="showProject ? '新建项目' : '任务详情'"
            >
                <button
                    class="icon close"
                    aria-label="关闭"
                    @click="
                        showProject = false;
                        detail = null;
                    "
                >
                    <X :size="18" />
                </button>
                <form v-if="showProject" @submit.prevent="addProject">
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
                <template v-else
                    ><small class="date">{{
                        project(activeTask.project_id)
                    }}</small>
                    <h2>{{ activeTask.title }}</h2>
                    <span class="badge" :class="activeTask.status">{{
                        statuses[activeTask.status]
                    }}</span>
                    <p>{{ activeTask.criteria || "尚未填写完成条件" }}</p>
                    <p v-if="activeTask.codex_id">
                        Codex · {{ activeTask.codex_status }} ·
                        {{ activeTask.codex_updated }}
                    </p>
                    <label
                        >计划日期<input type="date" v-model="dateEdit" /></label
                    ><button
                        class="textbtn"
                        :disabled="
                            busy ||
                            !dateEdit ||
                            dateEdit === activeTask.scheduled
                        "
                        @click="update(activeTask, { scheduled: dateEdit })"
                    >
                        保存日期
                    </button>
                    <div v-if="activeTask.note_id" class="source">
                        <strong>安排来源</strong>
                        <p>
                            {{
                                db.notes.find(
                                    (n) => n.id === activeTask.note_id,
                                )?.body
                            }}
                        </p>
                        <a
                            v-for="f in db.notes.find(
                                (n) => n.id === activeTask.note_id,
                            )?.files"
                            :key="f.url"
                            :href="f.url"
                            ><Paperclip :size="13" />{{ f.name }}</a
                        >
                    </div>
                    <div class="actions">
                        <button
                            v-for="[key, label] in Object.entries(
                                statuses,
                            ).filter(([key]) => key !== activeTask.status)"
                            :key="key"
                            class="secondary"
                            :disabled="busy"
                            @click="update(activeTask, { status: key })"
                        >
                            {{
                                {
                                    doing: "开始处理",
                                    done: "标记完成",
                                    todo: "移回待办",
                                    review: "提交确认",
                                }[key]
                            }}
                        </button>
                    </div></template
                >
            </section>
        </div>
    </div>
</template>
