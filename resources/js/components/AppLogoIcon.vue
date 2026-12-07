<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="136 136 240 240"
        :class="className"
        v-bind="$attrs"
    >
        <!-- As três barras do ícone do app (public/favicon.svg), na cor do texto. -->
        <rect
            x="136"
            y="276"
            width="64"
            height="100"
            rx="16"
            fill="currentColor"
        />
        <rect
            x="224"
            y="216"
            width="64"
            height="160"
            rx="16"
            fill="currentColor"
        />
        <rect
            x="312"
            y="136"
            width="64"
            height="240"
            rx="16"
            fill="currentColor"
        />
    </svg>
</template>
