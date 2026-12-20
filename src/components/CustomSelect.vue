<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';

const props = defineProps({
  modelValue: { type: [String, Number, null], default: '' },
  options: { type: Array, default: () => [] }, // [{ value, label, sub?, color?, right? }]
  placeholder: { type: String, default: 'Выбрать' },
});

const emit = defineEmits(['update:modelValue']);

const open = ref(false);
const rootRef = ref(null);

const activeOption = computed(() =>
  props.options.find((o) => String(o.value) === String(props.modelValue)) || null
);

function selectOpt(opt) {
  emit('update:modelValue', opt.value);
  open.value = false;
}

function handleOutside(e) {
  if (open.value && rootRef.value && !rootRef.value.contains(e.target)) {
    open.value = false;
  }
}

function handleKey(e) {
  if (e.key === 'Escape') open.value = false;
}

onMounted(() => {
  document.addEventListener('pointerdown', handleOutside);
  document.addEventListener('keydown', handleKey);
});

onUnmounted(() => {
  document.removeEventListener('pointerdown', handleOutside);
  document.removeEventListener('keydown', handleKey);
});
</script>

<template>
  <div ref="rootRef" class="cselect">
    <button
      type="button"
      class="cselect-trigger"
      :class="{ open }"
      :aria-expanded="open"
      @click="open = !open"
    >
      <span class="cselect-main">
        <span
          v-if="activeOption?.color"
          class="team-swatch"
          :style="{ backgroundColor: activeOption.color, height: '16px' }"
        ></span>
        <span class="cselect-text">
          <span class="cselect-label">{{ activeOption ? activeOption.label : placeholder }}</span>
          <span v-if="activeOption?.sub" class="cselect-sub">{{ activeOption.sub }}</span>
        </span>
      </span>
      <svg class="cselect-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
    </button>

    <div v-if="open" class="cselect-menu" role="listbox">
      <button
        v-for="opt in options"
        :key="opt.value"
        type="button"
        class="cselect-item"
        :class="{ active: String(opt.value) === String(modelValue) }"
        role="option"
        @click="selectOpt(opt)"
      >
        <span class="cselect-main">
          <span
            v-if="opt.color"
            class="team-swatch"
            :style="{ backgroundColor: opt.color, height: '18px' }"
          ></span>
          <span class="cselect-text">
            <span class="cselect-label">{{ opt.label }}</span>
            <span v-if="opt.sub" class="cselect-sub">{{ opt.sub }}</span>
          </span>
        </span>
        <span v-if="opt.right" class="mono cselect-right">{{ opt.right }}</span>
      </button>
    </div>
  </div>
</template>
