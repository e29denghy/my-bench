<script setup>
import { computed, ref, watch } from "vue";
import { ArrowLeft, ArrowUpRight, Paperclip } from "lucide-vue-next";

const props = defineProps({ task: Object, project: String, note: Object, statuses: Object, busy: Boolean });
const emit = defineEmits(["save"]);
const status = ref(props.task.status);
const date = ref(props.task.scheduled || "");
watch(() => props.task.status, value => { status.value = value; });
watch(() => props.task.scheduled, value => { date.value = value || ""; });
const changes = computed(() => {
    const values = {};
    if (status.value !== props.task.status) values.status = status.value;
    if (date.value !== (props.task.scheduled || "")) values.scheduled = date.value;
    return values;
});
</script>
<template>
    <article class="work-page" aria-label="任务详情">
        <div class="page-links">
            <a href="#tasks"><ArrowLeft :size="15" />任务清单</a>
            <a :href="'#dispatch/' + task.id">Codex 派发<ArrowUpRight :size="15" /></a>
        </div>
        <div class="page-heading">
            <div class="page-meta"><a :href="'#projects/' + task.project_id">{{ project }}</a>
                <span class="badge" :class="task.status">{{ statuses[task.status] }}</span></div>
            <h1>{{ task.title }}</h1>
        </div>
        <div class="task-columns">
            <section class="card page-block">
                <h2>完成条件</h2><p class="page-prose">{{ task.criteria || "尚未填写完成条件" }}</p>
                <template v-if="note">
                    <h2 class="subsection">安排来源</h2><p v-if="note.body" class="page-prose">{{ note.body }}</p>
                    <a v-for="file in note.files" :key="file.url" :href="file.url" class="attachment-link">
                        <Paperclip :size="14" />{{ file.name }}</a>
                </template>
                <p v-if="task.codex_id" class="page-meta">Codex Cloud · {{ task.codex_status }} · {{ task.codex_updated }}</p>
            </section>
            <form class="card page-block edit-arrangement" @submit.prevent="emit('save', changes)">
                <h2>任务安排</h2>
                <label>任务状态<select v-model="status">
                    <option v-for="(label, key) in statuses" :key="key" :value="key"
                        :disabled="key === 'blocked'" :hidden="key === 'blocked' && task.status !== key">{{ label }}</option>
                </select></label>
                <label>计划日期<input v-model="date" type="date" :required="!!task.scheduled" /></label>
                <button class="secondary" :disabled="busy || !Object.keys(changes).length">保存更改</button>
            </form>
        </div>
    </article>
</template>
