<script setup>
/** The legend of the finder's keys: each group lists its keys with what they do. Keep it in step with the key handlers of the till. */
const SHORTCUT_GROUPS = [
    {
        title: 'Cari barang',
        shortcuts: [
            ['F2', 'ke kolom cari'],
            ['12*', 'jumlah sebelum scan'],
            ['↑ ↓', 'pilih barang'],
            ['← →', 'pilih satuan'],
            ['Enter', 'tambahkan'],
            ['Alt+1…9', 'akses cepat'],
        ],
    },
    {
        title: 'Baris keranjang',
        shortcuts: [
            ['Tab', 'jumlah barang terakhir'],
            ['Shift+Tab', 'pilih baris'],
            ['Enter', 'ubah jumlah dan satuan'],
            ['Shift+Enter', 'ubah campuran tinting'],
            ['Esc', 'kembali'],
            ['+ −', 'jumlah'],
            ['← →', 'satuan'],
            ['Delete', 'hapus baris'],
        ],
    },
    {
        title: 'Transaksi',
        shortcuts: [
            ['F9 / End', 'bayar'],
            ['F4', 'tahan / panggil'],
            ['F8', 'kosongkan'],
            ['F7', 'inden'],
            ['F6', 'cat tinting'],
        ],
    },
];
</script>

<template>
    <q-icon name="keyboard" size="20px" class="finder__keys-icon" aria-label="Pintasan keyboard">
        <q-tooltip class="keys-tip" anchor="bottom right" self="top right" :delay="150" max-width="700px">
            <div class="keys">
                <section v-for="group in SHORTCUT_GROUPS" :key="group.title" class="keys__group">
                    <h3>{{ group.title }}</h3>
                    <dl>
                        <div v-for="[key, action] in group.shortcuts" :key="key">
                            <dt>
                                <kbd>{{ key }}</kbd>
                            </dt>
                            <dd>{{ action }}</dd>
                        </div>
                    </dl>
                </section>
            </div>
        </q-tooltip>
    </q-icon>
</template>

<style scoped>
.finder__keys-icon {
    color: var(--app-mute);
    cursor: help;
}

/* The legend of the keyboard shortcuts, shown as a tooltip of the keyboard icon in the search box. */
.keys {
    display: grid;
    grid-template-columns: repeat(3, max-content);
    gap: 8px 24px;
    padding: 4px 2px;
}

.keys__group h3 {
    margin: 0 0 4px;
    color: var(--app-ink-soft);
    font-size: 12px;
    font-weight: 600;
}

.keys__group dl {
    margin: 0;
}

.keys__group dl > div {
    display: flex;
    align-items: baseline;
    gap: 8px;
    padding: 1px 0;
}

.keys__group dt {
    flex: 0 0 74px;
}

.keys__group dd {
    margin: 0;
    color: var(--app-mute);
    font-size: 12px;
}

.keys__group kbd {
    padding: 1px 5px;
    border: 1px solid var(--app-line);
    border-radius: 4px;
    background: #f3f4f6;
    color: var(--app-ink-soft);
    font-family: inherit;
    font-size: 11px;
    white-space: nowrap;
}
</style>

<style>
/* A tooltip is drawn outside the page, so its look is not scoped; the class is unique to this tooltip. */
.q-tooltip.keys-tip {
    padding: 10px 14px;
    border: 1px solid var(--app-line);
    background: var(--app-surface);
    box-shadow: 0 6px 20px rgb(0 0 0 / 14%);
    color: var(--app-ink);
}
</style>
