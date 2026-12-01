@php
    $currentRouteName = request()->route()?->getName() ?? '';
    $isCreateRoute = str_ends_with($currentRouteName, '.create');

    $pwaPageKey = match (true) {
        request()->routeIs('shipment.outgoing.*') => 'shipment.outgoing',
        request()->routeIs('shipmentpackage.outgoing.*') => 'shipmentpackage.outgoing',
        request()->routeIs('shipment.incoming.*') => 'shipment.incoming',
        request()->routeIs('customers.*') => 'customers',
        request()->routeIs('cash.ledger.*') => 'cash.ledger',
        request()->routeIs('passengers.*') => 'passengers',
        request()->routeIs('trips.*') => 'trips',
        default => '',
    };
@endphp

<div x-data="{
    pageKey: '{{ $pwaPageKey }}',
    get hasStore() {
        return typeof $store !== 'undefined' && !!$store.pwa;
    },
    get pageItems() {
        if (!this.hasStore || !this.pageKey || typeof $store.pwa.getPendingForPage !== 'function') {
            return [];
        }
        const items = $store.pwa.getPendingForPage(this.pageKey);
        return Array.isArray(items) ? items : [];
    },
    formatTime(ts) {
        if (!ts) return '';
        try {
            const d = new Date(ts);
            if (isNaN(d.getTime())) return String(ts);
            return d.toLocaleTimeString('ar-YE', { hour: '2-digit', minute: '2-digit' }) + ' - ' + d.toLocaleDateString('ar-YE');
        } catch (e) {
            return String(ts);
        }
    },
    statusLabel(status) {
        if (status === 'syncing') return 'جاري المزامنة';
        if (status === 'failed' || status === 'error') return 'خطأ';
        return 'بانتظار الإنترنت';
    },
    parcelField(parcel, keys, fallback = '—') {
        if (!parcel) return fallback;
        for (const k of keys) {
            if (parcel[k] !== undefined && parcel[k] !== null && parcel[k] !== '') {
                return parcel[k];
            }
            if (parcel.payload && parcel.payload[k] !== undefined && parcel.payload[k] !== null && parcel.payload[k] !== '') {
                return parcel.payload[k];
            }
        }
        return fallback;
    }
}" dir="rtl" class="font-body">

    {{-- ================= A. الشريط العلوي لوضع عدم الاتصال بالإنترنت ================= --}}
    <div x-cloak x-show="$store.pwa && !$store.pwa.isOnline"
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="opacity-0 -translate-y-2"
        x-transition:enter-end="opacity-100 translate-y-0"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100 translate-y-0"
        x-transition:leave-end="opacity-0 -translate-y-2"
        class="mb-4 rounded-2xl border border-amber-300/80 bg-gradient-to-l from-amber-50 via-orange-50/95 to-amber-50/90 dark:from-amber-950/60 dark:via-slate-900/95 dark:to-amber-950/40 dark:border-amber-500/30 p-3.5 sm:px-5 sm:py-3.5 shadow-sm">
        <div class="flex flex-col gap-3 justify-between sm:flex-row sm:items-center">
            <div class="flex gap-3 items-start sm:items-center">
                <div class="flex justify-center items-center w-10 h-10 text-amber-700 bg-amber-200/70 rounded-xl dark:bg-amber-500/20 dark:text-amber-400 shrink-0">
                    <span class="material-symbols-outlined text-[22px]">cloud_off</span>
                </div>
                <div class="flex flex-col gap-0.5">
                    <div class="flex flex-wrap gap-2 items-center">
                        <p class="text-xs font-black leading-relaxed sm:text-sm text-slate-900 dark:text-amber-100">
                            وضع عدم الاتصال بالإنترنت — النظام يعمل محلياً بالكامل ويحفظ كافة عملياتك للمزامنة التلقائية
                        </p>
                        <span x-show="$store.pwa && $store.pwa.pendingCount > 0"
                            class="inline-flex gap-1 items-center px-2.5 py-0.5 text-[11px] font-black text-amber-900 bg-amber-200/80 rounded-full dark:bg-amber-500/25 dark:text-amber-200">
                            <span class="w-1.5 h-1.5 bg-amber-600 rounded-full animate-pulse dark:bg-amber-400"></span>
                            <span x-text="($store.pwa ? $store.pwa.pendingCount : 0) + ' عملية بالانتظار'"></span>
                        </span>
                    </div>
                </div>
            </div>

            <button type="button" @click="$store.pwa && $store.pwa.openDrawer()"
                class="inline-flex gap-1.5 justify-center items-center px-4 py-2 text-xs font-black text-amber-950 bg-amber-400/90 rounded-xl shadow-sm transition-all hover:bg-amber-400 active:scale-95 shrink-0 dark:bg-amber-500 dark:text-slate-950 dark:hover:bg-amber-400">
                <span class="material-symbols-outlined text-[18px]">inbox</span>
                <span>عرض الطابور</span>
            </button>
        </div>
    </div>

    {{-- ================= B. بطاقة العمليات المحفوظة محلياً الخاصة بالصفحة الحالية ================= --}}
    @if ($pwaPageKey !== '' && !$isCreateRoute)
        <div x-cloak x-show="pageItems.length > 0"
            x-transition:enter="transition ease-out duration-250"
            x-transition:enter-start="opacity-0 translate-y-1"
            x-transition:enter-end="opacity-100 translate-y-0"
            class="overflow-hidden mb-6 bg-white rounded-3xl border shadow-sm border-amber-200/80 dark:bg-boxdark dark:border-amber-500/25">
            <div class="flex flex-wrap gap-3 justify-between items-center px-5 py-4 border-b border-amber-100/80 bg-amber-50/60 dark:bg-amber-500/10 dark:border-gray-800">
                <div class="flex gap-3 items-center">
                    <div class="flex justify-center items-center w-9 h-9 text-amber-600 bg-amber-100 rounded-xl dark:bg-amber-500/20 dark:text-amber-400 shrink-0">
                        <span class="material-symbols-outlined text-[20px]">schedule_send</span>
                    </div>
                    <div>
                        <div class="flex gap-2 items-center">
                            <h3 class="text-sm font-black font-headline text-slate-900 dark:text-white">
                                عمليات محفوظة محلياً بانتظار المزامنة
                            </h3>
                            <span class="px-2 py-0.5 text-[11px] font-black text-amber-800 bg-amber-200/70 rounded-full dark:bg-amber-500/25 dark:text-amber-300"
                                x-text="pageItems.length"></span>
                        </div>
                        <p class="text-[11px] font-medium text-slate-500 dark:text-bodydark mt-0.5">
                            تم حفظ هذه السجلات على جهازك وستتم مزامنتها مع السيرفر فور توفر الاتصال
                        </p>
                    </div>
                </div>

                <div class="flex gap-2 items-center">
                    <button type="button"
                        x-show="$store.pwa && $store.pwa.isOnline"
                        @click="$store.pwa.syncNow()"
                        :disabled="$store.pwa && $store.pwa.isSyncing"
                        class="inline-flex gap-1.5 items-center px-4 py-2 text-xs font-black text-white bg-emerald-600 rounded-xl shadow-sm transition-all hover:bg-emerald-700 disabled:opacity-60 active:scale-95">
                        <span class="material-symbols-outlined text-[17px]"
                            :class="$store.pwa && $store.pwa.isSyncing ? 'animate-spin' : ''">sync</span>
                        <span x-text="$store.pwa && $store.pwa.isSyncing ? 'جاري المزامنة...' : 'مزامنة الآن'"></span>
                    </button>

                    <button type="button" @click="$store.pwa && $store.pwa.openDrawer()"
                        class="inline-flex gap-1 items-center px-3 py-2 text-xs font-bold rounded-xl border transition-colors text-slate-600 bg-white border-slate-200 hover:bg-slate-50 dark:bg-boxdark-2 dark:text-gray-200 dark:border-gray-700">
                        <span class="material-symbols-outlined text-[16px]">tune</span>
                        <span>إدارة الطابور</span>
                    </button>
                </div>
            </div>

            <div class="divide-y divide-slate-100 dark:divide-gray-800">
                <template x-for="item in pageItems" :key="item.operation_uuid || item.client_temp_id">
                    <div class="flex flex-col gap-3 justify-between p-4 transition-colors sm:px-5 sm:flex-row sm:items-center hover:bg-slate-50/70 dark:hover:bg-boxdark-2/50">
                        <div class="flex gap-3 items-start min-w-0">
                            <div class="flex justify-center items-center mt-0.5 w-10 h-10 rounded-xl shrink-0"
                                :class="{
                                    'bg-blue-50 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400': item.status === 'syncing',
                                    'bg-rose-50 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400': item.status === 'failed' || item.status === 'error',
                                    'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400': item.status !== 'syncing' && item.status !== 'failed' && item.status !== 'error'
                                }">
                                <span class="material-symbols-outlined text-[20px]"
                                    :class="item.status === 'syncing' ? 'animate-spin' : ''"
                                    x-text="item.status === 'syncing' ? 'sync' : ((item.status === 'failed' || item.status === 'error') ? 'error' : 'inventory_2')"></span>
                            </div>

                            <div class="flex flex-col gap-1 min-w-0">
                                <div class="flex flex-wrap gap-2 items-center">
                                    <span class="text-sm font-black truncate text-slate-800 dark:text-white"
                                        x-text="item.title || 'عملية محفوظة محلياً'"></span>

                                    <span x-show="item.temp_bond_number"
                                        class="px-2 py-0.5 font-mono text-[11px] font-black rounded-lg border text-primary bg-primary/10 border-primary/20"
                                        x-text="'#' + item.temp_bond_number"></span>

                                    <span class="inline-flex gap-1 items-center px-2 py-0.5 text-[10px] font-black rounded-full"
                                        :class="{
                                            'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300': item.status === 'syncing',
                                            'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300': item.status === 'failed' || item.status === 'error',
                                            'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300': item.status !== 'syncing' && item.status !== 'failed' && item.status !== 'error'
                                        }"
                                        x-text="statusLabel(item.status)"></span>
                                </div>

                                <p x-show="item.subtitle" class="text-xs font-medium truncate text-slate-500 dark:text-bodydark"
                                    x-text="item.subtitle"></p>

                                <p x-show="item.error" class="text-[11px] font-bold text-rose-600 dark:text-rose-400"
                                    x-text="item.error"></p>
                            </div>
                        </div>

                        <div class="flex flex-wrap gap-2 items-center shrink-0">
                            <template x-if="item.action === 'shipment.create' || pageKey === 'shipment.outgoing'">
                                <div class="flex gap-1.5 items-center">
                                    <button type="button"
                                        @click="$store.pwa.printOfflineReceipt(item, 'a5')"
                                        class="inline-flex gap-1 items-center px-3 py-1.5 text-xs font-bold rounded-xl border transition-all text-primary bg-primary/5 border-primary/20 hover:bg-primary/15 active:scale-95">
                                        <span class="material-symbols-outlined text-[16px]">print</span>
                                        <span>طباعة A5</span>
                                    </button>
                                    <button type="button"
                                        @click="$store.pwa.printOfflineReceipt(item, 'thermal')"
                                        class="inline-flex gap-1 items-center px-3 py-1.5 text-xs font-bold rounded-xl border transition-all text-slate-700 bg-slate-100 border-slate-200 hover:bg-slate-200 dark:bg-boxdark-2 dark:text-gray-200 dark:border-gray-700 active:scale-95">
                                        <span class="material-symbols-outlined text-[16px]">receipt_long</span>
                                        <span>حراري</span>
                                    </button>
                                </div>
                            </template>

                            <button type="button"
                                x-show="item.status === 'failed' || item.status === 'error'"
                                @click="$store.pwa.retryOutboxItem(item.operation_uuid)"
                                class="inline-flex gap-1 items-center px-3 py-1.5 text-xs font-bold text-blue-700 bg-blue-50 rounded-xl border border-blue-200 hover:bg-blue-100 dark:bg-blue-500/15 dark:text-blue-300 dark:border-blue-500/30 active:scale-95">
                                <span class="material-symbols-outlined text-[16px]">refresh</span>
                                <span>إعادة المحاولة</span>
                            </button>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    @endif

    {{-- ================= C. الدرج الجانبي لمركز العمل بدون إنترنت والمزامنة ================= --}}
    <template x-teleport="body">
        <div x-cloak x-show="$store.pwa && $store.pwa.drawerOpen"
            @keydown.escape.window="if ($store.pwa && $store.pwa.drawerOpen) $store.pwa.closeDrawer()"
            class="overflow-hidden fixed inset-0 z-[99998] font-body" dir="rtl">

            {{-- الخلفية المعتمة --}}
            <div x-show="$store.pwa && $store.pwa.drawerOpen"
                x-transition:enter="transition-opacity ease-out duration-300"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition-opacity ease-in duration-200"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                @click="$store.pwa && $store.pwa.closeDrawer()"
                class="fixed inset-0 backdrop-blur-sm bg-slate-900/50"></div>

            <div class="flex fixed inset-y-0 left-0 max-w-full pointer-events-none">
                <div x-show="$store.pwa && $store.pwa.drawerOpen"
                    x-transition:enter="transform transition ease-out duration-300"
                    x-transition:enter-start="-translate-x-full"
                    x-transition:enter-end="translate-x-0"
                    x-transition:leave="transform transition ease-in duration-200"
                    x-transition:leave-start="translate-x-0"
                    x-transition:leave-end="-translate-x-full"
                    class="flex flex-col w-screen max-w-md h-full bg-white border-r shadow-2xl pointer-events-auto border-slate-100 dark:bg-boxdark dark:border-gray-800">

                    {{-- رأس الدرج --}}
                    <div class="flex justify-between items-start px-5 py-4 border-b border-slate-100 bg-slate-50/70 dark:bg-boxdark-2 dark:border-gray-800">
                        <div class="flex flex-col gap-1.5">
                            <div class="flex gap-2 items-center">
                                <span class="material-symbols-outlined text-primary text-[22px]">cloud_sync</span>
                                <h2 class="text-base font-black font-headline text-slate-900 dark:text-white">
                                    مركز العمل بدون إنترنت والمزامنة
                                </h2>
                            </div>

                            <div>
                                <span x-show="$store.pwa && $store.pwa.isOnline"
                                    class="inline-flex gap-1.5 items-center px-2.5 py-1 text-[11px] font-black text-emerald-700 bg-emerald-50 rounded-full border border-emerald-200 dark:bg-emerald-500/15 dark:text-emerald-400 dark:border-emerald-500/30">
                                    <span class="w-2 h-2 bg-emerald-500 rounded-full animate-pulse"></span>
                                    <span>متصل بالإنترنت</span>
                                </span>

                                <span x-show="$store.pwa && !$store.pwa.isOnline"
                                    class="inline-flex gap-1.5 items-center px-2.5 py-1 text-[11px] font-black text-amber-800 bg-amber-100 rounded-full border border-amber-300 dark:bg-amber-500/20 dark:text-amber-300 dark:border-amber-500/30">
                                    <span class="w-2 h-2 bg-amber-500 rounded-full animate-pulse"></span>
                                    <span>يعمل بدون إنترنت</span>
                                </span>
                            </div>
                        </div>

                        <button type="button" @click="$store.pwa && $store.pwa.closeDrawer()"
                            class="flex justify-center items-center w-9 h-9 rounded-xl transition-colors text-slate-400 hover:text-slate-700 hover:bg-slate-200/60 dark:hover:bg-gray-800 dark:hover:text-white">
                            <span class="material-symbols-outlined text-[20px]">close</span>
                        </button>
                    </div>

                    {{-- محتوى الدرج القابل للتمرير --}}
                    <div class="overflow-y-auto flex-1 p-5 space-y-5 scrollbar-hide">

                        {{-- 1. بطاقة تثبيت النظام كتطبيق سطح مكتب / جوال --}}
                        <div x-show="$store.pwa && $store.pwa.canInstall && !$store.pwa.isStandalone"
                            class="p-4 rounded-2xl border bg-gradient-to-br from-primary/10 via-amber-50/70 to-white border-primary/25 dark:from-primary/20 dark:via-boxdark-2 dark:to-boxdark dark:border-primary/30">
                            <div class="flex gap-3 items-start">
                                <div class="flex justify-center items-center w-11 h-11 text-white rounded-2xl shadow-md bg-primary shadow-primary/25 shrink-0">
                                    <span class="material-symbols-outlined text-[24px]">install_desktop</span>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <h3 class="text-sm font-black text-slate-900 dark:text-white">
                                        تثبيت نظام مرسل كتطبيق سطح مكتب
                                    </h3>
                                    <p class="mt-1 text-xs leading-relaxed text-slate-600 dark:text-gray-300">
                                        افتح النظام مباشرة من شريط المهام أو سطح المكتب واعمل بكفاءة كاملة حتى عند انقطاع الإنترنت.
                                    </p>
                                    <button type="button" @click="$store.pwa.installApp()"
                                        class="inline-flex gap-1.5 justify-center items-center px-4 py-2 mt-3 w-full text-xs font-black text-white rounded-xl shadow-sm transition-all bg-primary hover:bg-primary-hover active:scale-95">
                                        <span class="material-symbols-outlined text-[18px]">download</span>
                                        <span>تثبيت التطبيق الآن</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        {{-- 2. بطاقة حالة جاهزية العمل بدون إنترنت --}}
                        <div class="p-4 rounded-2xl border bg-slate-50/80 border-slate-200/80 dark:bg-boxdark-2 dark:border-gray-800 space-y-3">
                            <div class="flex justify-between items-center">
                                <div class="flex gap-2 items-center">
                                    <span class="material-symbols-outlined text-[20px]"
                                        :class="$store.pwa && $store.pwa.cacheReady ? 'text-emerald-500' : 'text-amber-500'"
                                        x-text="$store.pwa && $store.pwa.cacheReady ? 'offline_pin' : 'downloading'"></span>
                                    <h3 class="text-xs font-black text-slate-800 dark:text-white">
                                        حالة نسخة العمل بدون إنترنت
                                    </h3>
                                </div>
                                <span class="px-2 py-0.5 text-[10px] font-bold rounded-md"
                                    :class="$store.pwa && $store.pwa.cacheReady ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-400' : 'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300'"
                                    x-text="$store.pwa && $store.pwa.cacheReady ? 'جاهز محلياً' : 'قيد التجهيز'"></span>
                            </div>

                            <div class="space-y-1.5 text-xs text-slate-600 dark:text-gray-300">
                                <p x-show="$store.pwa && $store.pwa.cacheProgress"
                                    class="font-bold text-primary"
                                    x-text="$store.pwa ? $store.pwa.cacheProgress : ''"></p>
                                <div class="flex justify-between items-center">
                                    <span class="text-slate-500 dark:text-gray-400">آخر مزامنة ناجحة:</span>
                                    <span class="font-bold text-slate-800 dark:text-gray-200"
                                        x-text="($store.pwa && $store.pwa.lastSyncAt) ? formatTime($store.pwa.lastSyncAt) : 'لم تتم بعد'"></span>
                                </div>
                                <div class="flex justify-between items-center">
                                    <span class="text-slate-500 dark:text-gray-400">عمليات بالانتظار:</span>
                                    <span class="font-mono font-black text-amber-600 dark:text-amber-400"
                                        x-text="$store.pwa ? ($store.pwa.pendingCount || 0) : 0"></span>
                                </div>
                                <div x-show="$store.pwa && $store.pwa.failedCount > 0" class="flex justify-between items-center">
                                    <span class="text-rose-500">عمليات متعثرة:</span>
                                    <span class="font-mono font-black text-rose-600 dark:text-rose-400"
                                        x-text="$store.pwa ? ($store.pwa.failedCount || 0) : 0"></span>
                                </div>
                            </div>

                            <button type="button"
                                @click="$store.pwa && $store.pwa.refreshOfflineData()"
                                :disabled="!$store.pwa || !$store.pwa.isOnline"
                                class="flex gap-2 justify-center items-center px-3 py-2.5 w-full text-xs font-bold bg-white rounded-xl border transition-all text-slate-700 border-slate-200 hover:border-primary hover:text-primary disabled:opacity-50 disabled:cursor-not-allowed dark:bg-boxdark dark:text-gray-200 dark:border-gray-700 active:scale-95">
                                <span class="material-symbols-outlined text-[18px]">cloud_download</span>
                                <span>تحديث نسخة العمل بدون إنترنت</span>
                            </button>
                        </div>

                        {{-- 3. طابور العمليات الصادرة (Outbox Queue) --}}
                        <div class="space-y-3">
                            <div class="flex justify-between items-center">
                                <div class="flex gap-2 items-center">
                                    <h3 class="text-sm font-black text-slate-900 dark:text-white">
                                        طابور المزامنة المحلي
                                    </h3>
                                    <span class="px-2 py-0.5 font-mono text-xs font-black rounded-full bg-slate-100 text-slate-700 dark:bg-boxdark-2 dark:text-gray-200"
                                        x-text="($store.pwa && Array.isArray($store.pwa.outboxItems)) ? $store.pwa.outboxItems.length : 0"></span>
                                </div>

                                <button type="button"
                                    @click="$store.pwa && $store.pwa.syncNow()"
                                    :disabled="!$store.pwa || !$store.pwa.isOnline || $store.pwa.isSyncing || !$store.pwa.outboxItems || $store.pwa.outboxItems.length === 0"
                                    class="inline-flex gap-1.5 items-center px-3.5 py-2 text-xs font-black text-white bg-emerald-600 rounded-xl shadow-sm transition-all hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed active:scale-95">
                                    <span class="material-symbols-outlined text-[17px]"
                                        :class="$store.pwa && $store.pwa.isSyncing ? 'animate-spin' : ''">sync</span>
                                    <span x-text="$store.pwa && $store.pwa.isSyncing ? 'جاري المزامنة...' : 'مزامنة الكل الآن'"></span>
                                </button>
                            </div>

                            {{-- الحالة الفارغة --}}
                            <div x-show="!$store.pwa || !$store.pwa.outboxItems || $store.pwa.outboxItems.length === 0"
                                class="flex flex-col justify-center items-center px-4 py-10 text-center bg-emerald-50/40 rounded-2xl border border-dashed border-emerald-200/80 dark:bg-emerald-500/5 dark:border-emerald-500/20">
                                <div class="flex justify-center items-center mb-3 w-12 h-12 text-emerald-600 bg-emerald-100 rounded-2xl dark:bg-emerald-500/20 dark:text-emerald-400">
                                    <span class="material-symbols-outlined text-[26px]">cloud_done</span>
                                </div>
                                <p class="text-xs font-black text-slate-800 dark:text-gray-200">
                                    جميع بياناتك متزامنة مع السيرفر بنجاح ✅
                                </p>
                                <p class="mt-1 text-[11px] text-slate-500 dark:text-gray-400">
                                    أي طرود أو سندات أو عملاء تضيفهم بدون إنترنت سيظهرون هنا فوراً.
                                </p>
                            </div>

                            {{-- بطاقات عناصر الطابور --}}
                            <div class="space-y-3"
                                x-show="$store.pwa && Array.isArray($store.pwa.outboxItems) && $store.pwa.outboxItems.length > 0">
                                <template x-for="item in ($store.pwa && Array.isArray($store.pwa.outboxItems) ? $store.pwa.outboxItems : [])"
                                    :key="item.operation_uuid || item.client_temp_id">
                                    <div class="p-4 bg-white rounded-2xl border shadow-sm transition-all border-slate-200/80 dark:bg-boxdark-2 dark:border-gray-800 space-y-3">
                                        <div class="flex gap-2 justify-between items-start">
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap gap-1.5 items-center">
                                                    <h4 class="text-xs font-black text-slate-900 dark:text-white"
                                                        x-text="item.title || 'عملية معلقة'"></h4>
                                                    <span x-show="item.temp_bond_number"
                                                        class="px-2 py-0.5 font-mono text-[10px] font-black rounded-md text-primary bg-primary/10"
                                                        x-text="'#' + item.temp_bond_number"></span>
                                                </div>
                                                <p x-show="item.subtitle"
                                                    class="mt-1 text-[11px] font-medium text-slate-500 dark:text-gray-400"
                                                    x-text="item.subtitle"></p>
                                                <p x-show="item.created_at"
                                                    class="mt-1 text-[10px] font-mono text-slate-400 dark:text-gray-500"
                                                    x-text="formatTime(item.created_at)"></p>
                                            </div>

                                            <span class="px-2.5 py-1 text-[10px] font-black rounded-full shrink-0"
                                                :class="{
                                                    'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300': item.status === 'syncing',
                                                    'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300': item.status === 'failed' || item.status === 'error',
                                                    'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300': item.status !== 'syncing' && item.status !== 'failed' && item.status !== 'error'
                                                }"
                                                x-text="statusLabel(item.status)"></span>
                                        </div>

                                        {{-- رسالة الخطأ إن وجدت --}}
                                        <div x-show="item.error"
                                            class="flex gap-2 items-start p-2.5 text-[11px] font-bold text-rose-700 bg-rose-50 rounded-xl border border-rose-200 dark:bg-rose-500/10 dark:text-rose-300 dark:border-rose-500/25">
                                            <span class="material-symbols-outlined text-[16px] shrink-0 mt-0.5">warning</span>
                                            <span class="leading-relaxed" x-text="item.error"></span>
                                        </div>

                                        {{-- أزرار التحكم بالعنصر --}}
                                        <div class="flex flex-wrap gap-2 justify-end items-center pt-2 border-t border-slate-100 dark:border-gray-800">
                                            <template x-if="item.action === 'shipment.create'">
                                                <div class="flex gap-1.5 items-center ml-auto">
                                                    <button type="button"
                                                        @click="$store.pwa.printOfflineReceipt(item, 'a5')"
                                                        class="inline-flex gap-1 items-center px-2.5 py-1.5 text-[11px] font-bold rounded-lg text-primary bg-primary/10 hover:bg-primary/20 active:scale-95">
                                                        <span class="material-symbols-outlined text-[15px]">print</span>
                                                        <span>سند A5</span>
                                                    </button>
                                                    <button type="button"
                                                        @click="$store.pwa.printOfflineReceipt(item, 'thermal')"
                                                        class="inline-flex gap-1 items-center px-2.5 py-1.5 text-[11px] font-bold rounded-lg text-slate-700 bg-slate-100 hover:bg-slate-200 dark:bg-boxdark dark:text-gray-200 active:scale-95">
                                                        <span class="material-symbols-outlined text-[15px]">receipt_long</span>
                                                        <span>حراري</span>
                                                    </button>
                                                </div>
                                            </template>

                                            <button type="button"
                                                x-show="item.status === 'failed' || item.status === 'error' || item.error"
                                                @click="$store.pwa.retryOutboxItem(item.operation_uuid)"
                                                class="inline-flex gap-1 items-center px-2.5 py-1.5 text-[11px] font-bold text-blue-700 bg-blue-50 rounded-lg hover:bg-blue-100 dark:bg-blue-500/15 dark:text-blue-300 active:scale-95">
                                                <span class="material-symbols-outlined text-[15px]">refresh</span>
                                                <span>إعادة المحاولة</span>
                                            </button>

                                            <button type="button"
                                                @click="$store.pwa.removeOutboxItem(item.operation_uuid)"
                                                class="inline-flex gap-1 items-center px-2.5 py-1.5 text-[11px] font-bold text-rose-600 bg-rose-50 rounded-lg hover:bg-rose-100 dark:bg-rose-500/15 dark:text-rose-400 active:scale-95"
                                                title="حذف من الطابور">
                                                <span class="material-symbols-outlined text-[15px]">delete</span>
                                                <span>حذف</span>
                                            </button>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </template>

    {{-- ================= D. نافذة إصدار وطباعة سند الطرد المحفوظ محلياً ================= --}}
    <template x-teleport="body">
        <div x-cloak x-show="$store.pwa && $store.pwa.receiptModalOpen"
            @keydown.escape.window="if ($store.pwa && $store.pwa.receiptModalOpen) $store.pwa.receiptModalOpen = false"
            class="flex overflow-y-auto fixed inset-0 z-[99999] justify-center items-center p-4 font-body" dir="rtl">

            <div x-show="$store.pwa && $store.pwa.receiptModalOpen"
                x-transition:enter="transition ease-out duration-250"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                @click="$store.pwa.receiptModalOpen = false"
                class="fixed inset-0 backdrop-blur-sm bg-slate-900/60"></div>

            <div x-show="$store.pwa && $store.pwa.receiptModalOpen"
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-y-6 scale-95"
                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                x-transition:leave-end="opacity-0 translate-y-4 scale-95"
                class="overflow-hidden relative p-6 w-full max-w-md bg-white rounded-3xl border shadow-2xl border-slate-100 dark:bg-boxdark dark:border-gray-800">

                <div class="flex flex-col items-center text-center">
                    <div class="flex relative justify-center items-center mb-4 w-20 h-20 bg-gradient-to-br from-emerald-50 to-amber-50 rounded-3xl border border-emerald-200/70 dark:from-emerald-500/15 dark:to-amber-500/15 dark:border-emerald-500/30">
                        <span class="material-symbols-outlined text-[42px] text-emerald-600 dark:text-emerald-400">task_alt</span>
                        <span class="flex absolute -bottom-1 -left-1 justify-center items-center w-7 h-7 text-amber-800 bg-amber-200 rounded-full border-2 border-white dark:border-boxdark">
                            <span class="material-symbols-outlined text-[15px]">offline_bolt</span>
                        </span>
                    </div>

                    <h3 class="text-xl font-black font-headline text-slate-900 dark:text-white">
                        تم حفظ الطرد محلياً بنجاح!
                    </h3>
                    <p class="mt-1 text-xs font-medium text-slate-500 dark:text-gray-400">
                        يمكنك طباعة السند فوراً للعميل، وسيتم رفعه للسيرفر تلقائياً فور عودة الإنترنت
                    </p>

                    {{-- رقم السند المؤقت --}}
                    <div class="inline-flex gap-2 items-center px-4 py-2 mt-4 rounded-2xl border bg-amber-50/90 border-amber-200 dark:bg-amber-500/15 dark:border-amber-500/30">
                        <span class="text-xs font-bold text-amber-800 dark:text-amber-300">رقم السند المؤقت:</span>
                        <span class="font-mono text-sm font-black text-amber-950 dark:text-amber-200"
                            x-text="$store.pwa && $store.pwa.activeOfflineParcel ? ($store.pwa.activeOfflineParcel.temp_bond_number || parcelField($store.pwa.activeOfflineParcel, ['bond_number', 'client_temp_id'], 'OFF-LOCAL')) : ''"></span>
                    </div>
                </div>

                {{-- ملخص بيانات الطرد --}}
                <div class="p-4 my-5 space-y-2.5 text-xs rounded-2xl border bg-slate-50/80 border-slate-100 dark:bg-boxdark-2 dark:border-gray-800">
                    <div class="flex justify-between items-center">
                        <span class="font-bold text-slate-400">المرسل:</span>
                        <span class="font-black text-slate-800 dark:text-white truncate max-w-[220px]"
                            x-text="parcelField($store.pwa ? $store.pwa.activeOfflineParcel : null, ['sender_name'])"></span>
                    </div>
                    <div class="flex justify-between items-center">
                        <span class="font-bold text-slate-400">المستلم:</span>
                        <span class="font-black text-slate-800 dark:text-white truncate max-w-[220px]"
                            x-text="parcelField($store.pwa ? $store.pwa.activeOfflineParcel : null, ['receiver_name', 'customer_name'])"></span>
                    </div>
                    <div class="flex justify-between items-center">
                        <span class="font-bold text-slate-400">الوجهة:</span>
                        <span class="font-black text-primary truncate max-w-[220px]"
                            x-text="parcelField($store.pwa ? $store.pwa.activeOfflineParcel : null, ['destination_name', 'branch_name', 'receiver_branch_name'])"></span>
                    </div>
                    <div class="flex justify-between items-center pt-2 border-t border-slate-200/70 dark:border-gray-700">
                        <span class="font-bold text-slate-500 dark:text-gray-300">إجمالي المبلغ:</span>
                        <span class="text-sm font-black text-emerald-600 dark:text-emerald-400">
                            <span x-text="parcelField($store.pwa ? $store.pwa.activeOfflineParcel : null, ['total_amount', 'package_fee', 'amount'], '0')"></span>
                            <span class="text-[11px] font-bold">ريال</span>
                        </span>
                    </div>
                </div>

                {{-- أزرار الطباعة والمتابعة --}}
                <div class="flex flex-col gap-2.5">
                    <button type="button"
                        @click="$store.pwa.printOfflineReceipt($store.pwa.activeOfflineParcel, 'a5')"
                        class="flex gap-2 justify-center items-center py-3.5 w-full text-sm font-black text-white rounded-2xl shadow-md transition-all bg-primary hover:bg-primary-hover shadow-primary/25 active:scale-95">
                        <span class="material-symbols-outlined text-[20px]">print</span>
                        <span>طباعة سند إرسال (A5)</span>
                    </button>

                    <button type="button"
                        @click="$store.pwa.printOfflineReceipt($store.pwa.activeOfflineParcel, 'thermal')"
                        class="flex gap-2 justify-center items-center py-3.5 w-full text-sm font-black text-white rounded-2xl shadow-sm transition-all bg-slate-800 hover:bg-slate-900 dark:bg-slate-700 dark:hover:bg-slate-600 active:scale-95">
                        <span class="material-symbols-outlined text-[20px]">receipt_long</span>
                        <span>طباعة إيصال حراري (80mm)</span>
                    </button>

                    <button type="button"
                        @click="$store.pwa.receiptModalOpen = false"
                        class="flex gap-2 justify-center items-center py-3 w-full text-xs font-bold rounded-2xl border transition-colors text-slate-600 bg-slate-100 border-slate-200 hover:bg-slate-200 dark:bg-boxdark-2 dark:text-gray-300 dark:border-gray-700 dark:hover:bg-gray-800 active:scale-95">
                        <span class="material-symbols-outlined text-[18px]">add_circle</span>
                        <span>متابعة / طرد جديد</span>
                    </button>
                </div>
            </div>
        </div>
    </template>

    {{-- ================= E. إشعار المزامنة العائم (Global PWA Toast) ================= --}}
    <template x-teleport="body">
        <div x-cloak x-show="$store.pwa && $store.pwa.toast && $store.pwa.toast.visible"
            x-transition:enter="transition ease-out duration-300"
            x-transition:enter-start="opacity-0 translate-y-4 scale-95"
            x-transition:enter-end="opacity-100 translate-y-0 scale-100"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 translate-y-0 scale-100"
            x-transition:leave-end="opacity-0 translate-y-4 scale-95"
            class="fixed bottom-5 left-5 z-[100000] max-w-sm w-[calc(100%-2.5rem)] sm:w-auto font-body" dir="rtl">
            <div class="flex gap-3 items-center px-4 py-3.5 bg-white/95 dark:bg-boxdark/95 backdrop-blur-md rounded-2xl shadow-2xl border"
                :class="{
                    'border-emerald-200 dark:border-emerald-500/30': $store.pwa?.toast?.type === 'success',
                    'border-amber-200 dark:border-amber-500/30': $store.pwa?.toast?.type === 'warning',
                    'border-rose-200 dark:border-rose-500/30': $store.pwa?.toast?.type === 'error',
                    'border-blue-200 dark:border-blue-500/30': !$store.pwa?.toast?.type || $store.pwa?.toast?.type === 'info'
                }">
                <div class="flex justify-center items-center w-9 h-9 rounded-xl shrink-0"
                    :class="{
                        'bg-emerald-100 text-emerald-600 dark:bg-emerald-500/20 dark:text-emerald-400': $store.pwa?.toast?.type === 'success',
                        'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-400': $store.pwa?.toast?.type === 'warning',
                        'bg-rose-100 text-rose-600 dark:bg-rose-500/20 dark:text-rose-400': $store.pwa?.toast?.type === 'error',
                        'bg-blue-100 text-blue-600 dark:bg-blue-500/20 dark:text-blue-400': !$store.pwa?.toast?.type || $store.pwa?.toast?.type === 'info'
                    }">
                    <span class="material-symbols-outlined text-[20px]"
                        x-text="$store.pwa?.toast?.type === 'success' ? 'check_circle' : ($store.pwa?.toast?.type === 'warning' ? 'cloud_off' : ($store.pwa?.toast?.type === 'error' ? 'error' : 'cloud_sync'))"></span>
                </div>

                <p class="flex-1 text-xs font-black leading-relaxed text-slate-800 dark:text-white"
                    x-text="$store.pwa?.toast?.message || ''"></p>

                <button type="button" @click="if ($store.pwa && $store.pwa.toast) $store.pwa.toast.visible = false"
                    class="p-1 rounded-lg transition-colors text-slate-400 hover:text-slate-600 dark:hover:text-gray-200">
                    <span class="material-symbols-outlined text-[16px]">close</span>
                </button>
            </div>
        </div>
    </template>

</div>
