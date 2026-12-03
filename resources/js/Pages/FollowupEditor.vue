<script setup>
import { onMounted, ref } from "vue";
const props = defineProps({ row: Object, request: Function, project: String, mode: String, notificationsEnabled:Boolean });
const emit = defineEmits(["close","saved","task","settings"]);
const dialog = ref(null), tab = ref(props.mode || "remind");
const offerNotifications = ref(false);
const date = ref(props.row.followup_date || ""), time = ref(props.row.remind_time || "");
const waiting = ref(props.row.waiting), title = ref(props.row.title.slice(0,200));
const scheduled = ref(props.row.followup_date || ""), criteria = ref(""), error = ref(""), busy = ref(false);
onMounted(() => dialog.value.showModal());
async function submit(handled = false) {
    if (busy.value) return;
    const base = "/knowledge/projects/" + props.row.project_id + "/followups/" + props.row.item_key;
    busy.value = true;
    try {
        if (tab.value === "arrange") {
            const data = await props.request(base + "/arrange", "POST", {title:title.value, scheduled:scheduled.value || null, criteria:criteria.value});
            emit("task", data.task_id);
        } else {
            await props.request(base, "PATCH", {followup_date:date.value || null, remind_time:date.value && time.value || null, waiting:waiting.value, handled});
            emit("saved");
            if (!handled && date.value && !props.notificationsEnabled) {
                offerNotifications.value = true;
                return;
            }
        }
        emit("close");
    } catch (e) { error.value = e.message; }
    finally { busy.value = false; }
}
</script>
<template>
<dialog ref="dialog" class="bench-dialog" aria-labelledby="followup-heading" @cancel.prevent="$emit('close')">
    <div class="cardhead"><h2 id="followup-heading">{{ tab === 'arrange' ? '确认工作安排' : '跟进提醒' }}</h2><button type="button" class="textbtn" @click="$emit('close')">关闭</button></div>
    <p>{{ row.title }}</p><small>{{ project }} · {{row.priority}} · {{row.file}} 第 {{row.line}} 行</small>
    <p v-if="error" class="alert" role="alert">{{error}}</p>
    <div v-if="offerNotifications"><p role="status">跟进时间已保存。开启 Mac 通知后，关闭窗口也能收到提醒。</p>
        <div class="actions"><button class="primary" @click="$emit('settings')">桌面提醒设置</button><button class="secondary" @click="$emit('close')">完成</button></div>
    </div>
    <form v-else-if="tab === 'arrange'" @submit.prevent="submit()">
        <label>任务名称<input required maxlength="200" v-model.trim="title"></label>
        <label>计划执行日期<input type="date" v-model="scheduled"></label>
        <small>原跟进日期：{{row.followup_date || '未约定'}}</small>
        <label>完成条件<textarea maxlength="2000" v-model="criteria" rows="3"></textarea></label>
        <button class="primary" :disabled="busy">确认加入任务清单</button>
    </form>
    <form v-else @submit.prevent="submit()">
        <label>下次跟进日期<input type="date" v-model="date" :required="waiting || !!time"></label>
        <label>具体时间（选填）<input type="time" v-model="time"></label>
        <label class="checkline"><input type="checkbox" v-model="waiting">等待对方回复，到点复查</label>
        <div class="actions"><button class="primary" :disabled="busy">保存提醒</button>
            <button v-if="!row.handled" type="button" class="secondary" :disabled="busy" @click="submit(true)">标记已处理</button></div>
    </form>
</dialog>
</template>
