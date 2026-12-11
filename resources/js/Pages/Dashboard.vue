<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import {usePermission} from "@/Composables/usePermission.js";
import AdminDashboard from '@/Components/Dashboard/AdminDashboard.vue';
import WorkerDashboard from '@/Components/Dashboard/WorkerDashboard.vue';
import RecruitDashboard from '@/Components/Dashboard/RecruitDashboard.vue';
import FirmDashboard from '@/Components/Dashboard/FirmDashboard.vue';
import SupportDrawer from '@/Components/SupportDrawer.vue';
import __ from "@/lang.js";
import {ref} from 'vue';
const {hasRole} = usePermission();

const showSupportDrawer = ref(false);

const props = defineProps({
    chartRecruit: Object,
    chartFirm: Object,
    lastAplications: Object,
    otherAplications: Object,
    notifications: Array,
    packages: Array,
    additionalServices: Array,
    countQuestions: Number,
    countBanners: Number,
    countArticles: Number,
    countSocialMedia: Number,
    recruitsCount: Number,
    projectsCount: Number,
    aplicationCount: Number,
    viewCount: Number,
    certificate: Object,
    adminData: Object,
    adminBanner: Object,
});
</script>

<template>
    <AppLayout :title="__('translate.dashboard')">
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{__('translate.dashboard')}}
            </h2>
        </template>

        <div class="py-12">
                <AdminDashboard v-if="hasRole('admin')"
                                :countQuestions="countQuestions"
                                :countBanners="countBanners"
                                :countArticles="countArticles"
                                :countSocialMedia="countSocialMedia"
                                :stats="adminData?.stats"
                                :alerts="adminData?.alerts"
                                :queue="adminData?.queue"
                                :events="adminData?.events" />
                <WorkerDashboard v-else-if="hasRole('worker')" :notifications="notifications" :lastAplications="lastAplications" :otherAplications="otherAplications" />
                <RecruitDashboard v-else-if="hasRole('recruit') && !hasRole('firm')" :adminBanner="adminBanner" :applications="otherAplications" :notifications="notifications" :projects="chartRecruit?.projects || []" :chartData="chartRecruit?.data || null" :lastAplications="chartRecruit?.applications" || []/>
                <FirmDashboard v-else-if="hasRole('firm')" :adminBanner="adminBanner" :firmData="chartFirm" :aplicationCount="aplicationCount" :viewCount="viewCount" :projectsCount="projectsCount" :recruitsCount="recruitsCount" :chartData="chartFirm?.recruits || null"  :chartDataApp="chartFirm?.aplications || null" :chartDataInvoices="chartFirm?.lastInvoices"  :notifications="notifications" :packages="packages" :additionalServices="additionalServices" :certificate="chartFirm?.certificate || null"/>

                <!-- Zgłoszenia (dawniej pływający przycisk w rogu) - otwiera panel po prawej -->
                <div v-if="!hasRole('admin') && (hasRole('firm') || hasRole('worker') || hasRole('recruit'))"
                     class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-10">
                    <div class="flex flex-col sm:flex-row items-center justify-between gap-4 p-6 bg-white border border-gray-100 rounded-3xl shadow-sm">
                        <p class="text-sm font-bold text-[#0A2C5C]">{{ __('translate.how_can_we_help') }}</p>
                        <button type="button"
                                @click="showSupportDrawer = true"
                                class="inline-flex items-center gap-2 px-6 py-3 bg-[#0A2C5C] hover:bg-[#00a0e3] text-white text-xs font-black uppercase tracking-widest rounded-2xl shadow-lg shadow-blue-900/20 transition-all active:scale-95">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="w-5 h-5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 0 1 .865-.501 48.172 48.172 0 0 0 3.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0 0 12 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018Z" />
                            </svg>
                            {{ __('translate.support_tickets') }}
                        </button>
                    </div>
                </div>
        </div>

        <SupportDrawer v-if="!hasRole('admin')" :show="showSupportDrawer" @close="showSupportDrawer = false" />
    </AppLayout>
</template>
