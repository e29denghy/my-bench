<script setup>
import { computed, ref, watch } from "vue";
const props = defineProps({ rows: Array, columns: Array, previewLimit:Number, initialSort: String, descending: Boolean, searchLabel: {type: String, default:"搜索列表"}, pageSize:{type:Number,default:10} });
const query = ref(""), sort = ref(props.initialSort || ""), desc = ref(props.descending), page = ref(1);
const collator = new Intl.Collator("zh-CN", { numeric: true, sensitivity:"base" });
const filtered = computed(() => {
    const needle = query.value.trim().toLocaleLowerCase();
    const rows = props.rows.filter(row => !needle || props.columns.some(([key]) => String(row[key] ?? "").toLocaleLowerCase().includes(needle)));
    if (sort.value) rows.sort((a,b) => {
        const left = a[sort.value], right = b[sort.value];
        if (left == null || left === "") return right == null || right === "" ? 0 : 1;
        if (right == null || right === "") return -1;
        return collator.compare(String(left), String(right)) * (desc.value ? -1 : 1);
    });
    return rows;
});
const shown = computed(()=> props.previewLimit && !query.value.trim() ? filtered.value.slice(0,props.previewLimit) : filtered.value);
const pages = computed(() => Math.max(1, Math.ceil(shown.value.length / props.pageSize)));
const visible = computed(() => shown.value.slice((page.value-1)*props.pageSize, page.value*props.pageSize));
watch([sort, desc, query], () => { page.value=1; });
watch(pages, max => { if (page.value>max) page.value=max; });
function order(key) {
    desc.value = sort.value === key ? !desc.value : false;
    sort.value = key;
}
</script>
<template>
    <div class="bench-list">
        <div class="list-tools">
            <input class="tasksearch" type="search" :aria-label="searchLabel" :placeholder="searchLabel" v-model="query" />
            <slot name="filters" />
            <small>{{ filtered.length }} 项</small>
        </div>
        <div class="table-scroll">
            <table><thead><tr>
                <th v-for="[key,label] in columns" :key="key" :aria-sort="key !== sort ? 'none' : desc ? 'descending' : 'ascending'">
                    <button @click="order(key)">{{ label }} <span aria-hidden="true">{{ key !== sort ? '↕' : desc ? '↓' : '↑' }}</span></button>
                </th>
                <th v-if="$slots.actions">操作</th>
            </tr></thead><tbody>
                <tr v-for="row in visible" :key="row.id">
                    <td v-for="[key] in columns" :key="key"><slot :name="key" :row="row">{{ row[key] ?? '—' }}</slot></td>
                    <td v-if="$slots.actions"><slot name="actions" :row="row" /></td>
                </tr>
                <tr v-if="!visible.length"><td :colspan="columns.length+($slots.actions ? 1 : 0)" class="list-empty">没有符合条件的记录</td></tr>
            </tbody></table>
        </div>
        <div class="list-pages"><button :disabled="page===1" @click="page--">上一页</button><span>{{ page }} / {{ pages }}</span><button :disabled="page>=pages" @click="page++">下一页</button></div>
    </div>
</template>
