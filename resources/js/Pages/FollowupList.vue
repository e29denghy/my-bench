<script setup>
import {ref, computed, watch} from "vue";
import BenchTable from "./BenchTable.vue";
const props=defineProps({projects:Array, version:String, projectId:Number, request:Function});
defineEmits(["arrange","remind"]);
const items=ref([]), error=ref(""), status=ref(""), selectedProject=ref(""), loading=ref(true), saving=ref(false);
const missing=ref([]), replacements=ref({}), revision=ref(0);
async function reconnect(row){
    try{
        await props.request("/knowledge/projects/"+row.project_id+"/followups/"+replacements.value[row.project_id+':'+row.item_key]+"/relink","POST",{previous:row.item_key});
        revision.value++;
    }catch(e){error.value=e.message;}
}
const columns=[["title","跟进事项"],["project","项目"],["source_date","来源日期"],["followup_date","跟进日期"],["priority","优先级"],["state","状态"]];
const names=computed(()=>new Map(props.projects.map(p=>[p.id,p.name])));
const rows=computed(()=>items.value.filter(t=>(!props.projectId || t.project_id===props.projectId) && (!selectedProject.value || t.project_id===selectedProject.value) && (!status.value || t.status===status.value)).map(t=>({...t,id:t.project_id+":"+t.item_key,project:names.value.get(t.project_id),state:t.handled || t.task_status==="done"?"已处理":t.status==="doing"?"进行中":"待办"})));
watch(()=>[props.version, revision.value], async (_,old,cleanup)=>{
    const ctrl=new AbortController();cleanup(()=>ctrl.abort());
    try {
        const res=await fetch("/knowledge/followups",{headers:{Accept:"application/json"},signal:ctrl.signal});
        if(!res.ok) throw Error("跟进清单读取失败。");
        const data=await res.json();
        const unmatched=await fetch("/knowledge/followups/unmatched",{headers:{Accept:"application/json"},signal:ctrl.signal});
        if(unmatched.ok){ const old=await unmatched.json(); if(!ctrl.signal.aborted)missing.value=old.filter(r=>!props.projectId || props.projectId===r.project_id); }
        if(!ctrl.signal.aborted){items.value=data;error.value="";}
    }catch(e){if(!ctrl.signal.aborted)error.value=e.message;}
    finally{if(!ctrl.signal.aborted)loading.value=false;}
},{immediate:true});
async function save(row,event){
    const input=event.target, date=input.value || null;
    saving.value=true;
    try{
        await props.request("/knowledge/projects/"+row.project_id+"/followups/"+row.item_key,"PATCH",{followup_date:date});
        const item=items.value.find(t=>t.item_key===row.item_key && t.project_id===row.project_id);
        if(item){item.followup_date=date;if(!date){item.remind_time=null;item.waiting=false;}}
        error.value="";
    }catch(e){error.value=e.message;input.value=row.followup_date || "";}
    finally{saving.value=false;}
}
</script>
<template>
    <section class="card">
        <div v-if="error" class="alert" role="alert">{{error}}</div><div v-if="loading" class="empty">正在读取当前跟进…</div>
        <BenchTable v-else :rows="rows" :columns="columns" initial-sort="followup_date" search-label="搜索事项、项目、日期或优先级">
            <template #filters>
                <select v-if="!projectId" v-model="selectedProject" aria-label="筛选项目"><option value="">全部项目</option><option v-for="p in projects.filter(p=>items.some(t=>t.project_id===p.id))" :key="p.id" :value="p.id">{{p.name}}</option></select>
                <select v-model="status" aria-label="筛选状态"><option value="">全部状态</option><option value="doing">进行中</option><option value="todo">待办</option></select>
            </template>
            <template #title="{row}"><details class="row-details"><summary>{{row.title}}</summary><p>{{row.title}}</p><small>{{row.file}} · 第 {{row.line}} 行</small></details></template>
            <template #source_date="{row}"><span :title="row.date_basis">{{row.source_date || '未注明'}}</span><small v-if="row.date_basis">{{row.date_basis}}</small></template>
            <template #followup_date="{row}"><input type="date" :aria-label="'跟进日期 '+row.title" :value="row.followup_date || ''" :disabled="saving" @change="save(row,$event)" /></template>
            <template #actions="{row}"><button class="textbtn" @click="$emit('remind',row)">提醒</button>
                <button class="textbtn" @click="$emit('arrange', row)">{{row.task_id?'查看任务':'安排'}}</button></template>
        </BenchTable>
        <details v-if="missing.length" class="reminder-settings"><summary>待核对的来源变更 · {{missing.length}}</summary>
        <form v-for="old in missing" :key="old.project_id+old.item_key" @submit.prevent="reconnect(old)">
            <label>{{old.source_title}} · {{names.get(old.project_id)}}<select required v-model="replacements[old.project_id+':'+old.item_key]"><option value="">选择同一事项的新标题</option><option v-for="r in items.filter(r=>r.project_id===old.project_id)" :key="r.item_key" :value="r.item_key">{{r.title}}</option></select></label><button class="secondary">确认重新关联</button>
        </form></details>
    </section>
</template>
