<script setup>
import { computed } from 'vue';
import { describeChange } from '../Composables/describeChange';

const props = defineProps({
    /** The comparison with the period before, `{from, to, change_percent}`; undefined while the server is still working it out. */
    comparison: { type: Object, default: undefined },
    /** Which figure of `change_percent` this line is about. */
    field: { type: String, required: true },
    /** The figure is a cost, so a rise is told in the colour of bad news. */
    isRiseBad: { type: Boolean, default: false },
    /** Whether the line names the period it compares with; a page that names it once for all its figures leaves it out. */
    isRangeShown: { type: Boolean, default: true },
});

const dayFormat = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short' });
const asLocalDate = (isoDay) => new Date(`${isoDay}T00:00:00`);

const change = computed(() => describeChange(props.comparison?.change_percent[props.field], { isRiseBad: props.isRiseBad }));

const range = computed(() => `${dayFormat.format(asLocalDate(props.comparison.from))} – ${dayFormat.format(asLocalDate(props.comparison.to))}`);
</script>

<template>
    <q-skeleton v-if="!comparison" type="text" width="60%" />
    <span v-else class="period-change" :class="`period-change--${change.tone}`">{{ change.text }}<template v-if="isRangeShown"> dibanding {{ range }}</template></span>
</template>

<style scoped>
.period-change {
    display: block;
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
}

.period-change--up {
    color: var(--q-positive);
}

.period-change--down {
    color: var(--q-negative);
}
</style>
