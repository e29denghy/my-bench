<script setup>
import { ref, watch } from "vue";
const props = defineProps({ id: Number, version: String });

const data = ref(null);
const error = ref("");

watch([() => props.id, () => props.version], async ([id], old, cleanup) => {
    if (old[0] !== id) { data.value = null; }
    error.value = "";
    const abort = new AbortController();
    cleanup(() => abort.abort());
    try {
        const res = await fetch("/knowledge/projects/" + id, { headers: { Accept: "application/json" }, signal: abort.signal });
        if (!res.ok) throw Error("无法读取项目知识库。");
        const body = await res.json();
        if (!abort.signal.aborted) data.value = body;
    } catch (e) {
        if (!abort.signal.aborted) error.value = e.message;
    }
}, { immediate: true });
</script>
<template>
    <section class="card digest">
        <div class="cardhead"><h2>本地项目摘要</h2></div>
        <p v-if="error" role="alert">{{ error }}</p>
        <div v-if="data" class="digest-project">
            <small>{{ data.source }}<template v-if="!data.available"> · 来源已移出，以下为上次同步内容</template></small>
            <p>{{ data.summary || "知识库尚无状态说明。" }}</p>
        </div>
    </section>
</template>
