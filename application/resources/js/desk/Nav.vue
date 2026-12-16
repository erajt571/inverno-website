<script setup lang="ts">
defineProps<{ active: string }>()
const links = [
  ['home', 'Home', 'M3 10 12 3l9 7v11h-6v-7H9v7H3Z'],
  ['orders', 'Orders', 'M5 7h14l2 14H3L5 7ZM9 9V6a3 3 0 0 1 6 0v3'],
  ['stock', 'Stock', 'M3 7l9-4 9 4-9 4ZM3 7v10l9 4 9-4V7M12 11v10M7 5l9 4'],
  ['website', 'Website', 'M3 4h18v16H3ZM3 9h18M9 9v11'],
  ['payments', 'Payments', 'M3 5h18v14H3ZM3 10h18M7 15h3'],
  ['insights', 'Insights', 'M4 20V10m6 10V4m6 16v-7m4 7H2'],
  ['settings', 'Settings', 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM12 2v3m0 14v3M2 12h3m14 0h3'],
  ['session', 'More', 'M4 12h2m5 0h2m5 0h2'],
]
</script>
<template>
  <nav aria-label="Studio" class="studioNav">
    <div class="brand">INVERNO<small>STUDIO</small></div>
    <a
      v-for="[url, title, icon] in links"
      :key="url"
      :class="{ wide: ['payments', 'insights', 'settings'].includes(url) }"
      :href="'/' + url"
      :aria-current="url === active ? 'page' : undefined"
    >
      <svg
        aria-hidden="true"
        width="21"
        height="21"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-linecap="round"
        stroke-linejoin="round"
        stroke-width="1.6"
      >
        <path :d="icon" />
      </svg>
      <template v-if="url === 'stock'"
        ><span class="narrow">Stock</span
        ><span class="wide">Inventory</span></template
      >
      <template v-else>{{ title }}</template></a
    >
  </nav>
</template>
<style>
.studioNav a {
  gap: 13px;
  align-items: center;
  margin: 3px 0;
  font-weight: 500;
  min-height: 48px;
}
.studioNav .narrow {
  display: none;
}
.studioNav .brand {
  margin: 14px 13px 44px;
}
.studioNav .brand small {
  letter-spacing: 4px;
  font-size: 10px;
  margin-top: 4px;
}
.studioNav a:hover {
  background: #3b4735;
}
@media (max-width: 760px) {
  .shell:has(.studioNav) {
    display: block;
  }
  nav.studioNav {
    position: fixed;
    inset: auto 0 0;
    z-index: 5;
    width: 100%;
    height: auto;
    display: flex;
    padding: 5px 4px calc(5px + env(safe-area-inset-bottom));
  }
  nav.studioNav a {
    flex: 1;
    flex-direction: column;
    justify-content: center;
    margin: 0;
    gap: 3px;
    padding: 4px 0;
    font-size: 11px;
  }
  .studioNav .brand,
  .studioNav .wide {
    display: none;
  }
  .studioNav .narrow {
    display: inline;
  }
  .shell .save {
    bottom: calc(58px + env(safe-area-inset-bottom));
  }
  html {
    scroll-padding-bottom: calc(82px + env(safe-area-inset-bottom));
  }
}
</style>
