<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    modelValue: { type: [String, Number], default: null },
    /** The choices as { id, name }. */
    options: { type: Array, required: true },
    /** Whether a name typed that matches no choice, followed by Enter, asks to make a new one (the `create` event). */
    isCreatable: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'create']);

const visibleOptions = ref(props.options);

watch(
    () => props.options,
    (options) => {
        visibleOptions.value = options;
    },
);

/** @param {string} typed what was typed in the box; an empty box shows every choice again */
function filterOptions(typed, update) {
    update(() => {
        const needle = typed.trim().toLowerCase();

        visibleOptions.value = props.options.filter((option) => option.name.toLowerCase().includes(needle));
    });
}

/**
 * Enter on a name that is already a choice picks it; a new name is handed to the page to make (the box is cleared, since
 * nothing is chosen until the page has made it).
 *
 * @param {string} typed
 * @param {Function} done Quasar's callback: given the option to pick, or nothing to leave the choice as it is
 */
function createFromTyped(typed, done) {
    const name = typed.trim();
    const existing = props.options.find((option) => option.name.toLowerCase() === name.toLowerCase());

    if (existing) {
        done(existing, 'add-unique');

        return;
    }

    if (name !== '') {
        emit('create', name);
    }

    done();
}
</script>

<template>
    <q-select
        :model-value="modelValue"
        :options="visibleOptions"
        option-value="id"
        option-label="name"
        emit-value
        map-options
        outlined
        use-input
        hide-selected
        fill-input
        input-debounce="0"
        v-bind="isCreatable ? { onNewValue: createFromTyped } : {}"
        @filter="filterOptions"
        @update:model-value="$emit('update:modelValue', $event)"
    >
        <template #no-option>
            <q-item>
                <q-item-section class="text-grey">{{ isCreatable ? 'Tidak ditemukan. Ketik nama lalu Enter untuk menambah baru' : 'Tidak ditemukan' }}</q-item-section>
            </q-item>
        </template>
    </q-select>
</template>
