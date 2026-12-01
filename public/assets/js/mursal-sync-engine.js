/**
 * Mursal Offline-First Coordinator, Form/Fetch Interceptor & Sync Engine
 * Exposes: window.MursalPWA + Alpine.store('pwa')
 */
(function (window, document) {
    'use strict';

    const _nativeFetch = window.fetch.bind(window);

    const STORAGE_LAST_SYNC_AT = 'mursal_last_sync_at';
    const STORAGE_LAST_BOOTSTRAP_MS = 'mursal_last_bootstrap_ms';
    const STORAGE_CACHE_READY = 'mursal_cache_ready';
    const BOOTSTRAP_STALE_MS = 5 * 60 * 1000; // 5 minutes
    const BATCH_CHUNK_SIZE = 15;

    const DEFAULT_PRECACHE_URLS = [
        '/dashboard',
        '/shipment/outgoing',
        '/shipment/outgoing/create',
        '/shipment/incoming',
        '/shipment/incoming/scan',
        '/shipmentpackage/outgoing/index',
        '/shipmentpackage/outgoing/create',
        '/customers',
        '/finance/cash-ledger',
        '/passengers',
        '/trips',
        '/drivers',
        '/offices'
    ];

    let _deferredInstallPrompt = null;
    let _toastTimer = null;
    let _reactiveStore = null;
    let _alpineRegistered = false;
    let _tempEntityCounter = 0;

    function detectStandalone() {
        try {
            return (
                (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) ||
                window.navigator.standalone === true
            );
        } catch (_) {
            return false;
        }
    }

    function formatArabicTimestamp(date) {
        const d = date instanceof Date ? date : new Date();
        const yyyy = d.getFullYear();
        const mm = String(d.getMonth() + 1).padStart(2, '0');
        const dd = String(d.getDate()).padStart(2, '0');
        const hh = String(d.getHours()).padStart(2, '0');
        const mi = String(d.getMinutes()).padStart(2, '0');
        return `${yyyy}-${mm}-${dd} ${hh}:${mi}`;
    }

    function nextClientTempId(prefix) {
        _tempEntityCounter = (_tempEntityCounter + 1) % 1000;
        return `${prefix}-${Date.now()}-${String(_tempEntityCounter).padStart(2, '0')}`;
    }

    function isGuestOrAuthPath(pathname) {
        const p = String(pathname || '/');
        return (
            p === '/' ||
            p === '/pricing' ||
            p === '/offline.html' ||
            p.startsWith('/login') ||
            p.startsWith('/logout') ||
            p.startsWith('/register') ||
            p.startsWith('/verify-otp') ||
            p.startsWith('/forgot-password') ||
            p.startsWith('/reset-password') ||
            p.startsWith('/password/') ||
            p.startsWith('/account/pending')
        );
    }

    function isAuthFormAction(pathname) {
        const p = String(pathname || '');
        return (
            p.startsWith('/login') ||
            p.startsWith('/logout') ||
            p.startsWith('/register') ||
            p.startsWith('/verify-otp') ||
            p.startsWith('/forgot-password') ||
            p.startsWith('/reset-password') ||
            p.startsWith('/password/')
        );
    }

    // =========================================================================
    // Endpoint Classifier -> { action, pageKey, actionLabel, routeParams, titleBuilder }
    // =========================================================================
    function classifyEndpoint(pathname, method) {
        const cleanPath = String(pathname || '').replace(/\/+$/, '') || '/';
        const upperMethod = String(method || 'POST').toUpperCase();

        if (isAuthFormAction(cleanPath) || cleanPath.startsWith('/offline-sync/')) {
            return null;
        }

        // 1. Outgoing Shipment Create
        if (cleanPath === '/shipment/outgoing/store' && upperMethod === 'POST') {
            return {
                action: 'shipment.create',
                pageKey: 'shipment.outgoing',
                actionLabel: 'إرسال طرد جديد',
                routeParams: {},
                titleBuilder: (p, extra) => {
                    const bond = (extra && extra.tempBond) ? ` (${extra.tempBond})` : '';
                    const recv = p.receiver_name ? ` — المستلم: ${p.receiver_name}` : '';
                    return `سند طرد صادر${bond}${recv}`;
                }
            };
        }

        // 2. Incoming Batch Receive
        if (cleanPath === '/shipment/incoming/batch-receive' && upperMethod === 'POST') {
            return {
                action: 'shipment.batch_receive',
                pageKey: 'shipment.incoming',
                actionLabel: 'استلام جماعي للطرود',
                routeParams: {},
                titleBuilder: (p) => {
                    const ids = p.shipment_ids || p.ids || p.parcel_ids || [];
                    const count = Array.isArray(ids) ? ids.length : 1;
                    return `استلام جماعي لعدد (${count}) طرد في الفرع`;
                }
            };
        }

        // 3. Incoming Barcode Scan Receive
        if (cleanPath === '/shipment/incoming/scan/receive' && upperMethod === 'POST') {
            return {
                action: 'shipment.scan_receive',
                pageKey: 'shipment.incoming',
                actionLabel: 'استلام بالباركود',
                routeParams: {},
                titleBuilder: (p) => `استلام طرد بالباركود #${p.bond_number || '---'}`
            };
        }

        // 4. Shipment Status Update (/shipment/{id}/status)
        const shpStatusMatch = cleanPath.match(/^\/shipment\/([^/]+)\/status$/);
        if (shpStatusMatch && upperMethod === 'POST') {
            const id = shpStatusMatch[1];
            return {
                action: 'shipment.update_status',
                pageKey: 'shipment.outgoing',
                actionLabel: 'تحديث حالة طرد',
                routeParams: { id, shipment_id: id },
                titleBuilder: (p) => `تحديث حالة الطرد #${id} (${p.status || ''})`
            };
        }

        // 5. Outgoing Package / Manifest Create
        if (cleanPath === '/shipmentpackage/outgoing/store' && upperMethod === 'POST') {
            return {
                action: 'package.create',
                pageKey: 'shipmentpackage.outgoing',
                actionLabel: 'تجهيز إرسالية',
                routeParams: {},
                titleBuilder: (p) => {
                    const count = Array.isArray(p.parcel_ids) ? p.parcel_ids.length : 0;
                    const drv = p.driver_name ? ` — السائق: ${p.driver_name}` : '';
                    return `تجهيز إرسالية (${count} طرد)${drv}`;
                }
            };
        }

        // 6. Package Status Update (/shipmentpackage/outgoing/updateStatus/{id})
        const pkgStatusMatch = cleanPath.match(/^\/shipmentpackage\/outgoing\/updateStatus\/([^/]+)$/);
        if (pkgStatusMatch && upperMethod === 'POST') {
            const id = pkgStatusMatch[1];
            return {
                action: 'package.update_status',
                pageKey: 'shipmentpackage.outgoing',
                actionLabel: 'تحديث حالة إرسالية',
                routeParams: { id, package_id: id },
                titleBuilder: (p) => `تحديث حالة الإرسالية #${id} (${p.status || ''})`
            };
        }

        // 7. Customer Create (/customers or /shipments/store-customer)
        if ((cleanPath === '/customers' || cleanPath === '/shipments/store-customer') && upperMethod === 'POST') {
            return {
                action: 'customer.create',
                pageKey: 'customers',
                actionLabel: 'إضافة عميل جديد',
                routeParams: {},
                titleBuilder: (p) => `إضافة عميل: ${p.name || p.customer_name || 'عميل جديد'}`
            };
        }

        // 8. Customer Add Payment (/customers/{id}/add-payment)
        const custPayMatch = cleanPath.match(/^\/customers\/([^/]+)\/add-payment$/);
        if (custPayMatch && upperMethod === 'POST') {
            const id = custPayMatch[1];
            return {
                action: 'customer.add_payment',
                pageKey: 'customers',
                actionLabel: 'دفعة عميل',
                routeParams: { id, customer_id: id },
                titleBuilder: (p) => `تسجيل دفعة للعميل #${id} (${p.amount || 0} ر.ي)`
            };
        }

        // 9. Cash Category Create (/cash-categories)
        if (cleanPath === '/cash-categories' && upperMethod === 'POST') {
            return {
                action: 'cash_category.create',
                pageKey: 'cash.ledger',
                actionLabel: 'تصنيف مالي جديد',
                routeParams: {},
                titleBuilder: (p) => `إضافة تصنيف مالي: ${p.name || ''}`
            };
        }

        // 10. Cash Ledger Store (/finance/cash-ledger/store)
        if (cleanPath === '/finance/cash-ledger/store' && upperMethod === 'POST') {
            return {
                action: 'cash.create',
                pageKey: 'cash.ledger',
                actionLabel: 'قيد صندوق مالي',
                routeParams: {},
                titleBuilder: (p) => {
                    const typeAr = p.type === 'expense' ? 'سند صرف' : 'سند قبض';
                    return `${typeAr} مالي بقيمة ${p.amount || 0} ر.ي`;
                }
            };
        }

        // 11. Passenger Create (/passengers)
        if (cleanPath === '/passengers' && upperMethod === 'POST') {
            return {
                action: 'passenger.create',
                pageKey: 'passengers',
                actionLabel: 'حجز راكب جديد',
                routeParams: {},
                titleBuilder: (p) => `تسجيل راكب: ${p.passenger_name || p.passenger_number || 'راكب جديد'}`
            };
        }

        // 12. Passenger Status Update (/passengers/{id}/status)
        const psgStatusMatch = cleanPath.match(/^\/passengers\/([^/]+)\/status$/);
        if (psgStatusMatch && upperMethod === 'POST') {
            const id = psgStatusMatch[1];
            return {
                action: 'passenger.update_status',
                pageKey: 'passengers',
                actionLabel: 'تحديث حالة راكب',
                routeParams: { id, passenger_id: id },
                titleBuilder: (p) => `تحديث حالة الراكب #${id} (${p.status || ''})`
            };
        }

        // 13. Trip Create (/trips)
        if (cleanPath === '/trips' && upperMethod === 'POST') {
            return {
                action: 'trip.create',
                pageKey: 'trips',
                actionLabel: 'إنشاء رحلة ركاب',
                routeParams: {},
                titleBuilder: (p) => `إنشاء رحلة ركاب ${p.destination ? 'إلى ' + p.destination : 'جديدة'}`
            };
        }

        // 14. Generic fallback for all other non-auth POST/PUT/PATCH/DELETE forms
        let inferredPageKey = 'other';
        if (cleanPath.startsWith('/drivers')) inferredPageKey = 'drivers';
        else if (cleanPath.startsWith('/offices') || cleanPath.startsWith('/connect')) inferredPageKey = 'offices';
        else if (cleanPath.startsWith('/trips')) inferredPageKey = 'trips';
        else if (cleanPath.startsWith('/passengers')) inferredPageKey = 'passengers';
        else if (cleanPath.startsWith('/customers') || cleanPath.startsWith('/customer-payments') || cleanPath.startsWith('/finance/customers')) inferredPageKey = 'customers';
        else if (cleanPath.startsWith('/finance') || cleanPath.startsWith('/transactions') || cleanPath.startsWith('/closings')) inferredPageKey = 'cash.ledger';
        else if (cleanPath.startsWith('/shipmentpackage') || cleanPath.startsWith('/shipment-packages')) inferredPageKey = 'shipmentpackage.outgoing';
        else if (cleanPath.startsWith('/shipment/incoming')) inferredPageKey = 'shipment.incoming';
        else if (cleanPath.startsWith('/shipment')) inferredPageKey = 'shipment.outgoing';

        return {
            action: 'generic.form',
            pageKey: inferredPageKey,
            actionLabel: 'عملية محفوظة محلياً',
            routeParams: {},
            titleBuilder: (p) => {
                if (p && p.name) return `حفظ بيانات: ${p.name}`;
                return `عملية محلية (${cleanPath})`;
            }
        };
    }

    /**
     * Serialize FormData cleanly matching PHP/Laravel request input conventions:
     * - Array fields ending with '[]' -> payload[keyWithoutBrackets] = [...]
     * - Non-array duplicate fields (e.g. hidden checkbox fallback + checkbox) -> last value wins!
     * - Empty File inputs skipped; non-empty File inputs trigger warning toast & skip binary
     */
    function serializeFormData(formData, onAttachmentSkipped) {
        const payload = {};
        let hasSkippedFile = false;

        for (const [rawKey, value] of formData.entries()) {
            if (rawKey === '_token') {
                continue;
            }

            if (typeof File !== 'undefined' && value instanceof File) {
                if (value.size > 0 && value.name) {
                    hasSkippedFile = true;
                }
                continue;
            }

            if (typeof Blob !== 'undefined' && value instanceof Blob && !(typeof value === 'string')) {
                continue;
            }

            if (rawKey.endsWith('[]')) {
                const cleanKey = rawKey.slice(0, -2);
                if (!Array.isArray(payload[cleanKey])) {
                    payload[cleanKey] = [];
                }
                payload[cleanKey].push(value);
            } else {
                payload[rawKey] = value;
            }
        }

        if (hasSkippedFile && typeof onAttachmentSkipped === 'function') {
            onAttachmentSkipped();
        }

        return payload;
    }

    /**
     * Reset Alpine v3 submitting/loading flags on a form and its ancestor components
     */
    function resetFormAlpineSubmitting(form) {
        if (!form) return;
        const resetPass = () => {
            let el = form;
            while (el && el !== document.body) {
                if (Array.isArray(el._x_dataStack)) {
                    el._x_dataStack.forEach((scope) => {
                        if (scope && typeof scope === 'object') {
                            if ('isSubmitting' in scope) scope.isSubmitting = false;
                            if ('submitting' in scope) scope.submitting = false;
                            if ('loading' in scope) scope.loading = false;
                        }
                    });
                }
                el = el.parentElement;
            }
            const submitBtns = form.querySelectorAll('button[type="submit"], input[type="submit"]');
            submitBtns.forEach((btn) => {
                btn.disabled = false;
            });
            if (form.id) {
                document.querySelectorAll(`button[form="${form.id}"]`).forEach((btn) => {
                    btn.disabled = false;
                });
            }
        };

        resetPass();
        // Second pass after 80ms to catch buttons with @click="setTimeout(() => isSubmitting = true, 50)"
        setTimeout(resetPass, 85);
    }

    /**
     * Close open Alpine modals cleanly after offline modal form submission
     */
    function closeOpenModalsCleanly(form) {
        try {
            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true }));
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true }));
        } catch (_) {}

        let el = form;
        const modalFlags = [
            'open', 'isOpen', 'modalOpen', 'isModalOpen', 'showModal',
            'createModalOpen', 'addModalOpen', 'paymentModalOpen', 'categoryModalOpen'
        ];
        while (el && el !== document.body) {
            if (Array.isArray(el._x_dataStack)) {
                el._x_dataStack.forEach((scope) => {
                    if (!scope || typeof scope !== 'object') return;
                    modalFlags.forEach((flag) => {
                        if (flag in scope && scope[flag] === true) {
                            scope[flag] = false;
                        }
                    });
                });
            }
            el = el.parentElement;
        }
    }

    /**
     * Request Service Worker Background Sync if supported
     */
    async function requestSwBackgroundSync() {
        if (!('serviceWorker' in navigator)) return;
        try {
            const reg = await navigator.serviceWorker.ready;
            if (reg && 'sync' in reg && typeof reg.sync.register === 'function') {
                await reg.sync.register('mursal-outbox-sync');
            }
        } catch (_) {
            // Background Sync API optional on some browsers
        }
    }

    // =========================================================================
    // Core Store Definition (shared by Alpine.store('pwa') & window.MursalPWA)
    // =========================================================================
    function S() {
        return _reactiveStore || storeObject;
    }

    const storeObject = {
        isOnline: typeof navigator !== 'undefined' ? navigator.onLine : true,
        isSyncing: false,
        canInstall: false,
        isStandalone: detectStandalone(),
        drawerOpen: false,
        pendingCount: 0,
        failedCount: 0,
        lastSyncAt: localStorage.getItem(STORAGE_LAST_SYNC_AT) || null,
        cacheReady: localStorage.getItem(STORAGE_CACHE_READY) === '1',
        cacheProgress: '',
        outboxItems: [],
        receiptModalOpen: false,
        activeOfflineParcel: null,
        toast: { visible: false, message: '', type: 'info' },

        /**
         * Show non-blocking RTL toast notification
         */
        showToast(message, type = 'info') {
            const self = S();
            if (_toastTimer) {
                clearTimeout(_toastTimer);
                _toastTimer = null;
            }
            self.toast = {
                visible: true,
                message: String(message || ''),
                type: type || 'info'
            };
            _toastTimer = setTimeout(() => {
                S().toast = { visible: false, message: '', type: 'info' };
            }, 4800);
        },

        hideToast() {
            if (_toastTimer) {
                clearTimeout(_toastTimer);
                _toastTimer = null;
            }
            S().toast = { visible: false, message: '', type: 'info' };
        },

        /**
         * Trigger deferred PWA Install Prompt (Desktop & Mobile)
         */
        async installApp() {
            const self = S();
            if (!_deferredInstallPrompt) {
                self.showToast('لتثبيت التطبيق، اختر "تثبيت التطبيق" من قائمة المتصفح العلوية', 'info');
                return false;
            }
            try {
                _deferredInstallPrompt.prompt();
                const choice = await _deferredInstallPrompt.userChoice;
                if (choice && choice.outcome === 'accepted') {
                    _deferredInstallPrompt = null;
                    self.canInstall = false;
                    self.showToast('جاري تثبيت تطبيق مرسل على جهازك...', 'success');
                    return true;
                }
            } catch (_) {}
            return false;
        },

        openDrawer() {
            S().drawerOpen = true;
            this.refreshOutboxState();
        },

        closeDrawer() {
            S().drawerOpen = false;
        },

        toggleDrawer() {
            const next = !S().drawerOpen;
            S().drawerOpen = next;
            if (next) {
                this.refreshOutboxState();
            }
        },

        closeReceiptModal() {
            S().receiptModalOpen = false;
        },

        /**
         * Reset outgoing shipment form for adding a new parcel immediately
         */
        startNewOfflineParcel() {
            const self = S();
            self.receiptModalOpen = false;
            self.activeOfflineParcel = null;
            const form = document.getElementById('shipmentForm');
            if (form) {
                form.reset();
                resetFormAlpineSubmitting(form);
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        },

        /**
         * Refresh outboxItems, pendingCount, and failedCount from IndexedDB
         */
        async refreshOutboxState() {
            const self = S();
            if (!window.MursalOfflineDB) {
                return { outboxItems: [], pendingCount: 0, failedCount: 0 };
            }
            try {
                const all = await window.MursalOfflineDB.getAll('outbox');
                const active = all
                    .filter((item) => item && item.status !== 'synced')
                    .sort((a, b) => {
                        const ta = a.timestamp || new Date(a.created_at || 0).getTime() || 0;
                        const tb = b.timestamp || new Date(b.created_at || 0).getTime() || 0;
                        return tb - ta; // Newest first for UI display
                    });

                const pending = active.filter((i) => i.status === 'pending' || i.status === 'syncing').length;
                const failed = active.filter((i) => i.status === 'failed').length;

                self.outboxItems = active;
                self.pendingCount = pending;
                self.failedCount = failed;

                return { outboxItems: active, pendingCount: pending, failedCount: failed };
            } catch (_) {
                return { outboxItems: self.outboxItems || [], pendingCount: self.pendingCount, failedCount: self.failedCount };
            }
        },

        /**
         * Filter pending/failed outbox items for a specific pageKey
         * ('shipment.outgoing', 'shipmentpackage.outgoing', 'shipment.incoming',
         *  'customers', 'cash.ledger', 'passengers', 'trips', 'drivers', 'offices')
         */
        getPendingForPage(pageKey) {
            const items = S().outboxItems || [];
            if (!pageKey) return items;
            return items.filter((item) => item && item.page_key === pageKey && item.status !== 'synced');
        },

        /**
         * Print offline receipt ('a5' or 'thermal')
         */
        async printOfflineReceipt(itemOrParcel, format = 'a5') {
            const target = itemOrParcel || S().activeOfflineParcel;
            if (!target) {
                S().showToast('لا توجد بيانات سند للطباعة', 'warning');
                return;
            }
            if (window.MursalOfflineReceipt && typeof window.MursalOfflineReceipt.print === 'function') {
                await window.MursalOfflineReceipt.print(target, format);
            } else {
                S().showToast('محرك طباعة السندات غير محمل حالياً', 'error');
            }
        },

        /**
         * Remove an unsynced operation from outbox + clean its optimistic OFF- record
         */
        async removeOutboxItem(operationUuid) {
            if (!operationUuid || !window.MursalOfflineDB) return;
            try {
                const existing = await window.MursalOfflineDB.get('outbox', operationUuid);
                await window.MursalOfflineDB.delete('outbox', operationUuid);

                if (existing && existing.client_temp_id && String(existing.client_temp_id).startsWith('OFF-')) {
                    await cleanupOptimisticEntity(existing.client_temp_id);
                }

                await this.refreshOutboxState();
                window.dispatchEvent(new CustomEvent('mursal-outbox-updated', { detail: { removed: operationUuid } }));
                S().showToast('تم حذف العملية المحلية من قائمة الانتظار', 'info');
            } catch (_) {}
        },

        /**
         * Reset failed operation to pending and trigger syncNow()
         */
        async retryOutboxItem(operationUuid) {
            if (!operationUuid || !window.MursalOfflineDB) return;
            try {
                const item = await window.MursalOfflineDB.get('outbox', operationUuid);
                if (!item) return;

                item.status = 'pending';
                item.error = null;
                item.updated_at = new Date().toISOString();
                await window.MursalOfflineDB.put('outbox', item);
                await this.refreshOutboxState();

                if (navigator.onLine) {
                    await this.syncNow();
                } else {
                    S().showToast('تمت إعادة الجدولة — ستتم المزامنة فور عودة الاتصال', 'info');
                }
            } catch (_) {}
        },

        /**
         * Fetch GET /offline-sync/bootstrap, populate IndexedDB, and warm SW pages cache
         */
        async refreshOfflineData(forceWarmPages = true) {
            const self = S();
            if (!navigator.onLine || !window.MursalOfflineDB) {
                return null;
            }

            try {
                const res = await _nativeFetch('/offline-sync/bootstrap', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                if (!res.ok) {
                    return null;
                }

                const contentType = res.headers.get('Content-Type') || '';
                if (!contentType.includes('application/json')) {
                    return null;
                }

                const data = await res.json();
                if (!data || data.authenticated === false) {
                    return null;
                }

                await window.MursalOfflineDB.saveBootstrap(data);

                const formattedNow = formatArabicTimestamp(new Date());
                self.lastSyncAt = formattedNow;
                localStorage.setItem(STORAGE_LAST_SYNC_AT, formattedNow);
                localStorage.setItem(STORAGE_LAST_BOOTSTRAP_MS, String(Date.now()));

                window.dispatchEvent(new CustomEvent('mursal-bootstrap-updated', { detail: data }));

                if (forceWarmPages) {
                    const urls = Array.isArray(data.precache_urls) && data.precache_urls.length > 0
                        ? data.precache_urls
                        : ((data.meta && Array.isArray(data.meta.precache_urls) && data.meta.precache_urls.length > 0)
                            ? data.meta.precache_urls
                            : DEFAULT_PRECACHE_URLS);

                    await postMessageToServiceWorker({
                        type: 'WARM_PAGES_CACHE',
                        urls: urls
                    });
                }

                return data;
            } catch (_) {
                return null;
            }
        },

        /**
         * Synchronize all pending outbox items FIFO in chunks of 15
         */
        async syncNow() {
            const self = S();
            if (self.isSyncing || !window.MursalOfflineDB) {
                return;
            }

            const allItems = await window.MursalOfflineDB.getAll('outbox');
            const pendingQueue = allItems
                .filter((item) => item && (item.status === 'pending' || item.status === 'syncing'))
                .sort((a, b) => {
                    const ta = a.timestamp || new Date(a.created_at || 0).getTime() || 0;
                    const tb = b.timestamp || new Date(b.created_at || 0).getTime() || 0;
                    return ta - tb; // Oldest first — strict FIFO!
                });

            if (pendingQueue.length === 0) {
                await this.refreshOutboxState();
                if (navigator.onLine) {
                    const lastMs = Number(localStorage.getItem(STORAGE_LAST_BOOTSTRAP_MS) || 0);
                    if (!lastMs || (Date.now() - lastMs) > BOOTSTRAP_STALE_MS) {
                        await this.refreshOfflineData(false);
                    }
                }
                return;
            }

            self.isSyncing = true;
            let syncedCount = 0;
            let failedCount = 0;
            const syncedRefs = [];

            try {
                // Step 3: Verify connectivity, authentication, and fresh CSRF token
                let csrfRes;
                try {
                    csrfRes = await _nativeFetch('/offline-sync/csrf', {
                        method: 'GET',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                } catch (_) {
                    self.isOnline = false;
                    self.showToast('لا يوجد اتصال بالإنترنت حالياً', 'warning');
                    return;
                }

                if (csrfRes.status === 401 || (csrfRes.url && csrfRes.url.includes('/login'))) {
                    self.showToast('انتهت الجلسة، يرجى تسجيل الدخول لمزامنة العمليات', 'error');
                    return;
                }

                let csrfData = null;
                try {
                    csrfData = await csrfRes.json();
                } catch (_) {
                    csrfData = null;
                }

                if (!csrfData || csrfData.authenticated === false) {
                    self.showToast('انتهت الجلسة، يرجى تسجيل الدخول لمزامنة العمليات', 'error');
                    return;
                }

                self.isOnline = true;
                const freshCsrf = csrfData.csrf_token || csrfData.token || getDomCsrfToken();

                // Step 4: Refresh CSRF token in current DOM
                if (freshCsrf) {
                    updateDomCsrfToken(freshCsrf);
                }

                // Step 5: Send pending items in FIFO chunks of 15
                for (let offset = 0; offset < pendingQueue.length; offset += BATCH_CHUNK_SIZE) {
                    const chunk = pendingQueue.slice(offset, offset + BATCH_CHUNK_SIZE);

                    // Mark chunk items as syncing
                    for (const item of chunk) {
                        item.status = 'syncing';
                        await window.MursalOfflineDB.put('outbox', item);
                    }
                    await this.refreshOutboxState();

                    const operationsPayload = chunk.map((op) => ({
                        operation_uuid: op.operation_uuid,
                        action: op.action,
                        client_temp_id: op.client_temp_id || null,
                        temp_bond: op.temp_bond || null,
                        endpoint: op.endpoint,
                        url: op.endpoint,
                        method: op.method || 'POST',
                        payload: op.payload || {},
                        page_key: op.page_key || 'other',
                        created_at: op.created_at
                    }));

                    let batchRes;
                    try {
                        batchRes = await _nativeFetch('/offline-sync/batch', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': freshCsrf || '',
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: JSON.stringify({ operations: operationsPayload })
                        });
                    } catch (_) {
                        // Network dropped mid-batch — revert unsent syncing items back to pending
                        for (const item of chunk) {
                            item.status = 'pending';
                            await window.MursalOfflineDB.put('outbox', item);
                        }
                        self.isOnline = false;
                        self.showToast('انقطع الاتصال أثناء المزامنة — سيتم الاستئناف تلقائياً', 'warning');
                        break;
                    }

                    if (batchRes.status === 401 || batchRes.status === 419) {
                        for (const item of chunk) {
                            item.status = 'pending';
                            await window.MursalOfflineDB.put('outbox', item);
                        }
                        self.showToast('انتهت الجلسة، يرجى تسجيل الدخول لمزامنة العمليات', 'error');
                        break;
                    }

                    let batchJson = null;
                    try {
                        batchJson = await batchRes.json();
                    } catch (_) {
                        batchJson = null;
                    }

                    if (!batchRes.ok || !batchJson) {
                        const errMsg = (batchJson && (batchJson.message || batchJson.error)) || `خطأ من الخادم (${batchRes.status})`;
                        for (const item of chunk) {
                            item.status = 'failed';
                            item.error = errMsg;
                            await window.MursalOfflineDB.put('outbox', item);
                            failedCount++;
                        }
                        continue;
                    }

                    // Normalize results array or map
                    const rawResults = batchJson.results || batchJson.data || [];
                    const resultsByUuid = new Map();
                    if (Array.isArray(rawResults)) {
                        rawResults.forEach((r) => {
                            if (r && r.operation_uuid) {
                                resultsByUuid.set(r.operation_uuid, r);
                            }
                        });
                    } else if (rawResults && typeof rawResults === 'object') {
                        Object.keys(rawResults).forEach((k) => {
                            resultsByUuid.set(k, Object.assign({ operation_uuid: k }, rawResults[k]));
                        });
                    }

                    // Step 6: Process per-operation results
                    for (const op of chunk) {
                        const res = resultsByUuid.get(op.operation_uuid);
                        const isSynced = res && (
                            res.status === 'synced' ||
                            res.status === 'duplicate' ||
                            res.status === 'already_synced' ||
                            res.success === true
                        );

                        if (isSynced) {
                            const officialBond = res.bond_number || (res.data && res.data.bond_number) || null;
                            const officialTracking = res.tracking_number || (res.data && res.data.tracking_number) || null;
                            const officialReceipt = res.receipt_number || (res.data && res.data.receipt_number) || null;
                            const serverId = res.server_id ?? res.id ?? (res.data && res.data.id) ?? null;

                            if (op.client_temp_id || serverId) {
                                await window.MursalOfflineDB.put('id_mappings', {
                                    client_temp_id: res.client_temp_id || op.client_temp_id || op.operation_uuid,
                                    operation_uuid: op.operation_uuid,
                                    action: op.action,
                                    server_id: serverId,
                                    server_uuid: res.server_uuid || res.uuid || (res.data && res.data.uuid) || null,
                                    bond_number: officialBond,
                                    tracking_number: officialTracking,
                                    receipt_number: officialReceipt,
                                    synced_at: new Date().toISOString()
                                });
                            }

                            // Update activeOfflineParcel if modal is still showing it
                            if (self.activeOfflineParcel && self.activeOfflineParcel.id === op.client_temp_id) {
                                self.activeOfflineParcel = Object.assign({}, self.activeOfflineParcel, {
                                    id: serverId || self.activeOfflineParcel.id,
                                    bond_number: officialBond || self.activeOfflineParcel.bond_number,
                                    temp_bond_number: officialBond || self.activeOfflineParcel.temp_bond_number,
                                    tracking_code: officialBond || self.activeOfflineParcel.tracking_code,
                                    _offline: false
                                });
                            }

                            await window.MursalOfflineDB.delete('outbox', op.operation_uuid);

                            if (op.client_temp_id && String(op.client_temp_id).startsWith('OFF-')) {
                                await cleanupOptimisticEntity(op.client_temp_id);
                            }

                            const refNum = officialBond || officialTracking || officialReceipt;
                            if (refNum) {
                                syncedRefs.push(refNum);
                            }
                            syncedCount++;
                        } else {
                            op.status = 'failed';
                            op.error = (res && (res.error || res.message)) || 'تعذر تنفيذ العملية على الخادم';
                            op.failed_at = new Date().toISOString();
                            await window.MursalOfflineDB.put('outbox', op);
                            failedCount++;
                        }
                    }
                }

                // Step 7: Refresh bootstrap data with latest official server IDs & dispatch completion event
                if (syncedCount > 0) {
                    await this.refreshOfflineData(false);
                } else {
                    const formattedNow = formatArabicTimestamp(new Date());
                    self.lastSyncAt = formattedNow;
                    localStorage.setItem(STORAGE_LAST_SYNC_AT, formattedNow);
                }

                if (syncedCount > 0 && failedCount === 0) {
                    const refsText = syncedRefs.length > 0
                        ? ` (${syncedRefs.slice(0, 3).join(' ، ')}${syncedRefs.length > 3 ? '...' : ''})`
                        : '';
                    self.showToast(`تمت مزامنة ${syncedCount} عملية بنجاح واعتماد الأرقام الرسمية${refsText} ✅`, 'success');
                } else if (syncedCount > 0 && failedCount > 0) {
                    self.showToast(`تمت مزامنة ${syncedCount} عملية، وتعذرت ${failedCount} عملية (راجع درج المزامنة)`, 'warning');
                } else if (failedCount > 0) {
                    self.showToast(`تعذرت مزامنة ${failedCount} عملية — افتح درج المزامنة لمراجعة السبب`, 'error');
                }

                window.dispatchEvent(
                    new CustomEvent('mursal-sync-completed', {
                        detail: { syncedCount, failedCount, syncedRefs }
                    })
                );
            } finally {
                self.isSyncing = false;
                await this.refreshOutboxState();
            }
        }
    };

    /**
     * Remove optimistic OFF- record from entity stores once synced or deleted
     */
    async function cleanupOptimisticEntity(tempId) {
        if (!tempId || !window.MursalOfflineDB) return;
        const stores = [
            'pending_parcels',
            'recent_shipments',
            'customers',
            'pending_passengers',
            'drivers',
            'offices',
            'cash_categories'
        ];
        for (const s of stores) {
            try {
                await window.MursalOfflineDB.delete(s, tempId);
            } catch (_) {}
        }
    }

    function getDomCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function updateDomCsrfToken(token) {
        if (!token) return;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            meta.setAttribute('content', token);
        }
        document.querySelectorAll('input[name="_token"]').forEach((inp) => {
            inp.value = token;
        });
    }

    async function postMessageToServiceWorker(msg) {
        if (!('serviceWorker' in navigator)) return;
        try {
            if (navigator.serviceWorker.controller) {
                navigator.serviceWorker.controller.postMessage(msg);
                return;
            }
            const reg = await navigator.serviceWorker.ready;
            if (reg && reg.active) {
                reg.active.postMessage(msg);
            }
        } catch (_) {}
    }

    // =========================================================================
    // Queue Operation & Apply Rich Optimistic Updates
    // =========================================================================
    async function enqueueOfflineOperation({ endpointPath, method, payload, classification, sourceForm }) {
        const db = window.MursalOfflineDB;
        const self = S();
        const nowIso = new Date().toISOString();
        const nowMs = Date.now();
        const operationUuid = db ? db.uuidv4() : ('op-' + nowMs + '-' + Math.random().toString(16).slice(2));
        const bootMeta = db ? await db.getBootstrapMeta() : {};

        // Merge routeParams (e.g. customer_id, shipment_id, package_id, passenger_id) into payload
        const enrichedPayload = Object.assign({}, classification.routeParams || {}, payload || {});

        let clientTempId = null;
        let tempBond = null;
        let optimisticParcel = null;
        let optimisticEntity = null;

        // 1. Outgoing Shipment Create -> Temp Bond + Pending Parcel + Receipt Print Modal!
        if (classification.action === 'shipment.create') {
            const bondGen = db
                ? await db.nextTempBondNumber()
                : { tempId: 'OFF-SHP-' + nowMs, tempBond: 'BR-OFF-001' };

            clientTempId = bondGen.tempId;
            tempBond = bondGen.tempBond;

            // Resolve destination display name from destinations store or visible combobox input
            let destinationName = '';
            if (db && enrichedPayload.receiver_branch_id) {
                const destinations = await db.getAll('destinations');
                const matchedDest = destinations.find((d) => {
                    if (!d) return false;
                    if (enrichedPayload.office_id && String(d.office_id) === String(enrichedPayload.office_id)) {
                        return String(d.branch_id) === String(enrichedPayload.receiver_branch_id);
                    }
                    return String(d.branch_id) === String(enrichedPayload.receiver_branch_id);
                });
                if (matchedDest && matchedDest.name) {
                    destinationName = matchedDest.name;
                }
            }
            if (!destinationName && sourceForm) {
                const destInput = sourceForm.querySelector('input[placeholder*="الفرع"], input[placeholder*="الوجهة"]');
                if (destInput && destInput.value) {
                    destinationName = destInput.value.trim();
                }
            }

            // Resolve sender/receiver from customers store if ID selected
            let senderName = String(enrichedPayload.sender_name || '').trim();
            let senderPhone = String(enrichedPayload.sender_phone || '').trim();
            let receiverName = String(enrichedPayload.receiver_name || '').trim();
            let receiverPhone = String(enrichedPayload.receiver_phone || '').trim();

            if (db && (enrichedPayload.sender_customer_id || enrichedPayload.receiver_customer_id)) {
                if (enrichedPayload.sender_customer_id && (!senderName || !senderPhone)) {
                    const sc = await db.get('customers', Number(enrichedPayload.sender_customer_id)) ||
                               await db.get('customers', String(enrichedPayload.sender_customer_id));
                    if (sc) {
                        senderName = senderName || sc.name || '';
                        senderPhone = senderPhone || sc.phone || '';
                    }
                }
                if (enrichedPayload.receiver_customer_id && (!receiverName || !receiverPhone)) {
                    const rc = await db.get('customers', Number(enrichedPayload.receiver_customer_id)) ||
                               await db.get('customers', String(enrichedPayload.receiver_customer_id));
                    if (rc) {
                        receiverName = receiverName || rc.name || '';
                        receiverPhone = receiverPhone || rc.phone || '';
                    }
                }
            }

            const packageFee = parseFloat(enrichedPayload.package_fee) || 0;
            const honeyFee = parseFloat(enrichedPayload.honey_fee) || 0;
            const otherFee = parseFloat(enrichedPayload.other_fee) || 0;
            const totalAmount = parseFloat(enrichedPayload.total_amount) || (packageFee + honeyFee);
            const showOtherFee = Boolean(
                enrichedPayload.show_other_fee_in_receipt === '1' ||
                enrichedPayload.show_other_fee_in_receipt === true ||
                enrichedPayload.show_other_fee_in_receipt === 1
            );
            const isPriceAgreed = !(
                enrichedPayload.is_price_agreed === '0' ||
                enrichedPayload.is_price_agreed === false ||
                enrichedPayload.is_price_agreed === 0
            );

            optimisticParcel = {
                id: clientTempId,
                client_temp_id: clientTempId,
                operation_uuid: operationUuid,
                uuid: clientTempId,
                bond_number: tempBond,
                temp_bond: tempBond,
                temp_bond_number: tempBond,
                code: tempBond,
                tracking_code: tempBond,
                sender_customer_id: enrichedPayload.sender_customer_id || null,
                sender_name: senderName || 'عميل نقدي',
                sender_phone: senderPhone || '---',
                sender_branch: bootMeta.branch_name || 'الفرع الرئيسي',
                receiver_customer_id: enrichedPayload.receiver_customer_id || null,
                receiver_name: receiverName || 'مستلم غير محدد',
                receiver_phone: receiverPhone || '---',
                customer_name: receiverName || 'مستلم غير محدد',
                receiver_branch_id: enrichedPayload.receiver_branch_id ? Number(enrichedPayload.receiver_branch_id) : null,
                receiver_branch: destinationName || 'فرع غير محدد',
                branch_name: destinationName || 'فرع غير محدد',
                office_id: enrichedPayload.office_id || null,
                package_type: enrichedPayload.package_type || 'طرد',
                parcels_quantity: enrichedPayload.parcels_quantity || 1,
                weight: enrichedPayload.weight || 0,
                no_gallons_honey: enrichedPayload.no_gallons_honey || 0,
                no_honey_jars: enrichedPayload.no_honey_jars || 0,
                package_fee: packageFee,
                honey_fee: honeyFee,
                other_fee: otherFee,
                other_fee_description: enrichedPayload.other_fee_description || '',
                show_other_fee_in_receipt: showOtherFee,
                total_amount: totalAmount,
                partial_amount: parseFloat(enrichedPayload.partial_amount) || 0,
                payment_method: enrichedPayload.payment_method || 'prepaid',
                payment_key: enrichedPayload.payment_method || 'prepaid',
                is_price_agreed: isPriceAgreed,
                notes: enrichedPayload.notes || '',
                creator_name: (bootMeta.user && bootMeta.user.name) || 'موظف الفرع',
                status: 'pending',
                status_label: 'محفوظ محلياً (بانتظار المزامنة)',
                created_at: nowIso,
                _offline: true
            };

            if (db) {
                await db.put('pending_parcels', optimisticParcel);
                await db.put('recent_shipments', optimisticParcel);
            }
        }
        // 2. Customer Create -> Optimistic customer in IndexedDB + dispatch event
        else if (classification.action === 'customer.create') {
            clientTempId = nextClientTempId('OFF-CUS');
            optimisticEntity = {
                id: clientTempId,
                name: enrichedPayload.name || enrichedPayload.customer_name || 'عميل جديد',
                phone: enrichedPayload.phone || enrichedPayload.customer_phone || '',
                address: enrichedPayload.address || '',
                _offline: true,
                created_at: nowIso
            };
            if (db) {
                await db.put('customers', optimisticEntity);
            }
            window.dispatchEvent(
                new CustomEvent('mursal-local-entity-added', {
                    detail: { store: 'customers', entity: optimisticEntity, action: 'customer.create' }
                })
            );
        }
        // 3. Package Create -> Remove packaged parcel_ids from pending_parcels
        else if (classification.action === 'package.create') {
            clientTempId = nextClientTempId('OFF-PKG');
            const parcelIds = Array.isArray(enrichedPayload.parcel_ids) ? enrichedPayload.parcel_ids : [];
            if (db && parcelIds.length > 0) {
                for (const pid of parcelIds) {
                    const numPid = Number(pid);
                    if (!isNaN(numPid)) {
                        await db.delete('pending_parcels', numPid);
                    }
                    await db.delete('pending_parcels', String(pid));
                }
            }
        }
        // 4. Cash Category Create
        else if (classification.action === 'cash_category.create') {
            clientTempId = nextClientTempId('OFF-CAT');
            optimisticEntity = {
                id: clientTempId,
                name: enrichedPayload.name || 'تصنيف جديد',
                type: enrichedPayload.type || 'expense',
                _offline: true
            };
            if (db) {
                await db.put('cash_categories', optimisticEntity);
            }
            window.dispatchEvent(
                new CustomEvent('mursal-local-entity-added', {
                    detail: { store: 'cash_categories', entity: optimisticEntity, action: 'cash_category.create' }
                })
            );
        }
        // 5. Cash Transaction Create
        else if (classification.action === 'cash.create') {
            clientTempId = nextClientTempId('OFF-CSH');
        }
        // 6. Passenger Create
        else if (classification.action === 'passenger.create') {
            clientTempId = nextClientTempId('OFF-PSG');
            optimisticEntity = Object.assign({}, enrichedPayload, {
                id: clientTempId,
                status: 'pending',
                _offline: true,
                created_at: nowIso
            });
            if (db) {
                await db.put('pending_passengers', optimisticEntity);
            }
            window.dispatchEvent(
                new CustomEvent('mursal-local-entity-added', {
                    detail: { store: 'pending_passengers', entity: optimisticEntity, action: 'passenger.create' }
                })
            );
        }
        // 7. Trip Create
        else if (classification.action === 'trip.create') {
            clientTempId = nextClientTempId('OFF-TRP');
        }
        // 8. Batch Receive -> update in_transit_incoming statuses locally
        else if (classification.action === 'shipment.batch_receive') {
            clientTempId = nextClientTempId('OFF-RCV');
            const ids = enrichedPayload.shipment_ids || enrichedPayload.ids || enrichedPayload.parcel_ids || [];
            if (db && Array.isArray(ids) && ids.length > 0) {
                for (const rawId of ids) {
                    const numId = Number(rawId);
                    const rec = (!isNaN(numId) && await db.get('in_transit_incoming', numId)) ||
                                await db.get('in_transit_incoming', String(rawId));
                    if (rec) {
                        rec.status = 'received_at_branch';
                        rec.status_label = 'مستلمة محلياً (بانتظار المزامنة)';
                        rec._offline_received = true;
                        await db.put('in_transit_incoming', rec);
                    }
                }
            }
        }
        // 9. Generic / Other
        else {
            clientTempId = nextClientTempId('OFF-OP');
        }

        const title = typeof classification.titleBuilder === 'function'
            ? classification.titleBuilder(enrichedPayload, { tempBond, clientTempId })
            : classification.actionLabel;

        let subtitle = '';
        if (classification.action === 'shipment.create' && optimisticParcel) {
            subtitle = `${optimisticParcel.sender_name} ⟵ ${optimisticParcel.receiver_name} • ${optimisticParcel.receiver_branch} • ${optimisticParcel.total_amount} ر.ي`;
        } else if (classification.action === 'package.create') {
            const pCount = Array.isArray(enrichedPayload.parcel_ids) ? enrichedPayload.parcel_ids.length : 0;
            subtitle = `عدد الطرود: ${pCount}` + (enrichedPayload.driver_name ? ` • السائق: ${enrichedPayload.driver_name}` : '');
        } else if (classification.action === 'cash.create') {
            subtitle = `${enrichedPayload.transaction_date || ''} • ${enrichedPayload.payment_method === 'bank_transfer' ? 'تحويل بنكي' : 'نقدي'}${enrichedPayload.notes ? ' • ' + enrichedPayload.notes : ''}`;
        } else if (classification.action === 'customer.create') {
            subtitle = enrichedPayload.phone ? `الجوال: ${enrichedPayload.phone}` : '';
        } else if (classification.action === 'passenger.create') {
            subtitle = `${enrichedPayload.pickup_location || ''} ⟵ ${enrichedPayload.destination || ''} • ${enrichedPayload.passenger_number || ''}`;
        } else if (classification.action === 'trip.create') {
            const c = Array.isArray(enrichedPayload.passenger_ids) ? enrichedPayload.passenger_ids.length : 0;
            subtitle = `عدد الركاب: ${c}` + (enrichedPayload.driver_name ? ` • السائق: ${enrichedPayload.driver_name}` : '');
        } else if (enrichedPayload.notes) {
            subtitle = String(enrichedPayload.notes).slice(0, 80);
        }

        const outboxItem = {
            operation_uuid: operationUuid,
            action: classification.action,
            action_label: classification.actionLabel,
            page_key: classification.pageKey,
            title: title,
            subtitle: subtitle,
            endpoint: endpointPath,
            method: method || 'POST',
            client_temp_id: clientTempId,
            temp_bond: tempBond,
            temp_bond_number: tempBond,
            payload: enrichedPayload,
            parcel: optimisticParcel || null,
            status: 'pending',
            error: null,
            created_at: nowIso,
            timestamp: nowMs
        };

        if (db) {
            await db.put('outbox', outboxItem);
        }

        await storeObject.refreshOutboxState();
        requestSwBackgroundSync();

        window.dispatchEvent(
            new CustomEvent('mursal-outbox-updated', {
                detail: { added: outboxItem }
            })
        );

        // Post-enqueue UI transitions
        if (classification.action === 'shipment.create' && optimisticParcel) {
            self.activeOfflineParcel = optimisticParcel;
            self.receiptModalOpen = true;
            ensureFallbackReceiptModalMounted();
            self.showToast(`تم إصدار السند محلياً برقم مؤقت (${tempBond}) — يمكنك طباعته الآن ✅`, 'success');
        } else if (classification.action === 'package.create') {
            self.showToast('تم حفظ الإرسالية محلياً (وضع عدم الاتصال) — ستتم المزامنة فور عودة الإنترنت ✅', 'success');
            navigateToCachedUrlIfAvailable('/shipmentpackage/outgoing/index', sourceForm);
        } else {
            if (sourceForm) {
                closeOpenModalsCleanly(sourceForm);
            }
            self.showToast('تم الحفظ محلياً (وضع عدم الاتصال) — ستتم المزامنة فور عودة الإنترنت ✅', 'success');
        }

        return {
            outboxItem,
            clientTempId,
            tempBond,
            optimisticParcel,
            optimisticEntity
        };
    }

    /**
     * Navigate to target URL offline only if cached in morsal-pages-v2; otherwise reset form cleanly
     */
    async function navigateToCachedUrlIfAvailable(targetPath, sourceForm) {
        if ('caches' in window) {
            try {
                const cache = await caches.open('morsal-pages-v2');
                const hit = await cache.match(window.location.origin + targetPath);
                if (hit) {
                    setTimeout(() => {
                        window.location.href = targetPath;
                    }, 550);
                    return;
                }
            } catch (_) {}
        }
        if (sourceForm) {
            sourceForm.reset();
        }
    }

    // =========================================================================
    // 1. Capture-Phase <form> Submit Interceptor (ONLY when !navigator.onLine)
    // =========================================================================
    document.addEventListener(
        'submit',
        function (event) {
            // When online, let Laravel forms work 100% natively without any interference!
            if (navigator.onLine) {
                return;
            }

            const form = event.target;
            if (!form || form.tagName !== 'FORM') {
                return;
            }

            const rawMethod = (form.getAttribute('method') || 'GET').toUpperCase();
            if (rawMethod === 'GET') {
                return;
            }

            const rawAction = form.getAttribute('action') || window.location.href;
            let actionUrl;
            try {
                actionUrl = new URL(rawAction, window.location.origin);
            } catch (_) {
                return;
            }

            if (actionUrl.origin !== window.location.origin) {
                return;
            }

            if (isAuthFormAction(actionUrl.pathname)) {
                return;
            }

            // Respect HTML5 required/min/max validation before queuing
            if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
                event.preventDefault();
                event.stopImmediatePropagation();
                resetFormAlpineSubmitting(form);
                return;
            }

            const fd = new FormData(form);
            const spoofedMethod = String(fd.get('_method') || rawMethod).toUpperCase();
            const classification = classifyEndpoint(actionUrl.pathname, spoofedMethod === 'POST' ? 'POST' : spoofedMethod);

            if (!classification) {
                return;
            }

            // Intercept offline submission!
            event.preventDefault();
            event.stopImmediatePropagation();

            const payload = serializeFormData(fd, () => {
                S().showToast('تنبيه: لا يمكن إرفاق ملفات بدون إنترنت، تم حفظ البيانات النصية فقط', 'warning');
            });

            enqueueOfflineOperation({
                endpointPath: actionUrl.pathname + (actionUrl.search || ''),
                method: spoofedMethod,
                payload,
                classification,
                sourceForm: form
            }).finally(() => {
                resetFormAlpineSubmitting(form);
            });
        },
        true // Capture phase!
    );

    // =========================================================================
    // 2. Offline window.fetch Wrapper (ONLY intercepts mutations when !navigator.onLine)
    // =========================================================================
    async function extractFetchBodyPayload(input, init) {
        const body = init && init.body !== undefined ? init.body : null;
        if (!body) {
            if (input instanceof Request) {
                try {
                    const cloned = input.clone();
                    const ct = cloned.headers.get('Content-Type') || '';
                    if (ct.includes('application/json')) {
                        return await cloned.json();
                    }
                    if (ct.includes('multipart/form-data') || ct.includes('application/x-www-form-urlencoded')) {
                        const fd = await cloned.formData();
                        return serializeFormData(fd);
                    }
                } catch (_) {}
            }
            return {};
        }

        if (typeof body === 'string') {
            try {
                return JSON.parse(body);
            } catch (_) {
                const params = new URLSearchParams(body);
                const obj = {};
                for (const [k, v] of params.entries()) {
                    if (k !== '_token') obj[k] = v;
                }
                return obj;
            }
        }

        if (typeof FormData !== 'undefined' && body instanceof FormData) {
            return serializeFormData(body);
        }

        if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
            const obj = {};
            for (const [k, v] of body.entries()) {
                if (k !== '_token') obj[k] = v;
            }
            return obj;
        }

        return {};
    }

    window.fetch = async function (input, init) {
        // When online, pass directly to native fetch without overhead
        if (navigator.onLine) {
            return _nativeFetch(input, init);
        }

        const method = String(
            (init && init.method) ||
            (input instanceof Request ? input.method : 'GET')
        ).toUpperCase();

        if (!['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
            return _nativeFetch(input, init);
        }

        const rawUrl = typeof input === 'string'
            ? input
            : (input instanceof URL ? input.href : (input && input.url ? input.url : ''));

        let parsedUrl;
        try {
            parsedUrl = new URL(rawUrl, window.location.origin);
        } catch (_) {
            return _nativeFetch(input, init);
        }

        if (parsedUrl.origin !== window.location.origin) {
            return _nativeFetch(input, init);
        }

        if (isAuthFormAction(parsedUrl.pathname) || parsedUrl.pathname.startsWith('/offline-sync/')) {
            return _nativeFetch(input, init);
        }

        const payload = await extractFetchBodyPayload(input, init);
        const effectiveMethod = String(payload._method || method).toUpperCase();

        // Special Rich Offline Handler: Barcode Scan Receive (/shipment/incoming/scan/receive)
        if (parsedUrl.pathname === '/shipment/incoming/scan/receive' && method === 'POST') {
            return handleOfflineBarcodeScanReceive(payload);
        }

        // Special Graceful Offline Handler: WhatsApp triggers (/whatsapp/*)
        if (parsedUrl.pathname.startsWith('/whatsapp/')) {
            const classification = classifyEndpoint(parsedUrl.pathname, effectiveMethod);
            if (classification) {
                await enqueueOfflineOperation({
                    endpointPath: parsedUrl.pathname + (parsedUrl.search || ''),
                    method: effectiveMethod,
                    payload,
                    classification,
                    sourceForm: null
                });
            }
            return new Response(
                JSON.stringify({
                    success: false,
                    offline: true,
                    fallback: false,
                    message: 'أنت غير متصل حالياً — تم جدولة الإرسال عند عودة الإنترنت'
                }),
                {
                    status: 200,
                    headers: { 'Content-Type': 'application/json; charset=utf-8' }
                }
            );
        }

        // General JSON POST/PUT/PATCH/DELETE offline interception
        const classification = classifyEndpoint(parsedUrl.pathname, effectiveMethod);
        if (!classification) {
            return _nativeFetch(input, init);
        }

        const queued = await enqueueOfflineOperation({
            endpointPath: parsedUrl.pathname + (parsedUrl.search || ''),
            method: effectiveMethod,
            payload,
            classification,
            sourceForm: null
        });

        return new Response(
            JSON.stringify({
                success: true,
                offline: true,
                message: 'تم الحفظ محلياً بدون إنترنت',
                id: queued.clientTempId,
                client_temp_id: queued.clientTempId,
                operation_uuid: queued.outboxItem.operation_uuid,
                data: queued.optimisticEntity || queued.optimisticParcel || payload
            }),
            {
                status: 200,
                headers: { 'Content-Type': 'application/json; charset=utf-8' }
            }
        );
    };

    /**
     * Rich offline handler for /shipment/incoming/scan/receive
     * Matches ShipmentScanController JSON contract so scanner checkmark, sound & history work offline!
     */
    async function handleOfflineBarcodeScanReceive(payload) {
        const db = window.MursalOfflineDB;
        const bondNumber = String((payload && payload.bond_number) || '').trim().toUpperCase();

        if (!bondNumber) {
            return new Response(
                JSON.stringify({
                    success: false,
                    message: 'يرجى مسح باركود سند الشحنة.'
                }),
                { status: 422, headers: { 'Content-Type': 'application/json; charset=utf-8' } }
            );
        }

        // Prevent duplicate offline scans of the same bond
        if (db) {
            const outbox = await db.getAll('outbox');
            const alreadyQueued = outbox.find(
                (op) =>
                    op &&
                    op.action === 'shipment.scan_receive' &&
                    op.status !== 'synced' &&
                    String((op.payload && op.payload.bond_number) || '').trim().toUpperCase() === bondNumber
            );
            if (alreadyQueued) {
                return new Response(
                    JSON.stringify({
                        success: false,
                        already_received: true,
                        message: 'تم استلام هذه الشحنة محلياً مسبقاً وهي بانتظار المزامنة.',
                        shipment: {
                            bond_number: bondNumber,
                            status: 'received_at_branch'
                        }
                    }),
                    { status: 409, headers: { 'Content-Type': 'application/json; charset=utf-8' } }
                );
            }
        }

        const lookup = db ? await db.findShipmentByBond(bondNumber) : null;
        const found = lookup ? lookup.shipment : null;

        if (found && found.status === 'received_at_branch') {
            return new Response(
                JSON.stringify({
                    success: false,
                    already_received: true,
                    message: 'تم استلام هذه الشحنة في الفرع مسبقاً.',
                    shipment: {
                        bond_number: found.bond_number || bondNumber,
                        status: 'received_at_branch'
                    }
                }),
                { status: 409, headers: { 'Content-Type': 'application/json; charset=utf-8' } }
            );
        }

        const bootMeta = db ? await db.getBootstrapMeta() : {};

        // Update local store record status to received_at_branch
        if (db && lookup && found) {
            const updatedRecord = Object.assign({}, found, {
                status: 'received_at_branch',
                status_label: 'مستلمة محلياً (بانتظار المزامنة)',
                _offline_received: true
            });
            await db.put(lookup.store, updatedRecord);
        }

        // Enqueue scan_receive in outbox
        const nowIso = new Date().toISOString();
        const opUuid = db ? db.uuidv4() : ('scan-' + Date.now());
        if (db) {
            await db.put('outbox', {
                operation_uuid: opUuid,
                action: 'shipment.scan_receive',
                action_label: 'استلام بالباركود',
                page_key: 'shipment.incoming',
                title: `استلام طرد بالباركود #${bondNumber}`,
                endpoint: '/shipment/incoming/scan/receive',
                method: 'POST',
                client_temp_id: nextClientTempId('OFF-SCN'),
                temp_bond: bondNumber,
                payload: { bond_number: bondNumber },
                status: 'pending',
                error: null,
                created_at: nowIso,
                timestamp: Date.now()
            });
        }

        await storeObject.refreshOutboxState();
        requestSwBackgroundSync();

        const matchedResponseShipment = found
            ? {
                id: found.id,
                bond_number: found.bond_number || bondNumber,
                status: 'received_at_branch',
                status_label: 'مستلمة محلياً (بانتظار المزامنة)',
                sender: {
                    name: found.sender_name || (found.sender && found.sender.name) || (found.senderCustomer && found.senderCustomer.name) || '---',
                    phone: found.sender_phone || (found.sender && found.sender.phone) || (found.senderCustomer && found.senderCustomer.phone) || '---'
                },
                receiver: {
                    name: found.receiver_name || (found.receiver && found.receiver.name) || (found.receiverCustomer && found.receiverCustomer.name) || '---',
                    phone: found.receiver_phone || (found.receiver && found.receiver.phone) || (found.receiverCustomer && found.receiverCustomer.phone) || '---'
                },
                sender_branch: found.sender_branch || found.sender_branch_name || '---',
                receiver_branch: found.receiver_branch || found.receiver_branch_name || bootMeta.branch_name || '---',
                package_type: found.package_type || 'طرد',
                details_url: '#'
            }
            : {
                id: 'OFF-SCN-' + Date.now(),
                bond_number: bondNumber,
                status: 'received_at_branch',
                status_label: 'مستلمة محلياً (بانتظار المزامنة)',
                sender: { name: 'مسجل بالباركود (محلي)', phone: '---' },
                receiver: { name: 'سيتم التحقق عند المزامنة', phone: '---' },
                sender_branch: '---',
                receiver_branch: bootMeta.branch_name || 'فرع الاستلام',
                package_type: 'طرد',
                details_url: '#'
            };

        return new Response(
            JSON.stringify({
                success: true,
                offline: true,
                message: 'تم استلام الطرد محلياً (سيُزامن عند الاتصال)',
                shipment: matchedResponseShipment
            }),
            {
                status: 200,
                headers: { 'Content-Type': 'application/json; charset=utf-8' }
            }
        );
    }

    // =========================================================================
    // Self-contained Fallback Receipt Modal (only mounted if layout lacks one)
    // =========================================================================
    function ensureFallbackReceiptModalMounted() {
        if (document.querySelector('[x-show*="receiptModalOpen"]') || document.getElementById('mursal-fallback-receipt-modal')) {
            return;
        }
        const wrapper = document.createElement('div');
        wrapper.id = 'mursal-fallback-receipt-modal';
        wrapper.setAttribute('dir', 'rtl');
        wrapper.innerHTML = `
            <div x-data x-show="$store.pwa && $store.pwa.receiptModalOpen" x-cloak
                 style="position:fixed;inset:0;z-index:99999;background:rgba(15,23,42,0.65);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;padding:16px;">
                <div style="background:#fff;border-radius:24px;max-width:440px;width:100%;padding:26px;box-shadow:0 24px 48px rgba(0,0,0,0.22);text-align:center;font-family:inherit;">
                    <div style="width:56px;height:56px;border-radius:18px;background:#ecfdf5;color:#059669;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;font-size:28px;font-weight:900;">✓</div>
                    <h3 style="font-size:18px;font-weight:900;color:#0f172a;margin:0 0 6px;">تم حفظ الطرد محلياً بنجاح</h3>
                    <p style="font-size:13px;color:#64748b;margin:0 0 16px;">رقم السند المؤقت: <strong dir="ltr" style="color:#0f172a;font-family:monospace;" x-text="$store.pwa.activeOfflineParcel ? $store.pwa.activeOfflineParcel.bond_number : ''"></strong></p>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;">
                        <button type="button" @click="$store.pwa.printOfflineReceipt($store.pwa.activeOfflineParcel, 'a5')"
                                style="padding:12px;border-radius:14px;border:none;background:#059669;color:#fff;font-weight:800;font-size:13px;cursor:pointer;">طباعة سند A5</button>
                        <button type="button" @click="$store.pwa.printOfflineReceipt($store.pwa.activeOfflineParcel, 'thermal')"
                                style="padding:12px;border-radius:14px;border:none;background:#1e293b;color:#fff;font-weight:800;font-size:13px;cursor:pointer;">طباعة حراري 80mm</button>
                    </div>
                    <button type="button" @click="$store.pwa.startNewOfflineParcel()"
                            style="width:100%;padding:11px;border-radius:14px;border:1px solid #cbd5e1;background:#f8fafc;color:#0f172a;font-weight:800;font-size:13px;cursor:pointer;">إضافة طرد جديد</button>
                </div>
            </div>
        `;
        document.body.appendChild(wrapper);
        if (window.Alpine && typeof window.Alpine.initTree === 'function') {
            try {
                window.Alpine.initTree(wrapper);
            } catch (_) {}
        }
    }

    // =========================================================================
    // Register Alpine.store('pwa') & Mirror onto window.MursalPWA
    // =========================================================================
    function registerAlpineStore() {
        if (_alpineRegistered) return;
        if (!window.Alpine || typeof window.Alpine.store !== 'function') return;

        _alpineRegistered = true;
        window.Alpine.store('pwa', storeObject);
        _reactiveStore = window.Alpine.store('pwa');
    }

    document.addEventListener('alpine:init', registerAlpineStore);
    if (window.Alpine && typeof window.Alpine.store === 'function') {
        registerAlpineStore();
    }

    // Build window.MursalPWA proxy facade forwarding all live properties & methods to S()
    const MursalPWAFacade = {};
    const stateKeys = [
        'isOnline',
        'isSyncing',
        'canInstall',
        'isStandalone',
        'drawerOpen',
        'pendingCount',
        'failedCount',
        'lastSyncAt',
        'cacheReady',
        'cacheProgress',
        'outboxItems',
        'receiptModalOpen',
        'activeOfflineParcel',
        'toast'
    ];
    stateKeys.forEach((prop) => {
        Object.defineProperty(MursalPWAFacade, prop, {
            enumerable: true,
            configurable: true,
            get() {
                return S()[prop];
            },
            set(val) {
                S()[prop] = val;
            }
        });
    });

    const methodKeys = [
        'showToast',
        'hideToast',
        'installApp',
        'openDrawer',
        'closeDrawer',
        'toggleDrawer',
        'closeReceiptModal',
        'startNewOfflineParcel',
        'refreshOutboxState',
        'getPendingForPage',
        'printOfflineReceipt',
        'removeOutboxItem',
        'retryOutboxItem',
        'refreshOfflineData',
        'syncNow'
    ];
    methodKeys.forEach((fnName) => {
        MursalPWAFacade[fnName] = function (...args) {
            const target = S();
            return target[fnName].apply(target, args);
        };
    });

    MursalPWAFacade.classifyEndpoint = classifyEndpoint;
    window.MursalPWA = MursalPWAFacade;

    // =========================================================================
    // Browser Events: Install Prompt, Connectivity, Service Worker & Auto-Bootstrap
    // =========================================================================
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        _deferredInstallPrompt = event;
        S().canInstall = !detectStandalone();
    });

    window.addEventListener('appinstalled', () => {
        _deferredInstallPrompt = null;
        S().canInstall = false;
        S().isStandalone = true;
        S().showToast('تم تثبيت تطبيق مرسل بنجاح على جهازك 🎉', 'success');
    });

    window.addEventListener('online', () => {
        S().isOnline = true;
        S().showToast('عاد الاتصال بالإنترنت — جاري مزامنة العمليات المعلقة...', 'info');
        setTimeout(() => {
            S().syncNow();
        }, 900);
    });

    window.addEventListener('offline', () => {
        S().isOnline = false;
        S().showToast('انقطع الاتصال بالإنترنت — تم تفعيل وضع الحفظ المحلي التلقائي', 'warning');
    });

    function initServiceWorker() {
        if (!('serviceWorker' in navigator)) {
            return;
        }

        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});

        navigator.serviceWorker.addEventListener('message', (event) => {
            const data = event.data;
            if (!data || typeof data !== 'object') return;

            if (data.type === 'WARM_PROGRESS') {
                S().cacheProgress = `${data.done || 0}/${data.total || 0}`;
            } else if (data.type === 'WARM_COMPLETE') {
                S().cacheReady = true;
                S().cacheProgress = '';
                localStorage.setItem(STORAGE_CACHE_READY, '1');
            } else if (data.type === 'TRIGGER_OUTBOX_SYNC') {
                if (navigator.onLine) {
                    S().syncNow();
                }
            }
        });
    }

    async function bootEngine() {
        // Double-check Alpine registration in case Alpine initialized without firing early listener
        if (!_alpineRegistered && window.Alpine && typeof window.Alpine.store === 'function') {
            registerAlpineStore();
        }

        initServiceWorker();

        if (!window.MursalOfflineDB) {
            return;
        }

        await window.MursalOfflineDB.open();
        const stateSummary = await S().refreshOutboxState();

        // Only auto-sync / auto-bootstrap on authenticated application pages
        if (isGuestOrAuthPath(window.location.pathname)) {
            return;
        }

        if (navigator.onLine) {
            if (stateSummary.pendingCount > 0) {
                setTimeout(() => {
                    S().syncNow();
                }, 1500);
            } else {
                const lastBootstrapMs = Number(localStorage.getItem(STORAGE_LAST_BOOTSTRAP_MS) || 0);
                const isStale = !lastBootstrapMs || (Date.now() - lastBootstrapMs) > BOOTSTRAP_STALE_MS;
                if (isStale) {
                    setTimeout(() => {
                        S().refreshOfflineData(true);
                    }, 2000);
                }
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootEngine);
    } else {
        bootEngine();
    }
})(window, document);
