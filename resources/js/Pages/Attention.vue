<script setup>
import { computed, onMounted, onBeforeUnmount, ref, watch } from "vue";
import BenchTable from "./BenchTable.vue";
const props = defineProps({projects:Array, request:Function, version:Number, target:String, today:String});
const emit = defineEmits(["followup","task"]);
const rows = ref([]), prefs = ref(null), all = ref(false), filter = ref(""), problem = ref(""), message = ref("");
const editing = ref(null), until = ref(""), snoozeDialog = ref(null), busy = ref(false);
const native = window.webkit?.messageHandlers?.benchNotifications;
const names = computed(() => new Map(props.projects.map(p=>[p.id,p.name])));
const groups = {blocked:"执行受阻", followup:"约定跟进", waiting:"等待回复", review:"待我验收", task:"计划到期", suggestion:"建议安排"};
const options = computed(()=> rows.value.filter(r=>!filter.value || r.kind === filter.value).map(r=>({...r,project:names.value.get(r.project_id),when:[r.date,r.remind_time].filter(Boolean).join(" ") || "未定期"})));

let requestNo=0, timer, lastOpened="";
async function load() {
    const n=++requestNo;
    try {
        const res=await fetch("/attention",{headers:{Accept:"application/json"}});
        if(!res.ok)throw Error("暂时无法读取待处理事项");
        const data=await res.json();
        if(n!==requestNo)return;
        rows.value=data.rows;
        if(!prefs.value)prefs.value={...data.settings,enabled:!!data.settings.enabled};
        if(props.target && props.target !== "settings" && props.target !== lastOpened) {
            const item=rows.value.find(r=>r.id===props.target);
            lastOpened=props.target;
            if(item)open(item); else message.value="这条提醒已处理或改期。";
        }
    } catch(e) { if(n===requestNo) problem.value=e.message; }
}
function open(row) { if(row.item_key)emit("followup",row); else emit("task",row.task_id); }
async function decide(row,action) {
    if(busy.value)return;
    busy.value=true;
    try {
        await props.request("/attention/decide","POST",{id:row.id,action,until:action==="snooze"?until.value:null});
        snoozeDialog.value?.close(); editing.value=null; message.value=action==="snooze"?"已延后提醒":"已收起这条建议";
        await load();
    } catch(e){problem.value=e.message;} finally{busy.value=false;}
}
function snooze(row) {
    editing.value=row;
    const day=new Date(props.today+"T12:00:00Z");day.setUTCDate(day.getUTCDate()+1);
    until.value=day.toISOString().slice(0,10)+"T09:00";
    snoozeDialog.value.showModal();
}
async function savePrefs(){
    busy.value=true;
    try {
        if(prefs.value.enabled && native) {
            const result=await native.postMessage("authorize");
            if(result!=="allowed")throw Error("请在「系统设置 → 通知 → 我的工作台」允许通知后再次保存。");
        }
        await props.request("/attention/settings","PATCH",prefs.value);
        message.value=prefs.value.enabled?"已保存桌面提醒设置":"已关闭桌面通知";problem.value="";
    }catch(e){problem.value=e.message;}finally{busy.value=false;}
}
watch(()=>[props.version,props.target],load);
onMounted(()=>{load();timer=setInterval(()=>{if(!document.hidden)load();},20000);});
onBeforeUnmount(()=>{requestNo++;clearInterval(timer);});
</script>
<template>
<div class="titlebar"><div><h1>需要我处理</h1><small v-if="prefs">{{rows.filter(r=>r.kind!=='suggestion').length}} 项需处理 · {{rows.filter(r=>r.kind==='suggestion').length}} 项建议</small></div><button class="textbtn" @click="all=!all">{{all?'先看三项':'查看全部 · '+rows.length}}</button></div>
<p v-if="message" role="status">{{message}}</p><p v-if="problem" class="alert" role="alert">{{problem}}</p>
<section class="card"><BenchTable :rows="options" :preview-limit="all || filter ? 0 : 3" :columns="[['title','事项'],['project','项目'],['reason','为何提醒'],['when','约定日期']]" search-label="搜索全部待处理事项" >
    <template #filters><select v-model="filter" aria-label="按提醒原因筛选"><option value="">所有原因</option><option v-for="(label,key) in groups" :key="key" :value="key">{{label}}</option></select></template>
    <template #title="{row}"><button class="row-link" @click="open(row)">{{row.title}}</button></template>
    <template #actions="{row}"><button class="textbtn" @click="snooze(row)">稍后</button>
        <button v-if="row.kind==='suggestion'" class="textbtn" :disabled="busy" @click="decide(row,'dismiss')">暂不关注</button>
        <button v-if="row.item_key && !row.task_id" class="textbtn" @click="$emit('followup',row,'arrange')">安排</button>
        <button v-if="row.item_key && row.task_id" class="textbtn" @click="$emit('task',row.task_id)">任务</button></template>
</BenchTable></section>
<details class="card reminder-settings" v-if="prefs" :open="target==='settings' || undefined"><summary>桌面提醒设置</summary>
    <form @submit.prevent="savePrefs">
        <label class="checkline"><input type="checkbox" v-model="prefs.enabled" :disabled="!native && !prefs.enabled">启用 Mac 桌面通知</label>
        <small v-if="!native">首次启用请在 Mac 的「我的工作台」应用中打开此页。</small>
        <label>工作日摘要<input required type="time" v-model="prefs.digest_at"></label>
        <label>静音开始<input required type="time" v-model="prefs.quiet_start"></label><label>静音结束<input required type="time" v-model="prefs.quiet_end"></label>
        <button class="secondary" :disabled="busy">保存提醒设置</button>
    </form>
</details>
<dialog ref="snoozeDialog" class="bench-dialog" aria-label="稍后提醒"><form v-if="editing" @submit.prevent="decide(editing,'snooze')">
    <h2>稍后提醒</h2><p>{{editing.title}}</p><label>再提醒我的时间<input required type="datetime-local" v-model="until"></label>
    <p v-if="problem" class="alert">{{problem}}</p>
    <div class="actions"><button class="primary" :disabled="busy">确认延后</button><button type="button" class="secondary" @click="snoozeDialog.close()">取消</button></div>
</form></dialog>
</template>
