<script setup>
import { computed } from 'vue';
import { code128Bars } from '../Composables/code128';
import { ean13Bars, isEan13 } from '../Composables/ean13';

const props = defineProps({
    /** The text to encode: a packaging barcode of 13 digits is drawn as EAN-13 (the smallest), anything else as Code 128 (printable ASCII, case kept). */
    value: { type: String, required: true },
    height: { type: Number, default: 34 },
    /** Size of one printer dot in millimetres: the bars are drawn in whole dots, which a driver prints sharp where a stretched bar is blurred. */
    dotMm: { type: Number, required: true },
    /** The widest the barcode may be in millimetres; the module (dots per narrow bar) is the thickest that fits. */
    maxWidthMm: { type: Number, default: Infinity },
});

/** Dots per module, thickest first; one dot (0.125 mm) is the last resort and scans poorly. */
const DOTS_PER_MODULE = [3, 2, 1];

const barcode = computed(() => (isEan13(props.value) ? ean13Bars(props.value) : code128Bars(props.value)));

const moduleMm = computed(() => {
    const dots = DOTS_PER_MODULE.find((candidate) => barcode.value.totalModules * candidate * props.dotMm <= props.maxWidthMm) ?? DOTS_PER_MODULE.at(-1);

    return dots * props.dotMm;
});
</script>

<template>
    <svg
        class="barcode"
        :viewBox="`0 0 ${barcode.totalModules} 10`"
        preserveAspectRatio="none"
        shape-rendering="crispEdges"
        :height="height"
        :style="{ width: `${barcode.totalModules * moduleMm}mm` }"
        role="img"
        :aria-label="`Barcode ${value}`"
    >
        <rect v-for="(bar, index) in barcode.bars" :key="index" :x="bar.x" y="0" :width="bar.width" height="10" fill="#000" />
    </svg>
</template>

<style scoped>
.barcode {
    display: block;
    max-width: 100%;
}
</style>
