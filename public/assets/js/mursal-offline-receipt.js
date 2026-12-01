/**
 * Mursal Offline Receipt Printer (window.MursalOfflineReceipt)
 * Supports:
 *  - 'a5'      : A5 Landscape (210mm x 148mm) matching SenderShipmentReceipt
 *  - 'thermal' : 80mm Thermal Receipt matching ThermalShipmentReceipt
 * Zero server round-trips; uses bootstrap_meta from MursalOfflineDB + window.qrcode SVG.
 */
(function (window, document) {
    'use strict';

    const ARABIC_DAYS = [
        'الأحد',
        'الإثنين',
        'الثلاثاء',
        'الأربعاء',
        'الخميس',
        'الجمعة',
        'السبت'
    ];

    const PAYMENT_LABELS = {
        prepaid: 'مدفوع مقدماً',
        cod: 'الدفع عند الاستلام',
        partial_payment: 'دفع جزئي',
        customer_credit: 'آجل (ذمة)'
    };

    const PACKAGE_TYPE_MAP = {
        carton: 'كرتون',
        bag: 'كيس',
        envelope: 'مغلف'
    };

    const DEFAULT_TERMS = [
        'أي سند لا يحمل ختم المكتب غير مقبول.',
        'المكتب غير مسؤول عن الطرد بعد شهر من استلامه.',
        'المكتب غير مسؤول عن الإجراءات الأمنية والجمركية.',
        'نحن غير مسؤولين عن الحريق وحوادث السير.',
        'الرجاء التأكد من بيانات السند قبل المغادرة.'
    ];

    function escapeHtml(val) {
        if (val === null || val === undefined) return '';
        return String(val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatMoney(num) {
        const n = Math.round(parseFloat(num) || 0);
        return n.toLocaleString('en-US');
    }

    function parseDateInfo(dateInput) {
        let d = dateInput ? new Date(dateInput) : new Date();
        if (isNaN(d.getTime())) {
            d = new Date();
        }
        const dayName = ARABIC_DAYS[d.getDay()] || '';
        const yyyy = d.getFullYear();
        const mm = String(d.getMonth() + 1).padStart(2, '0');
        const dd = String(d.getDate()).padStart(2, '0');
        let hours = d.getHours();
        const minutes = String(d.getMinutes()).padStart(2, '0');
        const period = hours >= 12 ? 'م' : 'ص';
        hours = hours % 12;
        if (hours === 0) hours = 12;
        const hh = String(hours).padStart(2, '0');

        return {
            day_name: dayName,
            formatted_date: `${yyyy} / ${mm} / ${dd}`,
            time_only: `${hh}:${minutes}`,
            period: period,
            date_iso: `${yyyy}-${mm}-${dd} ${hh}:${minutes} ${period}`
        };
    }

    /**
     * Dynamically ensure /assets/js/qrcode.min.js is loaded if cached in Service Worker
     */
    function ensureQrLibraryLoaded() {
        if (typeof window.qrcode === 'function') {
            return Promise.resolve(true);
        }
        return new Promise((resolve) => {
            const existing = document.querySelector('script[data-mursal-qrcode]');
            if (existing) {
                setTimeout(() => resolve(typeof window.qrcode === 'function'), 250);
                return;
            }
            const script = document.createElement('script');
            script.src = '/assets/js/qrcode.min.js';
            script.async = true;
            script.setAttribute('data-mursal-qrcode', '1');

            const timer = setTimeout(() => resolve(typeof window.qrcode === 'function'), 600);
            script.onload = () => {
                clearTimeout(timer);
                resolve(typeof window.qrcode === 'function');
            };
            script.onerror = () => {
                clearTimeout(timer);
                resolve(false);
            };
            (document.head || document.documentElement).appendChild(script);
        });
    }

    /**
     * Build responsive QR SVG using window.qrcode with clean fallback
     */
    function generateQrSvg(codeText, sizeMm = 26) {
        const cleanCode = String(codeText || 'OFFLINE').trim() || 'OFFLINE';

        if (typeof window.qrcode === 'function') {
            try {
                const qr = window.qrcode(0, 'M');
                qr.addData(cleanCode);
                qr.make();
                let svg = qr.createSvgTag(4, 0);

                // Inject responsive viewBox & 100% sizing
                svg = svg.replace(/<svg\b([^>]*)>/i, function (_, attrs) {
                    let w = null;
                    let h = null;
                    const wm = attrs.match(/\bwidth="(\d+(?:\.\d+)?)(?:px)?"/i);
                    const hm = attrs.match(/\bheight="(\d+(?:\.\d+)?)(?:px)?"/i);
                    if (wm) w = wm[1];
                    if (hm) h = hm[1];

                    const stripped = attrs
                        .replace(/\b(?:width|height)="[^"]*"/gi, '')
                        .trim();
                    const vb = (!/viewBox=/i.test(stripped) && w && h)
                        ? `viewBox="0 0 ${w} ${h}"`
                        : '';
                    return `<svg ${vb} width="100%" height="100%" preserveAspectRatio="xMidYMid meet" style="width:100%;height:100%;display:block;" ${stripped}>`;
                });
                return svg;
            } catch (_) {
                // Fall through to fallback SVG
            }
        }

        // Safe crisp fallback badge if qrcode library is unavailable
        const safeLabel = escapeHtml(cleanCode);
        return `
            <svg viewBox="0 0 120 120" width="100%" height="100%" style="width:${sizeMm}mm;height:${sizeMm}mm;display:block;" xmlns="http://www.w3.org/2000/svg">
                <rect x="2" y="2" width="116" height="116" rx="8" fill="#ffffff" stroke="#0f172a" stroke-width="3"/>
                <rect x="10" y="10" width="24" height="24" fill="none" stroke="#0f172a" stroke-width="4"/>
                <rect x="16" y="16" width="12" height="12" fill="#0f172a"/>
                <rect x="86" y="10" width="24" height="24" fill="none" stroke="#0f172a" stroke-width="4"/>
                <rect x="92" y="16" width="12" height="12" fill="#0f172a"/>
                <rect x="10" y="86" width="24" height="24" fill="none" stroke="#0f172a" stroke-width="4"/>
                <rect x="16" y="92" width="12" height="12" fill="#0f172a"/>
                <text x="60" y="64" text-anchor="middle" font-family="monospace" font-size="11" font-weight="bold" fill="#0f172a">${safeLabel}</text>
            </svg>
        `;
    }

    /**
     * Normalize parcel or outbox item + bootstrap_meta into unified receipt data
     */
    function normalizeReceiptModel(itemOrParcel, bootstrapMeta) {
        const raw = itemOrParcel || {};
        // Support outbox wrapper ({ payload, parcel, temp_bond, client_temp_id, status }) or direct parcel object
        const p = Object.assign(
            {},
            raw.payload || {},
            raw.parcel || {},
            raw
        );

        const meta = bootstrapMeta || {};
        const company = meta.company || {};
        const user = meta.user || {};

        const primaryColor = company.primary_color || meta.primary_color || '#059669';
        const logoUrl = company.logo_url || company.logo || '';
        const companyName = company.name || 'نظام مرسل للنقل والشحن';
        const companyPhone = company.phone ||
            (company.headquarters && company.headquarters.phones) ||
            (company.main_branch && company.main_branch.phones) ||
            '';

        let branchAddresses = Array.isArray(company.branch_addresses) ? company.branch_addresses.slice() : [];
        if (branchAddresses.length === 0 && meta.branch_name) {
            branchAddresses = [
                {
                    name: meta.branch_name,
                    address: '',
                    phone: companyPhone
                }
            ];
        }

        const termsRaw = Array.isArray(company.terms_and_conditions) && company.terms_and_conditions.length > 0
            ? company.terms_and_conditions
            : DEFAULT_TERMS;
        const terms = termsRaw
            .map((t) => String(t || '').trim())
            .filter((t) => t.length > 0);

        const bondNumber = String(
            p.bond_number ||
            p.temp_bond ||
            p.tempBond ||
            raw.temp_bond ||
            p.code ||
            p.client_temp_id ||
            'OFF-001'
        );

        const isUnsynced = Boolean(
            p._offline === true ||
            (raw.operation_uuid && raw.status !== 'synced') ||
            String(p.id || '').startsWith('OFF-') ||
            bondNumber.includes('-OFF-') ||
            bondNumber.startsWith('OFF-')
        );

        const senderName =
            p.sender_name ||
            (p.sender && p.sender.name) ||
            (p.senderCustomer && p.senderCustomer.name) ||
            (p.sender_customer && p.sender_customer.name) ||
            'عميل نقدي';

        const senderPhone =
            p.sender_phone ||
            (p.sender && p.sender.phone) ||
            (p.senderCustomer && p.senderCustomer.phone) ||
            (p.sender_customer && p.sender_customer.phone) ||
            '---';

        const senderBranch =
            p.sender_branch ||
            p.sender_branch_name ||
            meta.branch_name ||
            'الفرع الرئيسي';

        const receiverName =
            p.receiver_name ||
            p.customer_name ||
            (p.receiver && p.receiver.name) ||
            (p.receiverCustomer && p.receiverCustomer.name) ||
            (p.receiver_customer && p.receiver_customer.name) ||
            'مستلم غير محدد';

        const receiverPhone =
            p.receiver_phone ||
            (p.receiver && p.receiver.phone) ||
            (p.receiverCustomer && p.receiverCustomer.phone) ||
            (p.receiver_customer && p.receiver_customer.phone) ||
            '---';

        const receiverBranch =
            p.receiver_branch ||
            p.receiver_branch_name ||
            p.branch_name ||
            p.destination_name ||
            'الوجهة غير محددة';

        const receiverOffice = p.receiver_office || '';

        const rawPkgType = String(p.package_type || '').trim();
        const packageType = PACKAGE_TYPE_MAP[rawPkgType] || rawPkgType || 'طرد عادي';
        const parcelsQuantity = p.parcels_quantity ? String(p.parcels_quantity) : '';
        const weight = p.weight
            ? (String(p.weight).includes('كجم') ? String(p.weight) : `${p.weight} كجم`)
            : '';

        let honeyDetails = p.honey_details || '';
        if (!honeyDetails && (Number(p.no_gallons_honey) > 0 || Number(p.no_honey_jars) > 0)) {
            honeyDetails = `جوالين: ${Number(p.no_gallons_honey) || 0} | قروف: ${Number(p.no_honey_jars) || 0}`;
        }

        const packageFee = parseFloat(p.package_fee) || 0;
        const honeyFee = parseFloat(p.honey_fee) || 0;
        const baseTotal = parseFloat(p.total_amount) || (packageFee + honeyFee) || 0;
        const otherFee = parseFloat(p.other_fee) || 0;
        const otherFeeDescription = String(p.other_fee_description || '').trim();
        const showOtherFee = Boolean(
            p.show_other_fee_in_receipt === true ||
            p.show_other_fee_in_receipt === '1' ||
            p.show_other_fee_in_receipt === 1 ||
            p.show_other_fee_in_receipt === 'on'
        );

        const isPriceAgreed = !(
            p.is_price_agreed === false ||
            p.is_price_agreed === '0' ||
            p.is_price_agreed === 0
        );

        const paymentKey = String(p.payment_key || p.payment_method || 'prepaid').trim() || 'prepaid';
        const paymentLabel = !isPriceAgreed
            ? 'سيتم الاتفاق عليه لاحقاً'
            : (PAYMENT_LABELS[paymentKey] || paymentKey || 'مدفوع مقدماً');

        const grandTotal = otherFee > 0 ? (baseTotal + otherFee) : baseTotal;
        const partialAmount = paymentKey === 'partial_payment'
            ? (parseFloat(p.partial_amount) || 0)
            : (paymentKey === 'prepaid' ? baseTotal : 0);

        let remainingNum = 0;
        if (isPriceAgreed && paymentKey !== 'prepaid') {
            if (paymentKey === 'partial_payment') {
                remainingNum = Math.max(0, baseTotal - partialAmount) + otherFee;
            } else {
                remainingNum = baseTotal + otherFee;
            }
        }

        const notes = String(p.notes || '').trim() || 'لا توجد ملاحظات إضافية';
        const creatorName = p.creator_name || user.name || 'مسؤول النظام';
        const dateInfo = parseDateInfo(p.created_at || raw.created_at);

        return {
            primaryColor,
            logoUrl,
            companyName,
            companyPhone,
            otherPhones: company.other_phones || '',
            branchAddresses,
            terms,
            bondNumber,
            trackingCode: p.tracking_code || p.code || bondNumber,
            isUnsynced,
            senderName,
            senderPhone,
            senderBranch,
            receiverName,
            receiverPhone,
            receiverBranch,
            receiverOffice,
            packageType,
            parcelsQuantity,
            weight,
            honeyDetails,
            baseTotal,
            otherFee,
            otherFeeDescription,
            showOtherFee,
            grandTotal,
            partialAmount,
            remainingNum,
            isPriceAgreed,
            paymentKey,
            paymentLabel,
            notes,
            creatorName,
            dateInfo
        };
    }

    /**
     * Render A5 Landscape HTML (210mm x 148mm) matching SenderShipmentReceipt
     */
    function buildA5Html(m, qrSvg, origin) {
        const pColor = escapeHtml(m.primaryColor);
        const branchFirst = m.branchAddresses[0] || null;
        const secondBranch = m.branchAddresses[1] || null;

        // Build shipment details grid (2 columns per row)
        const detailFields = [];
        if (m.packageType && m.packageType !== '---') {
            detailFields.push({ label: 'نوع الطرد:', value: m.packageType });
        }
        if (m.parcelsQuantity) {
            detailFields.push({ label: 'عدد الطرود:', value: m.parcelsQuantity });
        }
        if (m.weight) {
            detailFields.push({ label: 'الوزن/العدد:', value: m.weight });
        }
        if (m.honeyDetails) {
            detailFields.push({ label: 'تفاصيل إضافية:', value: m.honeyDetails });
        }
        if (m.showOtherFee && m.otherFee > 0) {
            const feeTxt = formatMoney(m.otherFee) + ' ر.ي' + (m.otherFeeDescription ? ` (${m.otherFeeDescription})` : '');
            detailFields.push({ label: 'أجور أخرى:', value: feeTxt });
        }

        let detailsGridHtml = '';
        if (detailFields.length > 0) {
            let rowsHtml = '';
            for (let i = 0; i < detailFields.length; i += 2) {
                const f1 = detailFields[i];
                const f2 = detailFields[i + 1];
                rowsHtml += `
                    <tr>
                        <td style="width:50%;">
                            <span style="font-size:8.5pt;color:#475569;font-weight:bold;">${escapeHtml(f1.label)}</span>
                            <span style="font-size:9.5pt;font-weight:800;color:#0f172a;margin-right:3px;">${escapeHtml(f1.value)}</span>
                        </td>
                        <td style="width:50%;">
                            ${f2 ? `
                                <span style="font-size:8.5pt;color:#475569;font-weight:bold;">${escapeHtml(f2.label)}</span>
                                <span style="font-size:9.5pt;font-weight:800;color:#0f172a;margin-right:3px;">${escapeHtml(f2.value)}</span>
                            ` : ''}
                        </td>
                    </tr>
                `;
            }
            detailsGridHtml = `<table class="details-grid-table">${rowsHtml}</table>`;
        }

        // Build finance rows
        let financeRowsHtml = '';
        if (m.otherFee > 0 && m.showOtherFee) {
            financeRowsHtml += `
                <tr>
                    <td style="color:#475569;width:48%;">تكلفة النقل</td>
                    <td style="color:${pColor};text-align:left;font-weight:900;font-size:9pt;" dir="ltr">${formatMoney(m.baseTotal)}</td>
                </tr>
                <tr>
                    <td style="color:#475569;">أجور أخرى ${m.otherFeeDescription ? `<span style="font-size:7pt;color:#64748b;">(${escapeHtml(m.otherFeeDescription)})</span>` : ''}</td>
                    <td style="text-align:left;color:#111827;font-weight:800;font-size:8.5pt;" dir="ltr">${formatMoney(m.otherFee)}</td>
                </tr>
                <tr>
                    <td style="color:#0f172a;font-weight:900;">الإجمالي</td>
                    <td style="color:${pColor};text-align:left;font-weight:900;font-size:9.5pt;" dir="ltr">${formatMoney(m.grandTotal)}</td>
                </tr>
            `;
        } else {
            financeRowsHtml += `
                <tr>
                    <td style="color:#475569;width:48%;">الإجمالي</td>
                    <td style="color:${pColor};text-align:left;font-weight:900;font-size:9.5pt;" dir="ltr">${formatMoney(m.grandTotal)}</td>
                </tr>
            `;
        }

        if (m.paymentKey === 'partial_payment') {
            financeRowsHtml += `
                <tr>
                    <td style="color:#475569;">المسدد</td>
                    <td style="text-align:left;color:#111827;font-weight:800;font-size:8.5pt;" dir="ltr">${formatMoney(m.partialAmount)}</td>
                </tr>
            `;
        }

        financeRowsHtml += `
            <tr>
                <td style="color:${pColor};">المتبقي</td>
                <td style="color:${pColor};text-align:left;font-weight:900;font-size:9.5pt;" dir="ltr">${formatMoney(m.remainingNum)}</td>
            </tr>
        `;

        // Build terms 2-column table
        let termsRowsHtml = '';
        for (let i = 0; i < m.terms.length; i += 2) {
            const t1 = m.terms[i];
            const t2 = m.terms[i + 1];
            termsRowsHtml += `
                <tr>
                    <td>
                        <span style="display:inline-block;font-weight:800;color:${pColor};margin-left:3px;unicode-bidi:isolate;">${i + 1}-</span>
                        <span dir="auto">${escapeHtml(t1)}</span>
                    </td>
                    <td>
                        ${t2 ? `
                            <span style="display:inline-block;font-weight:800;color:${pColor};margin-left:3px;unicode-bidi:isolate;">${i + 2}-</span>
                            <span dir="auto">${escapeHtml(t2)}</span>
                        ` : ''}
                    </td>
                </tr>
            `;
        }

        const offlineBadgeHtml = m.isUnsynced
            ? `<div style="display:inline-block;margin-top:2px;padding:1.5px 8px;border-radius:999px;background:#fffbeb;border:1px solid #fcd34d;color:#b45309;font-size:7pt;font-weight:800;">سند محلي (بانتظار المزامنة)</div>`
            : '';

        return `<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>سند إرسال طرد - ${escapeHtml(m.bondNumber)}</title>
    <link rel="stylesheet" href="${escapeHtml(origin)}/assets/css/offline-fonts.css">
    <style>
        @page {
            size: A5 landscape;
            margin: 0;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            background-color: #f1f5f9;
            direction: rtl;
            text-align: right;
            font-family: 'Tajawal', 'IBM Plex Sans Arabic', system-ui, -apple-system, 'Segoe UI', Tahoma, Arial, sans-serif;
            color: #111827;
            margin: 0;
            padding: 20px 0 80px 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            min-height: 100vh;
        }
        .receipt-container {
            width: 210mm;
            height: 148mm;
            min-width: 210mm;
            max-width: 210mm;
            min-height: 148mm;
            max-height: 148mm;
            margin: 0 auto;
            padding: 4.5mm 6.5mm;
            background: #ffffff;
            border-radius: 8px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1);
            border: 1px solid #e2e8f0;
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }
        .floating-actions-bar {
            position: fixed;
            bottom: 22px;
            left: 22px;
            z-index: 9999;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .btn-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 11px 20px;
            font-size: 13.5px;
            font-weight: 700;
            border-radius: 50px;
            cursor: pointer;
            border: none;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.14);
        }
        .btn-print { background-color: ${pColor}; color: #ffffff; }
        .btn-close { background-color: #ffffff; color: #475569; border: 1px solid #cbd5e1; }
        @media print {
            .no-print, .floating-actions-bar { display: none !important; }
            html, body {
                width: 210mm !important;
                height: 148mm !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
                overflow: hidden !important;
            }
            .receipt-container {
                width: 210mm !important;
                height: 148mm !important;
                margin: 0 !important;
                padding: 4mm 6mm !important;
                border: none !important;
                border-radius: 0 !important;
                box-shadow: none !important;
                page-break-after: avoid !important;
                page-break-inside: avoid !important;
            }
        }
        .watermark {
            width: 55mm;
            height: 30mm;
            object-fit: contain;
            position: absolute;
            left: 50%;
            top: 52%;
            transform: translate(-50%, -50%);
            opacity: 0.04;
            pointer-events: none;
            z-index: 1;
        }
        .content-wrapper {
            position: relative;
            z-index: 2;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .header-table {
            height: 26mm;
            border-bottom: 2px solid ${pColor};
            margin-bottom: 2.2mm;
        }
        .qr-box-container svg {
            width: 100% !important;
            height: 100% !important;
            display: block;
        }
        .split-section {
            display: flex;
            gap: 3.5mm;
            margin-bottom: 2.2mm;
            height: 25mm;
        }
        .split-box {
            width: 50%;
            border: 1px solid #e5e7eb;
            border-radius: 4px;
            overflow: hidden;
            background: #ffffff;
        }
        .box-header {
            background: #f8fafc;
            color: ${pColor};
            font-size: 9pt;
            font-weight: 800;
            padding: 1mm 2.5mm;
            border-bottom: 1px solid #e5e7eb;
        }
        .box-content { padding: 1mm 2mm; }
        .box-row {
            display: flex;
            margin-bottom: 1.5px;
            height: 5.5mm;
            align-items: center;
        }
        .box-label { width: 28%; font-size: 8.5pt; color: #475569; font-weight: bold; }
        .box-value {
            width: 72%;
            font-size: 9.5pt;
            font-weight: 800;
            color: #0f172a;
            overflow: hidden;
            white-space: nowrap;
            text-overflow: ellipsis;
        }
        .details-finance-section {
            display: flex;
            gap: 3.5mm;
            margin-bottom: 1.5mm;
            height: 43mm;
            min-height: 43mm;
            max-height: 43mm;
        }
        .details-box {
            width: 65%;
            border: 1px solid #e5e7eb;
            border-radius: 4px;
            overflow: hidden;
            background: #ffffff;
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        .details-grid-table td {
            padding: 0.8mm 2mm;
            height: 5mm;
            vertical-align: middle;
        }
        .details-notes-container {
            margin-top: auto;
            border-top: 1px dashed #cbd5e1;
            background: #f8fafc;
            padding: 1.2mm 2.5mm;
            min-height: 7.5mm;
            display: flex;
            align-items: flex-start;
            gap: 4px;
        }
        .finance-box {
            width: 35%;
            border: 1.5px solid ${pColor};
            border-radius: 4px;
            overflow: hidden;
            background: #ffffff;
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        .finance-header {
            background: ${pColor};
            color: #ffffff;
            font-size: 8.5pt;
            font-weight: bold;
            text-align: center;
            height: 5mm;
            line-height: 5mm;
        }
        .finance-table { flex-grow: 1; }
        .finance-table td {
            padding: 0.2mm 2mm;
            font-size: 8pt;
            font-weight: bold;
            border-bottom: 1px solid #f1f5f9;
            height: 4.8mm;
            vertical-align: middle;
        }
        .finance-table tr:last-child td { border-bottom: none; }
        .finance-payment-method {
            margin-top: auto;
            background: #ecfdf5;
            border-top: 1px dashed ${pColor};
            height: 5.8mm;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            font-size: 8pt;
            font-weight: bold;
            padding: 0 2mm;
        }
        .terms-section { margin-bottom: 1.2mm; }
        .terms-table {
            font-size: 6.8pt;
            line-height: 1.25;
            color: #334155;
            font-weight: 600;
        }
        .terms-table td {
            width: 50%;
            padding: 0.35mm 1.5mm;
            vertical-align: top;
            text-align: right;
        }
        .footer-bar {
            height: 5.5mm;
            background: ${pColor};
            color: #ffffff;
            border-radius: 4px;
            margin-top: auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 4mm;
            font-size: 8pt;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="floating-actions-bar no-print">
        <button type="button" onclick="window.print()" class="btn-action btn-print">طباعة السند</button>
        <button type="button" onclick="window.close()" class="btn-action btn-close">إغلاق</button>
    </div>

    <div class="receipt-container">
        ${m.logoUrl ? `<img src="${escapeHtml(m.logoUrl)}" class="watermark" alt="" onerror="this.style.display='none'">` : ''}

        <div class="content-wrapper">
            <table class="header-table">
                <tr>
                    <td style="width:39%;vertical-align:top;padding:0 0 4px 4px;">
                        <div style="display:flex;flex-direction:column;justify-content:space-between;height:100%;">
                            <div>
                                <h1 style="color:${pColor};font-size:13pt;font-weight:900;line-height:1.1;margin:0;">${escapeHtml(m.companyName)}</h1>
                                <h2 style="font-size:8.2pt;font-weight:800;color:#0f172a;margin:1px 0 0 0;">لخدمات النقل البري وشحن الطرود والبضائع</h2>
                            </div>
                            ${branchFirst ? `
                                <div style="margin-top:2px;line-height:1.2;">
                                    <span style="background:${pColor};color:#fff;padding:1px 5px;border-radius:3px;font-size:7.8pt;font-weight:800;margin-left:3px;">${escapeHtml(branchFirst.name || 'الفرع الرئيسي')}</span>
                                    ${branchFirst.address ? `<span style="color:#1e293b;font-size:7.8pt;font-weight:700;">${escapeHtml(branchFirst.address)}</span>` : ''}
                                    ${branchFirst.phone ? `<span style="font-size:7.8pt;color:#0f172a;font-weight:800;"> للتواصل: <span dir="ltr">${escapeHtml(branchFirst.phone)}</span></span>` : ''}
                                </div>
                            ` : ''}
                            ${secondBranch ? `
                                <div style="margin-top:2px;line-height:1.2;">
                                    <span style="background:${pColor};color:#fff;padding:1px 5px;border-radius:3px;font-size:7.8pt;font-weight:800;margin-left:3px;">${escapeHtml(secondBranch.name || '')}</span>
                                    ${secondBranch.address ? `<span style="color:#1e293b;font-size:7.8pt;font-weight:700;">${escapeHtml(secondBranch.address)}</span>` : ''}
                                    ${secondBranch.phone ? `<span style="font-size:7.8pt;color:#0f172a;font-weight:800;"> للتواصل: <span dir="ltr">${escapeHtml(secondBranch.phone)}</span></span>` : ''}
                                </div>
                            ` : ''}
                        </div>
                    </td>

                    <td style="width:22%;text-align:center;vertical-align:top;padding:0 4px 4px 4px;">
                        <div style="display:flex;flex-direction:column;align-items:center;justify-content:space-between;height:100%;">
                            ${m.logoUrl ? `<img src="${escapeHtml(m.logoUrl)}" style="max-width:42mm;max-height:16mm;object-fit:contain;margin:0 auto;display:block;" alt="" onerror="this.style.display='none'">` : `<div style="height:10mm;"></div>`}
                            <div style="text-align:center;">
                                <span style="display:inline-block;background:${pColor};color:#ffffff;border-radius:25px;padding:2px 16px;font-size:10.5pt;font-weight:900;white-space:nowrap;">سند إرسال طرد</span>
                                ${offlineBadgeHtml}
                            </div>
                        </div>
                    </td>

                    <td style="width:39%;vertical-align:top;padding:0 0 4px 0;">
                        <div style="display:flex;align-items:stretch;justify-content:flex-end;gap:8px;width:100%;height:100%;">
                            <div style="flex:0 1 auto;min-width:0;text-align:right;display:flex;flex-direction:column;justify-content:space-between;height:100%;">
                                <div style="font-size:11.5pt;font-weight:900;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">فرع الإرسال: ${escapeHtml(m.senderBranch)}</div>
                                <div style="font-size:9pt;font-weight:800;color:#0f172a;">اليوم : <span style="font-weight:900;">${escapeHtml(m.dateInfo.day_name)}</span></div>
                                <div style="font-size:9pt;font-weight:800;color:#0f172a;white-space:nowrap;">التاريخ : <span dir="ltr" style="font-weight:900;">${escapeHtml(m.dateInfo.formatted_date)}</span> م</div>
                                <div style="font-size:8.5pt;font-weight:800;color:#1e293b;">الوقت : <span dir="ltr" style="font-weight:900;">${escapeHtml(m.dateInfo.time_only)}</span> ${escapeHtml(m.dateInfo.period)}</div>
                                <div style="line-height:1;">
                                    <span style="font-size:8.8pt;font-weight:900;color:#1e293b;">رقم السند : </span>
                                    <span dir="ltr" style="color:#000000;font-size:12pt;font-weight:900;font-family:sans-serif;">${escapeHtml(m.bondNumber)}</span>
                                </div>
                            </div>
                            <div class="qr-box-container" style="flex-shrink:0;width:26mm;height:26mm;align-self:center;padding:2px;background:#fff;border:1.5px solid #cbd5e1;border-radius:6px;display:flex;align-items:center;justify-content:center;">
                                ${qrSvg}
                            </div>
                        </div>
                    </td>
                </tr>
            </table>

            <div class="split-section">
                <div class="split-box">
                    <div class="box-header">بيانات المرسل</div>
                    <div class="box-content">
                        <div class="box-row">
                            <div class="box-label">الاسم:</div>
                            <div class="box-value">${escapeHtml(m.senderName)}</div>
                        </div>
                        <div class="box-row">
                            <div class="box-label">الجوال:</div>
                            <div class="box-value" dir="ltr" style="text-align:right;font-family:sans-serif;">${escapeHtml(m.senderPhone)}</div>
                        </div>
                        <div class="box-row">
                            <div class="box-label">فرع الإرسال:</div>
                            <div class="box-value">${escapeHtml(m.senderBranch)}</div>
                        </div>
                    </div>
                </div>

                <div class="split-box">
                    <div class="box-header">بيانات المستلم</div>
                    <div class="box-content">
                        <div class="box-row">
                            <div class="box-label">الاسم:</div>
                            <div class="box-value">${escapeHtml(m.receiverName)}</div>
                        </div>
                        <div class="box-row">
                            <div class="box-label">الجوال:</div>
                            <div class="box-value" dir="ltr" style="text-align:right;font-family:sans-serif;">${escapeHtml(m.receiverPhone)}</div>
                        </div>
                        <div class="box-row">
                            <div class="box-label">الوجهة:</div>
                            <div class="box-value">${escapeHtml(m.receiverBranch)}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="details-finance-section">
                <div class="details-box">
                    <div class="box-header">تفاصيل الشحنة</div>
                    ${detailsGridHtml}
                    <div class="details-notes-container">
                        <span style="font-size:8.5pt;color:#475569;font-weight:bold;white-space:nowrap;">الملاحظات:</span>
                        <div style="font-size:8.5pt;font-weight:600;color:#1e293b;line-height:1.35;word-break:break-word;">${escapeHtml(m.notes)}</div>
                    </div>
                </div>

                <div class="finance-box">
                    <div class="finance-header">تفاصيل المبلغ</div>
                    <table class="finance-table">
                        ${financeRowsHtml}
                    </table>
                    <div class="finance-payment-method">
                        <span style="color:#475569;font-size:8pt;">طريقة الدفع:</span>
                        <span style="color:${!m.isPriceAgreed ? '#d97706' : pColor};font-weight:900;font-size:8.5pt;">${escapeHtml(m.paymentLabel)}</span>
                    </div>
                </div>
            </div>

            <div class="terms-section">
                <table class="terms-table">
                    ${termsRowsHtml}
                </table>
            </div>

            <div class="footer-bar">
                <div>
                    <span style="opacity:0.9;">الموظف:</span>
                    <span>${escapeHtml(m.creatorName)}</span>
                </div>
                <div>
                    ${m.companyPhone ? `<span>أرقام الإدارة العامة: </span><span dir="ltr" style="font-family:sans-serif;font-weight:900;">${escapeHtml(m.companyPhone)}</span>` : `<span>نظام مرسل لإدارة ونقل الطرود</span>`}
                </div>
            </div>
        </div>
    </div>
</body>
</html>`;
    }

    /**
     * Render 80mm Thermal Receipt HTML matching ThermalShipmentReceipt
     */
    function buildThermalHtml(m, qrSvg, origin) {
        const branchesHtml = m.branchAddresses.length > 0
            ? `<div class="branches-list">
                ${m.branchAddresses.slice(0, 3).map((b) => `
                    <div class="branch-item">
                        <span class="branch-tag">${escapeHtml(b.name || '')}</span>
                        <span>${escapeHtml(b.address || '')}</span>
                        ${b.phone ? `<span dir="ltr">(${escapeHtml(b.phone)})</span>` : ''}
                    </div>
                `).join('')}
               </div>`
            : `<div class="sub-branch">${escapeHtml(m.senderBranch)}</div>`;

        return `<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>إيصال حراري - ${escapeHtml(m.bondNumber)}</title>
    <link rel="stylesheet" href="${escapeHtml(origin)}/assets/css/offline-fonts.css">
    <style>
        @page {
            size: 80mm auto;
            margin: 2mm;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            background: #f1f5f9;
            font-family: 'Tajawal', 'IBM Plex Sans Arabic', system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif;
            color: #0f172a;
            direction: rtl;
            padding: 18px 10px 76px;
        }
        .thermal-card {
            width: 76mm;
            max-width: 310px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 14px;
            border: 1px solid #e2e8f0;
            overflow: hidden;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.06);
        }
        .t-header {
            padding: 12px 12px 10px;
            text-align: center;
            border-bottom: 1px dashed #cbd5e1;
        }
        .t-logo {
            width: 44px;
            height: 44px;
            object-fit: contain;
            margin: 0 auto 6px;
            display: block;
        }
        .t-company { font-size: 14px; font-weight: 900; color: #0f172a; }
        .sub-branch { font-size: 11px; color: #64748b; margin-top: 2px; font-weight: 700; }
        .branches-list {
            margin-top: 8px;
            padding-top: 6px;
            border-top: 1px dashed #e2e8f0;
            text-align: right;
        }
        .branch-item { font-size: 9.5px; line-height: 1.4; color: #1e293b; margin-bottom: 3px; }
        .branch-tag {
            background: #0f172a;
            color: #ffffff;
            padding: 1px 5px;
            border-radius: 4px;
            font-weight: 800;
            font-size: 8.5px;
            margin-left: 3px;
        }
        .t-body { padding: 12px; }
        .bond-box {
            background: #1e293b;
            color: #ffffff;
            border-radius: 10px;
            padding: 7px 10px;
            text-align: center;
        }
        .bond-label { font-size: 9.5px; color: #94a3b8; font-weight: 700; }
        .bond-num { font-size: 15px; font-weight: 900; letter-spacing: 0.8px; margin-top: 2px; }
        .offline-pill {
            margin-top: 6px;
            background: #fffbeb;
            border: 1px solid #fcd34d;
            color: #b45309;
            font-size: 10px;
            font-weight: 800;
            text-align: center;
            padding: 3px 8px;
            border-radius: 999px;
        }
        .t-date {
            text-align: center;
            font-size: 10.5px;
            color: #64748b;
            margin-top: 6px;
            font-weight: 700;
        }
        .divider {
            border-top: 1px dashed #cbd5e1;
            margin: 9px 0;
        }
        .sec-title {
            font-size: 10px;
            font-weight: 800;
            color: #64748b;
            margin-bottom: 3px;
        }
        .row-line {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: 8px;
            font-size: 12px;
            margin-bottom: 4px;
        }
        .row-label { color: #64748b; font-weight: 600; }
        .row-val { color: #0f172a; font-weight: 800; }
        .qr-wrap {
            width: 34mm;
            height: 34mm;
            margin: 6px auto 4px;
        }
        .qr-wrap svg { width: 100% !important; height: 100% !important; display: block; }
        .t-footer {
            background: #1e293b;
            color: #cbd5e1;
            text-align: center;
            padding: 7px 8px;
            font-size: 9.5px;
            font-weight: 700;
        }
        .floating-actions {
            position: fixed;
            bottom: 16px;
            left: 16px;
            right: 16px;
            display: flex;
            justify-content: center;
            gap: 8px;
        }
        .f-btn {
            padding: 10px 18px;
            border-radius: 999px;
            border: none;
            font-weight: 800;
            font-size: 13px;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
        }
        .f-btn-print { background: #0f172a; color: #fff; }
        .f-btn-close { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
        @media print {
            body { background: #ffffff !important; padding: 0 !important; }
            .thermal-card {
                width: 100% !important;
                max-width: none !important;
                border: none !important;
                border-radius: 0 !important;
                box-shadow: none !important;
            }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
    <div class="floating-actions no-print">
        <button type="button" class="f-btn f-btn-print" onclick="window.print()">طباعة الإيصال</button>
        <button type="button" class="f-btn f-btn-close" onclick="window.close()">إغلاق</button>
    </div>

    <div class="thermal-card">
        <div class="t-header">
            ${m.logoUrl ? `<img src="${escapeHtml(m.logoUrl)}" class="t-logo" alt="" onerror="this.style.display='none'">` : ''}
            <div class="t-company">${escapeHtml(m.companyName)}</div>
            ${branchesHtml}
        </div>

        <div class="t-body">
            <div class="bond-box">
                <div class="bond-label">رقم السند</div>
                <div class="bond-num" dir="ltr">${escapeHtml(m.bondNumber)}</div>
            </div>
            ${m.isUnsynced ? `<div class="offline-pill">سند محلي (بانتظار المزامنة)</div>` : ''}
            <div class="t-date" dir="ltr">${escapeHtml(m.dateInfo.formatted_date)} - ${escapeHtml(m.dateInfo.time_only)} ${escapeHtml(m.dateInfo.period)}</div>

            <div class="divider"></div>

            <div class="sec-title">المرسل</div>
            <div class="row-line">
                <span class="row-val">${escapeHtml(m.senderName)}</span>
                <span class="row-label" dir="ltr">${escapeHtml(m.senderPhone)}</span>
            </div>
            <div style="font-size:10.5px;color:#64748b;">${escapeHtml(m.senderBranch)}</div>

            <div class="divider"></div>

            <div class="sec-title">المستلم</div>
            <div class="row-line">
                <span class="row-val">${escapeHtml(m.receiverName)}</span>
                <span class="row-label" dir="ltr">${escapeHtml(m.receiverPhone)}</span>
            </div>
            ${m.receiverOffice ? `<div style="font-size:11px;color:#475569;">المكتب: <strong>${escapeHtml(m.receiverOffice)}</strong></div>` : ''}
            <div style="font-size:11px;color:#475569;">الوجهة: <strong>${escapeHtml(m.receiverBranch)}</strong></div>

            <div class="divider"></div>

            <div class="row-line">
                <span class="row-label">نوع الطرد</span>
                <span class="row-val">${escapeHtml(m.packageType)}</span>
            </div>
            ${m.parcelsQuantity ? `
                <div class="row-line">
                    <span class="row-label">عدد الطرود</span>
                    <span class="row-val">${escapeHtml(m.parcelsQuantity)}</span>
                </div>
            ` : ''}
            ${m.weight ? `
                <div class="row-line">
                    <span class="row-label">الوزن</span>
                    <span class="row-val">${escapeHtml(m.weight)}</span>
                </div>
            ` : ''}
            ${m.honeyDetails ? `
                <div class="row-line">
                    <span class="row-label">العسل</span>
                    <span class="row-val" style="color:#b45309;">${escapeHtml(m.honeyDetails)}</span>
                </div>
            ` : ''}

            <div class="divider"></div>

            <div class="row-line">
                <span class="row-label">طريقة الدفع</span>
                <span class="row-val" style="${!m.isPriceAgreed ? 'color:#d97706;' : ''}">${escapeHtml(m.paymentLabel)}</span>
            </div>
            ${m.otherFee > 0 ? `
                <div class="row-line">
                    <span class="row-label">تكلفة النقل</span>
                    <span class="row-val" dir="ltr">${formatMoney(m.baseTotal)} ر.ي</span>
                </div>
                <div class="row-line">
                    <span class="row-label">أجور أخرى ${m.showOtherFee && m.otherFeeDescription ? `(${escapeHtml(m.otherFeeDescription)})` : ''}</span>
                    <span class="row-val" dir="ltr">${formatMoney(m.otherFee)} ر.ي</span>
                </div>
            ` : ''}
            <div class="row-line" style="font-size:13px;">
                <span class="row-label" style="font-weight:800;color:#0f172a;">الإجمالي</span>
                <span class="row-val" style="font-weight:900;" dir="ltr">${formatMoney(m.grandTotal)} ر.ي</span>
            </div>
            ${m.paymentKey === 'partial_payment' ? `
                <div class="row-line">
                    <span class="row-label">المدفوع</span>
                    <span class="row-val" style="color:#059669;" dir="ltr">${formatMoney(m.partialAmount)} ر.ي</span>
                </div>
                <div class="row-line">
                    <span class="row-label">المتبقي</span>
                    <span class="row-val" style="color:#e11d48;" dir="ltr">${formatMoney(m.remainingNum)} ر.ي</span>
                </div>
            ` : ''}

            ${m.notes && m.notes !== 'لا توجد ملاحظات إضافية' ? `
                <div class="divider"></div>
                <div style="font-size:11px;color:#475569;">
                    <strong>ملاحظات:</strong> ${escapeHtml(m.notes)}
                </div>
            ` : ''}

            <div class="divider"></div>

            <div style="text-align:center;">
                <div class="qr-wrap">${qrSvg}</div>
                <div style="font-size:11px;font-weight:900;letter-spacing:1px;" dir="ltr">${escapeHtml(m.bondNumber)}</div>
                <div style="font-size:10px;color:#64748b;margin-top:3px;">الموظف: ${escapeHtml(m.creatorName)}</div>
            </div>
        </div>

        <div class="t-footer">
            تطوير شركة تيار للأنظمة وتقنية المعلومات
        </div>
    </div>
</body>
</html>`;
    }

    /**
     * Print HTML via popup window, with hidden iframe fallback if popups are blocked
     */
    function openAndPrintHtml(htmlContent) {
        let popup = null;
        try {
            popup = window.open('', '_blank', 'width=960,height=700,scrollbars=yes,resizable=yes');
        } catch (_) {
            popup = null;
        }

        if (popup && popup.document) {
            popup.document.open();
            popup.document.write(htmlContent);
            popup.document.close();

            let printed = false;
            const triggerPopupPrint = () => {
                if (printed) return;
                printed = true;
                try {
                    popup.focus();
                    popup.print();
                } catch (_) {}
            };

            popup.addEventListener('load', () => setTimeout(triggerPopupPrint, 180));
            setTimeout(triggerPopupPrint, 550);
            return;
        }

        // Hidden print iframe fallback when browser blocks popups
        let iframe = document.getElementById('mursal-offline-print-iframe');
        if (iframe && iframe.parentNode) {
            iframe.parentNode.removeChild(iframe);
        }

        iframe = document.createElement('iframe');
        iframe.id = 'mursal-offline-print-iframe';
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = '0';
        iframe.style.visibility = 'hidden';
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow && iframe.contentWindow.document;
        if (!doc) return;

        doc.open();
        doc.write(htmlContent);
        doc.close();

        let framePrinted = false;
        const triggerFramePrint = () => {
            if (framePrinted) return;
            framePrinted = true;
            try {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            } catch (_) {}
        };

        iframe.onload = () => setTimeout(triggerFramePrint, 180);
        setTimeout(triggerFramePrint, 500);
    }

    const MursalOfflineReceipt = {
        /**
         * Build receipt HTML string ('a5' | 'thermal')
         */
        async buildHtml(itemOrParcel, format = 'a5') {
            await ensureQrLibraryLoaded();

            let bootstrapMeta = {};
            if (window.MursalOfflineDB && typeof window.MursalOfflineDB.get === 'function') {
                try {
                    bootstrapMeta = (await window.MursalOfflineDB.get('meta', 'bootstrap_meta')) || {};
                } catch (_) {
                    bootstrapMeta = {};
                }
            }

            const model = normalizeReceiptModel(itemOrParcel, bootstrapMeta);
            const normalizedFormat = String(format || 'a5').toLowerCase() === 'thermal' ? 'thermal' : 'a5';
            const qrSvg = generateQrSvg(model.trackingCode || model.bondNumber, normalizedFormat === 'thermal' ? 32 : 26);
            const origin = window.location.origin || '';

            return normalizedFormat === 'thermal'
                ? buildThermalHtml(model, qrSvg, origin)
                : buildA5Html(model, qrSvg, origin);
        },

        /**
         * Open print preview and trigger print for 'a5' or 'thermal'
         */
        async print(itemOrParcel, format = 'a5') {
            if (!itemOrParcel) return;
            const html = await this.buildHtml(itemOrParcel, format);
            openAndPrintHtml(html);
        }
    };

    window.MursalOfflineReceipt = MursalOfflineReceipt;
})(window, document);
