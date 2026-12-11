<script setup>
import { Link } from '@inertiajs/vue3';
import { useMessengerUnread } from '@/Composables/useMessengerUnread';

// Ikona wiadomości z licznikiem nieprzeczytanych (menu albo pływająca w rogu - floating).
// Licznik i odpytywanie są wspólne dla wszystkich ikon (useMessengerUnread).
defineProps({
    dark: { type: Boolean, default: false },
    floating: { type: Boolean, default: false },
});

const { count } = useMessengerUnread();
</script>

<template>
    <Link
        :href="route('messages.index')"
        :title="__('messenger.title')"
        class="relative inline-flex items-center transition-all"
        :class="floating
            ? 'group gap-0 hover:gap-3 p-3 hover:px-5 bg-[#0A2C5C] hover:bg-[#00a0e3] text-white rounded-full shadow-2xl shadow-blue-900/30 border-4 border-white duration-500 hover:scale-110 active:scale-95'
            : ['p-2.5 rounded-2xl duration-200', dark ? 'text-white/70 hover:text-white hover:bg-white/10' : 'text-gray-500 hover:text-[#0A2C5C] hover:bg-blue-50/50']"
    >
        <!-- W wersji pływającej licznik trzyma się ikony (jak w koszyku); w menu wrapper jest przezroczysty dla układu -->
        <span :class="floating ? 'relative flex flex-shrink-0' : 'contents'">
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" :class="floating ? 'w-5 h-5' : 'w-6 h-6'">
            <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H8.25m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0H12m4.125 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 0 1-2.555-.337A5.972 5.972 0 0 1 5.41 20.97a5.969 5.969 0 0 1-.474-.065 4.48 4.48 0 0 0 .978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25Z" />
        </svg>
        <span v-if="count > 0" :class="floating ? '-top-2 -right-2' : 'top-1 right-1'" class="absolute inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-black leading-none text-white bg-red-600 rounded-lg shadow-sm border-2 border-white">
            {{ count > 99 ? '99+' : count }}
        </span>
        </span>
        <span v-if="floating" class="max-w-0 overflow-hidden group-hover:max-w-xs transition-all duration-500 ease-in-out whitespace-nowrap text-xs font-black uppercase tracking-[0.2em]">
            {{ __('messenger.title') }}
        </span>
    </Link>
</template>
