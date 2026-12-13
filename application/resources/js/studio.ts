import { createApp, h, type DefineComponent } from 'vue'
import { createInertiaApp } from '@inertiajs/vue3'
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers'

const pages = import.meta.glob<DefineComponent>('./*.vue', { import: 'default' })

void createInertiaApp({
    progress: false,
    resolve: name => resolvePageComponent('./' + name + '.vue', pages),
    setup: ({ el, App, props, plugin }) => {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el)
    },
})
