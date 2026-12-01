/**
 * Mursal Offline IndexedDB Engine (window.MursalOfflineDB)
 * Database: mursal_offline_v1 (v1)
 * Promise-based store manager for bootstrap datasets, optimistic records, outbox queue, and ID mappings.
 */
(function (window) {
    'use strict';

    const DB_NAME = 'mursal_offline_v1';
    const DB_VERSION = 1;

    const STORE_SCHEMAS = {
        meta: { keyPath: 'key' },
        customers: { keyPath: 'id' },
        destinations: { keyPath: 'key' },
        drivers: { keyPath: 'id' },
        offices: { keyPath: 'id' },
        branches: { keyPath: 'id' },
        cash_categories: { keyPath: 'id' },
        brokers: { keyPath: 'id' },
        pending_parcels: { keyPath: 'id' },
        in_transit_incoming: { keyPath: 'id' },
        recent_shipments: { keyPath: 'id' },
        pending_passengers: { keyPath: 'id' },
        outbox: {
            keyPath: 'operation_uuid',
            indexes: [
                { name: 'status', keyPath: 'status', options: { unique: false } },
                { name: 'created_at', keyPath: 'created_at', options: { unique: false } },
                { name: 'page_key', keyPath: 'page_key', options: { unique: false } }
            ]
        },
        id_mappings: { keyPath: 'client_temp_id' }
    };

    const ENTITY_STORES = [
        'customers',
        'destinations',
        'drivers',
        'offices',
        'branches',
        'cash_categories',
        'brokers',
        'pending_parcels',
        'in_transit_incoming',
        'recent_shipments',
        'pending_passengers'
    ];

    let _dbPromise = null;
    let _lastTempTs = 0;

    // In-memory fallback if IndexedDB is unavailable (e.g. restricted webview)
    const _memoryFallback = {};
    Object.keys(STORE_SCHEMAS).forEach((s) => {
        _memoryFallback[s] = new Map();
    });

    function isOfflineId(val) {
        return typeof val === 'string' && val.startsWith('OFF-');
    }

    const MursalOfflineDB = {
        dbName: DB_NAME,
        version: DB_VERSION,

        /**
         * Generate RFC4122 UUID v4
         */
        uuidv4() {
            if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
                return crypto.randomUUID();
            }
            if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
                const bytes = new Uint8Array(16);
                crypto.getRandomValues(bytes);
                bytes[6] = (bytes[6] & 0x0f) | 0x40;
                bytes[8] = (bytes[8] & 0x3f) | 0x80;
                const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
                return (
                    hex.slice(0, 8) + '-' +
                    hex.slice(8, 12) + '-' +
                    hex.slice(12, 16) + '-' +
                    hex.slice(16, 20) + '-' +
                    hex.slice(20)
                );
            }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                const r = (Math.random() * 16) | 0;
                const v = c === 'x' ? r : (r & 0x3) | 0x8;
                return v.toString(16);
            });
        },

        /**
         * Open (or reuse) IndexedDB connection
         */
        open() {
            if (_dbPromise) {
                return _dbPromise;
            }

            if (typeof indexedDB === 'undefined') {
                return Promise.resolve(null);
            }

            _dbPromise = new Promise((resolve, reject) => {
                let request;
                try {
                    request = indexedDB.open(DB_NAME, DB_VERSION);
                } catch (err) {
                    _dbPromise = null;
                    resolve(null);
                    return;
                }

                request.onupgradeneeded = function (event) {
                    const db = event.target.result;
                    Object.keys(STORE_SCHEMAS).forEach((storeName) => {
                        const schema = STORE_SCHEMAS[storeName];
                        let store;
                        if (!db.objectStoreNames.contains(storeName)) {
                            store = db.createObjectStore(storeName, { keyPath: schema.keyPath });
                        } else {
                            store = event.target.transaction.objectStore(storeName);
                        }

                        if (Array.isArray(schema.indexes)) {
                            schema.indexes.forEach((idx) => {
                                if (!store.indexNames.contains(idx.name)) {
                                    store.createIndex(idx.name, idx.keyPath, idx.options || { unique: false });
                                }
                            });
                        }
                    });
                };

                request.onsuccess = function (event) {
                    const db = event.target.result;
                    db.onversionchange = function () {
                        db.close();
                        _dbPromise = null;
                    };
                    db.onclose = function () {
                        _dbPromise = null;
                    };
                    resolve(db);
                };

                request.onerror = function () {
                    _dbPromise = null;
                    reject(request.error || new Error('Failed to open IndexedDB'));
                };

                request.onblocked = function () {
                    _dbPromise = null;
                };
            }).catch(() => {
                _dbPromise = null;
                return null;
            });

            return _dbPromise;
        },

        /**
         * Read a single item by primary key
         */
        async get(storeName, key) {
            if (!STORE_SCHEMAS[storeName] || key === undefined || key === null) {
                return null;
            }
            const db = await this.open();
            if (!db) {
                return _memoryFallback[storeName].get(key) || null;
            }

            return new Promise((resolve, reject) => {
                try {
                    const tx = db.transaction(storeName, 'readonly');
                    const store = tx.objectStore(storeName);
                    const req = store.get(key);
                    req.onsuccess = () => resolve(req.result !== undefined ? req.result : null);
                    req.onerror = () => reject(req.error);
                } catch (err) {
                    reject(err);
                }
            });
        },

        /**
         * Read all records from a store
         */
        async getAll(storeName) {
            if (!STORE_SCHEMAS[storeName]) {
                return [];
            }
            const db = await this.open();
            if (!db) {
                return Array.from(_memoryFallback[storeName].values());
            }

            return new Promise((resolve, reject) => {
                try {
                    const tx = db.transaction(storeName, 'readonly');
                    const store = tx.objectStore(storeName);
                    const req = store.getAll();
                    req.onsuccess = () => resolve(Array.isArray(req.result) ? req.result : []);
                    req.onerror = () => reject(req.error);
                } catch (err) {
                    reject(err);
                }
            });
        },

        /**
         * Insert or update a single record
         */
        async put(storeName, val) {
            const schema = STORE_SCHEMAS[storeName];
            if (!schema || !val || typeof val !== 'object') {
                return null;
            }
            const keyVal = val[schema.keyPath];
            if (keyVal === undefined || keyVal === null) {
                return null;
            }

            const db = await this.open();
            if (!db) {
                _memoryFallback[storeName].set(keyVal, val);
                return val;
            }

            return new Promise((resolve, reject) => {
                try {
                    const tx = db.transaction(storeName, 'readwrite');
                    const store = tx.objectStore(storeName);
                    store.put(val);
                    tx.oncomplete = () => resolve(val);
                    tx.onerror = () => reject(tx.error);
                } catch (err) {
                    reject(err);
                }
            });
        },

        /**
         * Batch insert/update records in one atomic transaction
         */
        async putMany(storeName, items, clearFirst = false) {
            const schema = STORE_SCHEMAS[storeName];
            if (!schema) {
                return 0;
            }
            const list = Array.isArray(items) ? items : [];
            const db = await this.open();

            if (!db) {
                if (clearFirst) {
                    _memoryFallback[storeName].clear();
                }
                let count = 0;
                list.forEach((item, idx) => {
                    if (!item || typeof item !== 'object') return;
                    const normalized = Object.assign({}, item);
                    if (normalized[schema.keyPath] === undefined || normalized[schema.keyPath] === null) {
                        if (storeName === 'destinations') {
                            normalized.key = String(normalized.id || ('dest_' + idx));
                        } else {
                            return;
                        }
                    }
                    _memoryFallback[storeName].set(normalized[schema.keyPath], normalized);
                    count++;
                });
                return count;
            }

            return new Promise((resolve, reject) => {
                try {
                    const tx = db.transaction(storeName, 'readwrite');
                    const store = tx.objectStore(storeName);

                    if (clearFirst) {
                        store.clear();
                    }

                    let count = 0;
                    list.forEach((item, idx) => {
                        if (!item || typeof item !== 'object') return;
                        const record = Object.assign({}, item);
                        if (record[schema.keyPath] === undefined || record[schema.keyPath] === null) {
                            if (storeName === 'destinations') {
                                record.key = String(record.id || ('dest_' + idx));
                            } else {
                                return;
                            }
                        }
                        store.put(record);
                        count++;
                    });

                    tx.oncomplete = () => resolve(count);
                    tx.onerror = () => reject(tx.error);
                } catch (err) {
                    reject(err);
                }
            });
        },

        /**
         * Delete a record by primary key
         */
        async delete(storeName, key) {
            if (!STORE_SCHEMAS[storeName] || key === undefined || key === null) {
                return false;
            }
            const db = await this.open();
            if (!db) {
                return _memoryFallback[storeName].delete(key);
            }

            return new Promise((resolve, reject) => {
                try {
                    const tx = db.transaction(storeName, 'readwrite');
                    const store = tx.objectStore(storeName);
                    store.delete(key);
                    tx.oncomplete = () => resolve(true);
                    tx.onerror = () => reject(tx.error);
                } catch (err) {
                    reject(err);
                }
            });
        },

        /**
         * Clear all records in a store
         */
        async clear(storeName) {
            if (!STORE_SCHEMAS[storeName]) {
                return false;
            }
            const db = await this.open();
            if (!db) {
                _memoryFallback[storeName].clear();
                return true;
            }

            return new Promise((resolve, reject) => {
                try {
                    const tx = db.transaction(storeName, 'readwrite');
                    const store = tx.objectStore(storeName);
                    store.clear();
                    tx.oncomplete = () => resolve(true);
                    tx.onerror = () => reject(tx.error);
                } catch (err) {
                    reject(err);
                }
            });
        },

        /**
         * Convenience getter for bootstrap_meta
         */
        async getBootstrapMeta() {
            return (await this.get('meta', 'bootstrap_meta')) || {};
        },

        /**
         * Save full server bootstrap payload while preserving local OFF- optimistic records
         * from any unsynced outbox items!
         */
        async saveBootstrap(data) {
            if (!data || typeof data !== 'object') {
                return null;
            }

            const rawMeta = data.meta || data.bootstrap_meta || {};
            const companyObj = Object.assign(
                {},
                rawMeta.company || {},
                data.company || {}
            );
            const userObj = Object.assign(
                {},
                rawMeta.user || {},
                data.user || {}
            );
            const branchObj = rawMeta.branch || data.branch || {};

            const bootstrapMeta = Object.assign({}, rawMeta, {
                key: 'bootstrap_meta',
                company: {
                    id: companyObj.id ?? rawMeta.app_id ?? data.app_id ?? null,
                    name: companyObj.name || rawMeta.company_name || data.company_name || 'نظام مرسل',
                    phone: companyObj.phone || rawMeta.company_phone || data.company_phone || '',
                    logo_url: companyObj.logo_data_uri || companyObj.logo_url || companyObj.logo || '',
                    logo: companyObj.logo_data_uri || companyObj.logo || companyObj.logo_url || '',
                    primary_color: companyObj.primary_color || (companyObj.theme && companyObj.theme.primary) || rawMeta.primary_color || '#059669',
                    terms_and_conditions: Array.isArray(companyObj.terms_and_conditions)
                        ? companyObj.terms_and_conditions
                        : (Array.isArray(rawMeta.terms_and_conditions) ? rawMeta.terms_and_conditions : []),
                    branch_addresses: Array.isArray(companyObj.branch_addresses)
                        ? companyObj.branch_addresses
                        : (Array.isArray(rawMeta.branch_addresses) ? rawMeta.branch_addresses : []),
                    main_branch: companyObj.main_branch || null,
                    headquarters: companyObj.headquarters || null,
                    other_phones: companyObj.other_phones || ''
                },
                user: {
                    id: userObj.id ?? null,
                    name: userObj.name || rawMeta.user_name || 'موظف النظام',
                    type: userObj.type || userObj.role || ''
                },
                branch_id: rawMeta.branch_id ?? data.branch_id ?? branchObj.id ?? null,
                branch_name: rawMeta.branch_name || data.branch_name || branchObj.name || 'الفرع الرئيسي',
                branch_code: String(rawMeta.branch_code || data.branch_code || branchObj.code || 'BR').toUpperCase(),
                next_bond_seq: Number(rawMeta.next_bond_seq ?? data.next_bond_seq ?? 1) || 1,
                precache_urls: Array.isArray(data.precache_urls)
                    ? data.precache_urls
                    : (Array.isArray(rawMeta.precache_urls) ? rawMeta.precache_urls : []),
                synced_at: data.synced_at || data.generated_at || new Date().toISOString()
            });

            await this.put('meta', bootstrapMeta);

            // Inspect unsynced outbox items so we preserve local OFF- records and local state mutations
            const outboxItems = await this.getAll('outbox');
            const unsyncedItems = outboxItems.filter((op) => op && op.status !== 'synced');

            const unsyncedTempIds = new Set();
            const locallyPackagedParcelIds = new Set();
            const locallyReceivedBonds = new Set();
            const locallyReceivedIds = new Set();
            let unsyncedShipmentsCount = 0;

            unsyncedItems.forEach((op) => {
                if (op.client_temp_id) {
                    unsyncedTempIds.add(String(op.client_temp_id));
                }
                if (op.action === 'shipment.create') {
                    unsyncedShipmentsCount++;
                }
                if (op.action === 'package.create' && op.payload && Array.isArray(op.payload.parcel_ids)) {
                    op.payload.parcel_ids.forEach((pid) => locallyPackagedParcelIds.add(String(pid)));
                }
                if (op.action === 'shipment.scan_receive' && op.payload && op.payload.bond_number) {
                    locallyReceivedBonds.add(String(op.payload.bond_number).trim().toUpperCase());
                }
                if (op.action === 'shipment.batch_receive' && op.payload) {
                    const ids = op.payload.shipment_ids || op.payload.ids || op.payload.parcel_ids || [];
                    if (Array.isArray(ids)) {
                        ids.forEach((sid) => locallyReceivedIds.add(String(sid)));
                    }
                }
            });

            // Reset local_seq_offset only when all offline shipments have been synced
            if (unsyncedShipmentsCount === 0) {
                await this.put('meta', { key: 'local_seq_offset', value: 0 });
            }

            // Populate each entity store while preserving unsynced local OFF- records
            for (const storeName of ENTITY_STORES) {
                const incomingList =
                    data[storeName] ??
                    (data.entities && data.entities[storeName]) ??
                    (data.datasets && data.datasets[storeName]) ??
                    (data.data && data.data[storeName]);

                if (!Array.isArray(incomingList)) {
                    continue;
                }

                const schema = STORE_SCHEMAS[storeName];
                const pk = schema.keyPath;

                // Preserve existing local OFF- records linked to unsynced outbox items
                let preservedLocal = [];
                if (unsyncedItems.length > 0 && pk === 'id') {
                    const existing = await this.getAll(storeName);
                    preservedLocal = existing.filter((rec) => {
                        if (!rec || rec.id === undefined || rec.id === null) return false;
                        const idStr = String(rec.id);
                        if (!isOfflineId(idStr) && !rec._offline) return false;
                        if (storeName === 'pending_parcels' && locallyPackagedParcelIds.has(idStr)) {
                            return false;
                        }
                        return unsyncedTempIds.has(idStr) || unsyncedItems.length > 0;
                    });
                }

                let mergedList = incomingList.slice();

                if (storeName === 'pending_parcels' && locallyPackagedParcelIds.size > 0) {
                    mergedList = mergedList.filter((p) => !locallyPackagedParcelIds.has(String(p.id)));
                }

                if (storeName === 'in_transit_incoming' && (locallyReceivedBonds.size > 0 || locallyReceivedIds.size > 0)) {
                    mergedList = mergedList.map((item) => {
                        const bond = String(item.bond_number || '').trim().toUpperCase();
                        const idStr = String(item.id || '');
                        if (locallyReceivedBonds.has(bond) || locallyReceivedIds.has(idStr)) {
                            return Object.assign({}, item, {
                                status: 'received_at_branch',
                                status_label: 'مستلمة محلياً (بانتظار المزامنة)',
                                _offline_received: true
                            });
                        }
                        return item;
                    });
                }

                if (preservedLocal.length > 0) {
                    const serverIds = new Set(mergedList.map((r) => String(r && r[pk])));
                    const uniqueLocal = preservedLocal.filter((r) => !serverIds.has(String(r[pk])));
                    mergedList = uniqueLocal.concat(mergedList);
                }

                await this.putMany(storeName, mergedList, true);
            }

            return bootstrapMeta;
        },

        /**
         * Generate sequential temporary offline bond number & client_temp_id
         * Returns { tempId: 'OFF-SHP-<ts>', tempBond: '<BRANCH>-OFF-001' }
         */
        async nextTempBondNumber() {
            const bootMeta = await this.getBootstrapMeta();
            const offsetRec = await this.get('meta', 'local_seq_offset');
            const nextOffset = ((offsetRec && Number(offsetRec.value)) || 0) + 1;

            await this.put('meta', { key: 'local_seq_offset', value: nextOffset });

            const branchCode = String(bootMeta.branch_code || 'BR')
                .trim()
                .toUpperCase()
                .replace(/[^A-Z0-9]/g, '') || 'BR';

            const baseSeq = Number(bootMeta.next_bond_seq);
            const seq = (!isNaN(baseSeq) && baseSeq > 0)
                ? (baseSeq + nextOffset - 1)
                : nextOffset;

            const now = Math.max(Date.now(), _lastTempTs + 1);
            _lastTempTs = now;

            return {
                tempId: 'OFF-SHP-' + now,
                tempBond: `${branchCode}-OFF-${String(seq).padStart(3, '0')}`
            };
        },

        /**
         * Lookup a shipment across local stores by bond_number or code
         */
        async findShipmentByBond(rawBond) {
            const target = String(rawBond || '').trim().toUpperCase();
            if (!target) return null;

            const storesToSearch = ['in_transit_incoming', 'recent_shipments', 'pending_parcels'];
            for (const sName of storesToSearch) {
                const rows = await this.getAll(sName);
                for (const row of rows) {
                    if (!row) continue;
                    const b1 = String(row.bond_number || '').trim().toUpperCase();
                    const b2 = String(row.code || '').trim().toUpperCase();
                    const bShort = b1.includes('-') ? b1.split('-').slice(1).join('-') : '';
                    if (b1 === target || b2 === target || (bShort && bShort === target)) {
                        return { store: sName, shipment: row };
                    }
                }
            }
            return null;
        }
    };

    window.MursalOfflineDB = MursalOfflineDB;
})(window);
