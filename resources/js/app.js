import { createApp, h } from "vue";
import { createInertiaApp } from "@inertiajs/vue3";
import Bench from "./Pages/Bench.vue";
import "../css/app.css";
createInertiaApp({
    resolve: () => Bench,
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
});
