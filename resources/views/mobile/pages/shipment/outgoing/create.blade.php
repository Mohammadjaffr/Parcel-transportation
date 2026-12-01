@extends('mobile.layouts.app')

@section('title', 'إرسال طرد جديد')

@section('content')
<div x-data="{ 
        paymentMethod: '{{ old('payment_method', 'prepaid') }}',
        priceAgreed: {{ old('is_price_agreed', '1') == '1' ? 'true' : 'false' }},
        togglePriceAgreed() {
            this.priceAgreed = !this.priceAgreed;
        }
    }" class="flex relative flex-col gap-6 px-4 pt-6 min-h-screen pb-19 bg-slate-50/50">

    {{-- <div class="flex gap-4 items-center mb-2">
        <a href="{{ url()->previous() }}"
            class="flex justify-center items-center w-10 h-10 bg-white rounded-full border shadow-sm transition-transform border-slate-100 text-slate-500 active:scale-90">
            <span class="material-symbols-outlined text-[20px]">arrow_forward_ios</span>
        </a>
        <div>
            <h1 class="text-2xl font-black font-headline text-slate-800">إرسال طرد</h1>
            <p class="mt-1 text-xs font-medium text-slate-500">تعبئة بيانات بوليصة الشحن</p>
        </div>
    </div> --}}

    <form action="{{ route('shipment.outgoing.store') }}" method="POST" class="space-y-6"
        x-data="{ isSubmitting: false }"
        @mursal-local-entity-added.window="isSubmitting = false"
        @submit="if(!isSubmitting) { isSubmitting = true; if(!navigator.onLine) { setTimeout(() => { isSubmitting = false; }, 600); } return true; } else { $event.preventDefault(); return false; }">
        @csrf
        {{-- بيانات الفروع --}}
        <div x-data='destinationLogic(@json($destinations), "{{ old('receiver_branch_id') }}", "{{ old('office_id') }}")'
            class="bg-white p-5 rounded-[2rem] border border-slate-100 shadow-xl shadow-slate-900/5 group/card"
            :class="isOpen ? 'relative z-[100]' : 'relative z-20'">

            {{-- الرأس بشكل مبسط --}}
            <div class="flex gap-3 items-center mb-6">
                <div
                    class="flex justify-center items-center w-10 h-10 rounded-xl transition-all shrink-0 bg-slate-50 text-slate-400 group-hover/card:bg-primary group-hover/card:text-white">
                    <span class="material-symbols-outlined text-[22px]"
                        style="font-variation-settings: 'FILL' 1;">local_shipping</span>
                </div>
                <div>
                    <h3 class="text-base font-black text-slate-900 font-headline">وجهة الطرد</h3>
                    <p class="text-[10px] text-slate-500 font-medium">المكتب الحالي والوجهة المستلمة</p>
                </div>
            </div>

            {{-- شبكة الحقول --}}
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">

                {{-- حقل المكتب (يعرض المكتب الحالي فقط - للقراءة فقط) --}}
                <div class="space-y-1.5">
                    <label class="text-[10px] font-black text-slate-400 pr-1">المكتب الحالي <span
                            class="text-red-500">*</span></label>
                    <div class="relative">
                        <input type="text" readonly value="{{ $currentOffice['name'] ?? '🏠 مكتبنا الحالي' }}"
                            class="pr-3 pl-8 w-full h-12 text-xs font-bold rounded-xl border transition-all cursor-not-allowed outline-none select-none text-slate-800 bg-slate-100 border-slate-200/70">
                        <input type="hidden" name="office_id" x-model="selectedOfficeId">
                        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none text-slate-400">
                            <span class="material-symbols-outlined text-[18px]">store</span>
                        </span>
                    </div>
                </div>

                {{-- اختيار الفرع أو الوجهة المستلمة (Searchable Combobox) --}}
                <div class="space-y-1.5 relative z-[101]" @click.outside="onBlurOutside()">
                    <label class="text-[10px] font-black text-slate-400 pr-1">الفرع أو الوجهة المستلمة <span
                            class="text-red-500">*</span></label>
                    
                    <div class="relative">
                        {{-- الحقل المخفي للفرع المُرسل مع الفورم --}}
                        <input type="hidden" name="receiver_branch_id" :value="selectedBranchId">

                        {{-- حقل الإدخال والبحث المرئي --}}
                        <div class="flex relative items-center">
                            <input type="text"
                                x-ref="destinationInput"
                                x-model="searchQuery"
                                @focus="onInputFocus($event)"
                                @input="onInputChange()"
                                @keydown.enter.prevent="if(filteredDestinations.length > 0) { selectDestination(filteredDestinations[0]); }"
                                placeholder="ابحث أو اختر الفرع أو الوجهة..."
                                autocomplete="off"
                                required
                                class="pr-9 pl-14 w-full h-12 text-xs font-bold bg-white rounded-xl border transition-all outline-none text-slate-800 border-slate-200 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 placeholder:text-slate-400 placeholder:font-normal"
                                :class="selectedBranchId ? 'border-emerald-400 bg-emerald-50/20 text-emerald-800 font-black' : ''">

                            {{-- أيقونة الموقع في اليمين --}}
                            <span class="absolute right-3 top-1/2 transition-colors -translate-y-1/2 pointer-events-none"
                                :class="selectedBranchId ? 'text-emerald-600' : 'text-slate-400'">
                                <span class="material-symbols-outlined text-[18px]">location_on</span>
                            </span>

                            {{-- أزرار التحكم في اليسار (مسح وسهم الفتح) --}}
                            <div class="flex absolute left-2.5 top-1/2 gap-1 items-center -translate-y-1/2">
                                {{-- زر المسح السريع --}}
                                <button type="button" 
                                    x-show="searchQuery.length > 0 || selectedBranchId" 
                                    x-cloak
                                    @click="clearSelection(); $refs.destinationInput.focus()"
                                    class="p-1 rounded-full transition-colors text-slate-400 hover:text-rose-500 hover:bg-slate-100">
                                    <span class="material-symbols-outlined text-[16px] block">close</span>
                                </button>

                                {{-- سهم القائمة المنسدلة --}}
                                <button type="button" 
                                    @click="toggleDropdown()"
                                    class="p-1 rounded-lg transition-colors text-slate-400 hover:text-emerald-600">
                                    <span class="material-symbols-outlined text-[18px] transition-transform duration-200 block"
                                        :class="isOpen ? 'rotate-180 text-emerald-600' : ''">expand_more</span>
                                </button>
                            </div>
                        </div>

                        {{-- القائمة المنسدلة للوجهات مع سكرول سلس وترتيب متناسق بدون أي تداخل --}}
                        <div x-show="isOpen" 
                            x-cloak 
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 translate-y-1"
                            x-transition:enter-end="opacity-100 translate-y-0"
                            x-transition:leave="transition ease-in duration-100"
                            x-transition:leave-start="opacity-100 translate-y-0"
                            x-transition:leave-end="opacity-0 translate-y-1"
                            class="absolute top-full left-0 right-0 mt-1.5 bg-white border border-slate-200 rounded-2xl shadow-2xl max-h-56 overflow-y-auto custom-scrollbar z-[120]">
                            
                            {{-- قائمة العناصر المجمعة --}}
                            <template x-for="(items, groupName) in groupedFilteredDestinations" :key="groupName">
                                <div class="border-b border-slate-100 last:border-b-0">
                                    <div class="flex sticky top-0 z-10 justify-between items-center px-3 py-1.5 border-b backdrop-blur-md bg-slate-50/95 border-slate-100">
                                        <div class="flex gap-1.5 items-center">
                                            <span class="w-1.5 h-1.5 bg-emerald-500 rounded-full"></span>
                                            <span class="text-[11px] font-black text-slate-700" x-text="groupName"></span>
                                        </div>
                                        <span class="text-[9px] font-bold text-slate-400 px-1.5 py-0.5 bg-white border border-slate-100 rounded-md shadow-sm" x-text="items.length"></span>
                                    </div>

                                    <div class="p-1 space-y-1">
                                        <template x-for="dest in items" :key="dest.key">
                                            <button type="button"
                                                @click="selectDestination(dest)"
                                                class="flex justify-between items-center px-3 py-2 w-full text-right rounded-xl transition-colors"
                                                :class="dest.key === selectedDestinationKey ? 'bg-emerald-50 text-emerald-800 font-black ring-1 ring-emerald-500/30' : 'text-slate-700 hover:bg-slate-50'">
                                                
                                                <div class="flex gap-2 items-center truncate">
                                                    <div class="flex justify-center items-center w-6 h-6 rounded-md shrink-0"
                                                        :class="{
                                                            'bg-emerald-100 text-emerald-600': dest.type === 'internal',
                                                            'bg-blue-100 text-blue-600': dest.type === 'trusted',
                                                            'bg-amber-100 text-amber-600': dest.type === 'untrusted'
                                                        }">
                                                        <span class="material-symbols-outlined text-[15px]"
                                                            x-text="dest.type === 'internal' ? 'domain' : (dest.type === 'trusted' ? 'verified' : 'swap_horiz')">
                                                        </span>
                                                    </div>
                                                    <span class="text-xs font-bold truncate" x-text="dest.name"></span>
                                                </div>

                                                <span x-show="dest.key === selectedDestinationKey"
                                                    class="material-symbols-outlined text-emerald-600 text-[18px] shrink-0 mr-1.5">
                                                    check_circle
                                                </span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </template>

                            {{-- عند عدم وجود نتائج للبحث --}}
                            <div x-show="!hasResults" class="p-4 text-center">
                                <span class="material-symbols-outlined text-slate-300 text-[26px] mb-1 block">search_off</span>
                                <p class="text-xs font-bold text-slate-500">لا توجد نتائج مطابقة</p>
                                <p class="text-[10px] text-slate-400 mt-0.5" x-text="'ابحث باسم مختلف عن: ' + searchQuery"></p>
                            </div>
                        </div>

                    </div>
                </div>

            </div>
        </div>
        {{-- ================= بيانات العملاء ================= --}}
        <div class="bg-white p-5 rounded-[1.75rem] border border-slate-50 shadow-[0_8px_30px_rgb(0,0,0,0.03)] relative z-10">
            <div class="flex gap-2 items-center mb-5">
                <span
                    class="material-symbols-outlined text-emerald-500 bg-emerald-50 p-1.5 rounded-lg text-[20px]">group</span>
                <h3 class="font-bold text-slate-700 font-headline">بيانات العملاء</h3>
            </div>

            <div class="space-y-6">

                {{-- ================= المرسل ================= --}}
                <div x-data="customerSelect({{ $customers }}, @js(array_values(config('countries', []))), { id: '{{ old('sender_customer_id') }}', name: '{{ old('sender_name') }}', phone: '{{ old('sender_phone') }}' })"
                    class="z-50 p-4 rounded-2xl border bg-slate-50 border-slate-100">
                    <span class=" -top-2.5 right-4 bg-slate-50 px-2 text-[10px] font-black text-slate-500">المرسل <span
                            class="text-red-500">*</span></span>

                    <div class="grid relative grid-cols-1 gap-3 mt-2">
                        <input type="hidden" name="sender_customer_id" x-model="selectedCustomerId">
                        <input type="hidden" name="sender_phone" :value="fullPhoneNumber">

                        <div class="flex overflow-visible relative items-center bg-white rounded-xl ring-1 transition-all group ring-slate-200 focus-within:ring-2 focus-within:ring-primary/50 focus-within:border-primary"
                            :class="selectedCustomerId ? 'bg-primary/5 ring-primary/30' : ''" style="direction: ltr;">

                            <div class="relative h-full" @click.away="openCountryDropdown = false">
                                <button type="button" @click="openCountryDropdown = !openCountryDropdown"
                                    class="flex gap-2 items-center px-3 h-12 rounded-l-xl border-r transition-colors bg-slate-50 border-slate-200 shrink-0 hover:bg-slate-100">
                                    <template x-if="selectedCountry?.svg">
                                        <svg class="w-5 h-auto rounded-[2px] shadow-sm" viewBox="0 0 36 24" fill="none"
                                            x-html="selectedCountry.svg"></svg>
                                    </template>
                                    <span class="text-xs font-bold text-slate-600"
                                        x-text="selectedCountry?.dial_code"></span>
                                </button>

                                <div x-show="openCountryDropdown" x-cloak x-transition
                                    class="absolute top-full left-0 mt-1 w-64 bg-white rounded-xl shadow-xl border border-slate-100 z-[60] overflow-hidden">
                                    <div class="p-2 border-b border-slate-50">
                                        <input type="text" x-model="searchCountryQuery" placeholder="Search country..."
                                            class="px-3 w-full h-8 text-xs rounded-lg outline-none bg-slate-50 focus:ring-1 ring-primary/30"
                                            dir="ltr">
                                    </div>
                                    <div class="overflow-y-auto max-h-48" dir="ltr">
                                        <template x-for="country in filteredCountries" :key="country.code">
                                            <button type="button"
                                                @click="selectedCountry = country; openCountryDropdown = false; searchCustomer()"
                                                class="flex gap-3 items-center px-3 py-2 w-full text-left transition-colors hover:bg-slate-50">
                                                <svg class="w-5 h-auto rounded-[2px]" viewBox="0 0 36 24" fill="none"
                                                    x-html="country.svg"></svg>
                                                <span class="flex-1 text-xs font-bold text-slate-700"
                                                    x-text="country.name"></span>
                                                <span class="text-xs text-slate-400" x-text="country.dial_code"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            {{-- 💡 تم إضافة :maxlength هنا للمرسل --}}
                            <input type="tel" x-model="localPhoneNumber" @input="searchCustomer"
                                @focus="showCustomerDropdown = true" @click.away="showCustomerDropdown = false"
                                placeholder="7XXXXXXXX (اختياري)" inputmode="numeric" autocomplete="off"
                                :maxlength="selectedCountry?.code === 'YE' ? 9 : 15"
                                class="flex-1 px-4 w-full h-12 text-sm text-left bg-transparent border-0 outline-none focus:ring-0 font-headline text-slate-800"
                                :class="selectedCustomerId ? 'font-bold text-primary' : ''">

                            <button type="button" x-show="selectedCustomerId" @click="resetSelection"
                                class="absolute right-3 z-10 p-0.5 bg-white rounded-full text-slate-400 hover:text-red-500">
                                <span class="material-symbols-outlined text-[16px]">close</span>
                            </button>
                        </div>

                        <div x-show="showCustomerDropdown && localPhoneNumber.length > 0 && !selectedCustomerId"
                            x-transition x-cloak
                            class="absolute top-[3.25rem] right-0 w-full bg-white border border-slate-100 rounded-xl shadow-[0_10px_40px_-15px_rgba(0,0,0,0.1)] overflow-hidden max-h-48 overflow-y-auto z-50">
                            <template x-for="customer in filteredCustomers" :key="customer.id">
                                <button type="button" @click="selectCustomer(customer)"
                                    class="flex justify-between items-center px-4 py-3 w-full text-right border-b transition-colors hover:bg-slate-50 border-slate-50">
                                    <div class="flex flex-col gap-0.5">
                                        <span class="text-sm font-bold text-slate-800" x-text="customer.name"></span>
                                        <span class="text-xs text-right text-slate-500 dir-ltr"
                                            x-text="customer.phone"></span>
                                    </div>
                                    <span
                                        class="material-symbols-outlined text-slate-300 text-[18px]">arrow_back_ios</span>
                                </button>
                            </template>
                            <div x-show="filteredCustomers.length === 0" class="px-4 py-3 text-center bg-slate-50/50">
                                <span class="text-xs font-bold text-slate-500">مرسل جديد، سيتم حفظه.</span>
                            </div>
                        </div>

                        <input type="text" name="sender_name" required x-model="nameInput"
                            :readonly="selectedCustomerId !== null" placeholder="اسم المرسل *"
                            class="px-4 w-full h-12 text-sm rounded-xl border transition-colors outline-none"
                            :class="selectedCustomerId ?
                                    'bg-slate-50 border-transparent text-slate-500 cursor-not-allowed' :
                                    'bg-white border-slate-200 focus:border-primary focus:ring-2 focus:ring-primary/10 text-slate-700'">
                    </div>
                </div>

                {{-- ================= المستلم ================= --}}
                <div x-data="customerSelect({{ $customers }}, @js(array_values(config('countries', []))), { id: '{{ old('receiver_customer_id') }}', name: '{{ old('receiver_name') }}', phone: '{{ old('receiver_phone') }}' })"
                    class="z-40 p-4 rounded-2xl border bg-slate-50 border-slate-100">
                    <span class=" -top-2.5 right-4 bg-slate-50 px-2 text-[10px] font-black text-slate-500">المستلم
                        <span class="text-red-500">*</span></span>

                    <div class="grid relative grid-cols-1 gap-3 mt-2">
                        <input type="hidden" name="receiver_customer_id" x-model="selectedCustomerId">
                        <input type="hidden" name="receiver_phone" :value="fullPhoneNumber">

                        <div class="flex overflow-visible relative items-center bg-white rounded-xl ring-1 transition-all group ring-slate-200 focus-within:ring-2 focus-within:ring-emerald-500/50 focus-within:border-emerald-500"
                            :class="selectedCustomerId ? 'bg-emerald-50/30 ring-emerald-400' : ''"
                            style="direction: ltr;">

                            <div class="relative h-full" @click.away="openCountryDropdown = false">
                                <button type="button" @click="openCountryDropdown = !openCountryDropdown"
                                    class="flex gap-2 items-center px-3 h-12 rounded-l-xl border-r transition-colors bg-slate-50 border-slate-200 shrink-0 hover:bg-slate-100">
                                    <template x-if="selectedCountry?.svg">
                                        <svg class="w-5 h-auto rounded-[2px] shadow-sm" viewBox="0 0 36 24" fill="none"
                                            x-html="selectedCountry.svg"></svg>
                                    </template>
                                    <span class="text-xs font-bold text-slate-600"
                                        x-text="selectedCountry?.dial_code"></span>
                                </button>

                                <div x-show="openCountryDropdown" x-cloak x-transition
                                    class="absolute top-full left-0 mt-1 w-64 bg-white rounded-xl shadow-xl border border-slate-100 z-[60] overflow-hidden">
                                    <div class="p-2 border-b border-slate-50">
                                        <input type="text" x-model="searchCountryQuery" placeholder="Search country..."
                                            class="px-3 w-full h-8 text-xs rounded-lg outline-none bg-slate-50 focus:ring-1 ring-primary/30"
                                            dir="ltr">
                                    </div>
                                    <div class="overflow-y-auto max-h-48" dir="ltr">
                                        <template x-for="country in filteredCountries" :key="country.code">
                                            <button type="button"
                                                @click="selectedCountry = country; openCountryDropdown = false; searchCustomer()"
                                                class="flex gap-3 items-center px-3 py-2 w-full text-left transition-colors hover:bg-slate-50">
                                                <svg class="w-5 h-auto rounded-[2px]" viewBox="0 0 36 24" fill="none"
                                                    x-html="country.svg"></svg>
                                                <span class="flex-1 text-xs font-bold text-slate-700"
                                                    x-text="country.name"></span>
                                                <span class="text-xs text-slate-400" x-text="country.dial_code"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            {{-- 💡 تم إضافة :maxlength هنا للمستلم أيضاً --}}
                            <input type="tel" x-model="localPhoneNumber" @input="searchCustomer"
                                @focus="showCustomerDropdown = true" @click.away="showCustomerDropdown = false"
                                placeholder="7XXXXXXXX (اختياري)" inputmode="numeric" autocomplete="off"
                                :maxlength="selectedCountry?.code === 'YE' ? 9 : 15"
                                class="flex-1 px-4 w-full h-12 text-sm text-left bg-transparent border-0 outline-none focus:ring-0 font-headline text-slate-800"
                                :class="selectedCustomerId ? 'font-bold text-emerald-700' : ''">

                            <button type="button" x-show="selectedCustomerId" @click="resetSelection"
                                class="absolute right-3 z-10 p-0.5 bg-white rounded-full text-slate-400 hover:text-red-500">
                                <span class="material-symbols-outlined text-[16px]">close</span>
                            </button>
                        </div>

                        <div x-show="showCustomerDropdown && localPhoneNumber.length > 0 && !selectedCustomerId"
                            x-transition x-cloak
                            class="absolute top-[3.25rem] right-0 w-full bg-white border border-slate-100 rounded-xl shadow-[0_10px_40px_-15px_rgba(0,0,0,0.1)] overflow-hidden max-h-48 overflow-y-auto z-50">
                            <template x-for="customer in filteredCustomers" :key="customer.id">
                                <button type="button" @click="selectCustomer(customer)"
                                    class="flex justify-between items-center px-4 py-3 w-full text-right border-b transition-colors hover:bg-slate-50 border-slate-50">
                                    <div class="flex flex-col gap-0.5">
                                        <span class="text-sm font-bold text-slate-800" x-text="customer.name"></span>
                                        <span class="text-xs text-right text-slate-500 dir-ltr"
                                            x-text="customer.phone"></span>
                                    </div>
                                    <span
                                        class="material-symbols-outlined text-slate-300 text-[18px]">arrow_back_ios</span>
                                </button>
                            </template>
                            <div x-show="filteredCustomers.length === 0" class="px-4 py-3 text-center bg-slate-50/50">
                                <span class="text-xs font-bold text-slate-500">مستلم جديد، سيتم حفظه.</span>
                            </div>
                        </div>

                        <input type="text" name="receiver_name" required x-model="nameInput"
                            :readonly="selectedCustomerId !== null" placeholder="اسم المستلم..."
                            class="px-4 w-full h-12 text-sm rounded-xl border transition-colors outline-none"
                            :class="selectedCustomerId ?
                                    'bg-slate-50 border-transparent text-slate-500 cursor-not-allowed' :
                                    'bg-white border-slate-200 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/10 text-slate-700'">
                    </div>
                </div>

            </div>
        </div>

        {{-- ================= الغلاف الرئيسي (لربط الحسابات بين الطرد والمالية) ================= --}}
        <div class="flex flex-col gap-4" x-data="{
        packageFee: {{ old('package_fee', 0) }},
        packageCommissionRate: {{ old('package_commission_rate', 30) }},
        isCommissionOpen: false,
        commissionOptions: [10, 20, 30],
        honeyFee: {{ old('honey_fee', 0) }},
        honeyCommissionRate: {{ old('honey_commission_rate', 0) }},
        
        // حساب إجمالي المبلغ (الطرد + العسل)
        get totalAmount() {
            return (parseFloat(this.packageFee) || 0) + (parseFloat(this.honeyFee) || 0);
        },
        // حساب مبلغ عمولة الطرد
        get packageCommissionCalc() {
            return (((parseFloat(this.packageFee) || 0) * (parseFloat(this.packageCommissionRate) || 0)) / 100).toFixed(2);
        },
        // حساب مبلغ عمولة العسل
        get honeyCommissionCalc() {
            return (((parseFloat(this.honeyFee) || 0) * (parseFloat(this.honeyCommissionRate) || 0)) / 100).toFixed(2);
        }
    }">

            {{-- ================= قسم محتويات الطرد ================= --}}
            <div class="bg-white p-5 rounded-[1.75rem] border border-slate-50 shadow-[0_8px_30px_rgb(0,0,0,0.03)]">
                <div class="flex gap-2 items-center mb-4">
                    <span
                        class="material-symbols-outlined text-blue-500 bg-blue-50 p-1.5 rounded-lg text-[20px]">inventory_2</span>
                    <h3 class="font-bold text-slate-700 font-headline">محتويات الطرد والتسعير</h3>
                </div>

                <div class="grid grid-cols-2 gap-4">

                    {{-- 1. حقل نوع الشحنة (Combobox) --}}
                    <div class="flex flex-col col-span-1 gap-2" x-data="{
                    isOpen: false,
                    options: ['كرتون', 'كيس','شواله'],
                    packageType: '{{ old('package_type', '') }}'
                }">
                        <label class="text-[11px] font-bold text-slate-500">نوع الطرد <span
                                class="text-rose-500">*</span></label>

                        <div class="relative z-[40]" @click.outside="isOpen = false">
                            <input type="text" name="package_type" x-model="packageType" @focus="isOpen = true"
                                @click="isOpen = true" placeholder="اختر أو اكتب النوع..." autocomplete="off" required
                                class="px-4 w-full h-12 text-sm font-bold rounded-xl border transition-all outline-none border-slate-200 bg-slate-50/50 focus:bg-white focus:border-primary focus:ring-2 focus:ring-primary/20 text-slate-700">

                            <button type="button" @click="isOpen = !isOpen" tabindex="-1"
                                class="flex absolute inset-y-0 left-0 items-center px-3 h-full rounded-l-xl transition-colors text-slate-400 hover:text-primary">
                                <span class="material-symbols-outlined text-[20px] transition-transform duration-300"
                                    :class="isOpen ? 'rotate-180 text-primary' : ''">expand_more</span>
                            </button>

                            <div x-show="isOpen" x-cloak x-transition.opacity.translate.y.-10px
                                class="absolute left-0 right-0 top-full z-[60] mt-1.5 overflow-hidden rounded-xl bg-white border border-slate-100 shadow-[0_10px_40px_-15px_rgba(0,0,0,0.15)] py-1.5">
                                <template x-for="option in options" :key="option">
                                    <button type="button" @click="packageType = option; isOpen = false"
                                        class="flex justify-between items-center px-4 py-2.5 w-full text-xs font-bold text-right transition-colors text-slate-700 hover:bg-slate-50 hover:text-primary">
                                        <span x-text="option"></span>
                                        <span x-show="packageType === option"
                                            class="material-symbols-outlined text-[18px] text-primary">check</span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- حقل عدد الطرود --}}
                    <div class="flex flex-col col-span-1 gap-2">
                        <label class="text-[11px] font-bold text-slate-500">عدد الطرود</label>
                        <div class="relative">
                            <input type="number" name="parcels_quantity" value="{{ old('parcels_quantity', 1) }}"
                                placeholder="1" min="1" dir="ltr"
                                class="px-4 w-full h-12 text-sm font-bold text-left rounded-xl border transition-all outline-none border-slate-200 bg-slate-50/50 focus:bg-white focus:border-primary focus:ring-2 focus:ring-primary/20 text-slate-700">
                        </div>
                    </div>

                    {{-- 2. حقل الوزن --}}
                    {{-- <div class="flex flex-col col-span-2 gap-2">
                        <label class="text-[11px] font-bold text-slate-500">الوزن (كجم)</label>
                        <div class="relative">
                            <input type="number" step="0.1" name="weight" value="{{ old('weight') }}"
                                placeholder="مثال: 2.5" min="0" dir="ltr"
                                class="px-4 pr-10 w-full h-12 text-sm font-bold text-left rounded-xl border transition-all outline-none border-slate-200 bg-slate-50/50 focus:bg-white focus:border-primary focus:ring-2 focus:ring-primary/20 text-slate-700">
                            <div
                                class="flex absolute inset-y-0 right-0 items-center pr-3 pointer-events-none text-slate-400">
                                <span class="material-symbols-outlined text-[18px]">scale</span>
                            </div>
                        </div>
                    </div> --}}

                    {{-- 3. تسعيرة الطرد وعمولته (للموبايل) --}}
                    <div class="flex flex-col col-span-1 gap-2 mt-1">
                        <label class="text-[11px] font-bold text-slate-500">أجرة الطرد (ريال) <span
                                class="text-rose-500">*</span></label>
                        <input type="number" name="package_fee" x-model.number="packageFee" placeholder="0" min="0"
                            dir="ltr" required
                            class="px-4 w-full h-12 text-sm font-black text-left text-blue-600 rounded-xl border border-blue-200 transition-all outline-none bg-blue-50/50 focus:bg-white focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20">
                    </div>

                    <div class="flex flex-col col-span-1 gap-2 mt-1">
                        <label class="text-[11px] font-bold text-slate-500">نسبة العمولة (%)</label>
                        <div class="relative z-[30]" @click.outside="isCommissionOpen = false">
                            <input type="number" name="package_commission_rate" x-model.number="packageCommissionRate"
                                @focus="isCommissionOpen = true" @click="isCommissionOpen = true"
                                placeholder="30" min="0" max="100" dir="ltr"
                                value="{{ old('package_commission_rate', 30) }}"
                                class="pl-10 pr-4 w-full h-12 text-sm font-bold text-left rounded-xl border transition-all outline-none border-slate-200 bg-slate-50/50 focus:bg-white focus:border-primary focus:ring-2 focus:ring-primary/20 text-slate-700">

                            <button type="button" @click="isCommissionOpen = !isCommissionOpen" tabindex="-1"
                                class="flex absolute inset-y-0 left-0 items-center px-3 h-full rounded-l-xl transition-colors text-slate-400 hover:text-primary">
                                <span class="material-symbols-outlined text-[20px] transition-transform duration-300"
                                    :class="isCommissionOpen ? 'rotate-180 text-primary' : ''">expand_more</span>
                            </button>

                            <div x-show="isCommissionOpen" x-cloak x-transition.opacity.translate.y.-10px
                                class="absolute left-0 right-0 top-full z-[60] mt-1.5 overflow-hidden rounded-xl bg-white border border-slate-100 shadow-[0_10px_40px_-15px_rgba(0,0,0,0.15)] py-1.5">
                                <template x-for="option in commissionOptions" :key="option">
                                    <button type="button" @click="packageCommissionRate = option; isCommissionOpen = false"
                                        class="flex justify-between items-center px-4 py-2.5 w-full text-xs font-bold text-right transition-colors text-slate-700 hover:bg-slate-50 hover:text-primary">
                                        <span x-text="option + '%'"></span>
                                        <span x-show="packageCommissionRate == option"
                                            class="material-symbols-outlined text-[18px] text-primary">check</span>
                                    </button>
                                </template>
                            </div>

                            {{-- عرض مباشر للمبلغ المحسوب --}}
                            <div
                                class="absolute -bottom-5 left-1 flex gap-1 items-center text-[9px] font-bold text-emerald-600">
                                <span class="material-symbols-outlined text-[10px]">payments</span>
                                العمولة: <span x-text="packageCommissionCalc"></span>
                            </div>
                        </div>
                    </div>

                    {{-- 4. أجور أخرى --}}
                    <div class="flex flex-col col-span-2 gap-2 mt-2 sm:col-span-1">
                        <label class="text-[11px] font-bold text-slate-500">أجور أخرى (ريال)</label>
                        <input type="number" name="other_fee" value="{{ old('other_fee') }}" placeholder="0" min="0" dir="ltr"
                            class="px-4 w-full h-12 text-sm font-bold text-left rounded-xl border transition-all outline-none border-slate-200 bg-slate-50/50 focus:bg-white focus:border-primary focus:ring-2 focus:ring-primary/20 text-slate-700">
                    </div>

                    <div class="flex flex-col col-span-2 gap-2 mt-2 sm:col-span-1">
                        <label class="text-[11px] font-bold text-slate-500">توضيح الأجور الأخرى</label>
                        <input type="text" name="other_fee_description" value="{{ old('other_fee_description') }}" placeholder="مثال: عتالة، توصيل، تغليف..."
                            class="px-4 w-full h-12 text-sm font-bold rounded-xl border transition-all outline-none border-slate-200 bg-slate-50/50 focus:bg-white focus:border-primary focus:ring-2 focus:ring-primary/20 text-slate-700">
                    </div>

                    {{-- مفتاح إظهار الأجور الأخرى في السند --}}
                    <div class="flex items-center justify-between col-span-2 p-3 mt-1 rounded-2xl border border-slate-100 bg-slate-50/70 dark:bg-boxdark-2 dark:border-boxdark">
                        <div class="flex items-center gap-2.5">
                            <div class="flex items-center justify-center w-8 h-8 rounded-xl bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-400 shrink-0">
                                <span class="material-symbols-outlined text-[18px]">receipt_long</span>
                            </div>
                            <div>
                                <span class="text-xs font-bold text-slate-700 dark:text-slate-200 block">إظهار الأجور الأخرى في السند</span>
                                <p class="text-[10px] text-slate-500 dark:text-slate-400 mt-0.5">عرض الأجور وتوضيحها في جدول تفاصيل المبلغ بالسند</p>
                            </div>
                        </div>
                        <label class="relative inline-flex items-center cursor-pointer shrink-0 mr-2">
                            <input type="hidden" name="show_other_fee_in_receipt" value="0">
                            <input type="checkbox" name="show_other_fee_in_receipt" value="1"
                                class="sr-only peer"
                                {{ old('show_other_fee_in_receipt') == '1' ? 'checked' : '' }}>
                            <div class="w-11 h-6 bg-slate-200 peer-focus:outline-none rounded-full peer dark:bg-slate-700 peer-checked:after:translate-x-full rtl:peer-checked:after:-translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:start-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                        </label>
                    </div>

                </div>

                {{-- ================= منطقة بيانات العسل ================= --}}
                {{-- <div x-data="{ showHoneyFields: {{ (old('no_gallons_honey') > 0 || old('no_honey_jars') > 0 || old('honey_fee') > 0) ? 'true' : 'false' }} }" 
                    class="mt-8">

                    <button type="button" @click="showHoneyFields = !showHoneyFields"
                        class="flex justify-between items-center px-4 w-full h-12 text-sm font-bold transition-all rounded-xl text-amber-600 bg-amber-50 hover:bg-amber-100 active:scale-[0.98]">
                        <div class="flex gap-2 items-center">
                            <span class="text-[20px] material-symbols-outlined">hive</span>
                            <span>بيانات وتسعيرة العسل</span>
                        </div>
                        <span class="transition-transform duration-300 material-symbols-outlined"
                            :class="showHoneyFields ? 'rotate-180' : ''">expand_more</span>
                    </button>

                    <div x-show="showHoneyFields" x-cloak x-collapse>
                        <div
                            class="grid grid-cols-2 gap-4 p-4 mt-2 rounded-xl border bg-amber-50/50 border-amber-100/50">

                            {{-- الكميات --}}
                            {{-- <div> 
                                <label class="block mb-1.5 text-[10px] font-bold text-amber-600">جوالين العسل</label>
                                <input type="number" name="no_gallons_honey" value="{{ old('no_gallons_honey') }}"
                                    placeholder="العدد" min="0"
                                    class="px-3 w-full h-11 text-sm bg-white rounded-lg border border-amber-100 transition-all outline-none focus:border-amber-400">
                            </div>
                            <div>
                                <label class="block mb-1.5 text-[10px] font-bold text-amber-600">قروف العسل</label>
                                <input type="number" name="no_honey_jars" value="{{ old('no_honey_jars') }}"
                                    placeholder="العدد" min="0"
                                    class="px-3 w-full h-11 text-sm bg-white rounded-lg border border-amber-100 transition-all outline-none focus:border-amber-400">
                            </div>

                            {{-- التسعيرة والعمولة --}}
                            {{-- <div class="mt-1"> 
                                <label class="block mb-1.5 text-[10px] font-bold text-amber-600">أجرة العسل
                                    (ريال)</label>
                                <input type="number" name="honey_fee" x-model.number="honeyFee" placeholder="0" min="0"
                                    dir="ltr"
                                    class="px-3 w-full h-11 text-sm font-black text-left text-amber-700 bg-white rounded-lg border border-amber-200 transition-all outline-none focus:border-amber-500 focus:ring-2 focus:ring-amber-500/20">
                            </div>
                            <div class="relative mt-1">
                                <label class="block mb-1.5 text-[10px] font-bold text-amber-600">نسبة العمولة
                                    (%)</label>
                                <input type="number" name="honey_commission_rate" x-model.number="honeyCommissionRate"
                                    placeholder="0" min="0" max="100" dir="ltr"
                                    class="px-3 w-full h-11 text-sm font-bold text-left bg-white rounded-lg border border-amber-100 transition-all outline-none focus:border-amber-400">
                                {{-- عرض مباشر للمبلغ المحسوب --}}
                                {{-- <div 
                                    class="absolute -bottom-5 left-1 flex gap-1 items-center text-[9px] font-bold text-emerald-600">
                                    <span class="material-symbols-outlined text-[10px]">payments</span>
                                    العمولة: <span x-text="honeyCommissionCalc"></span>
                                </div>
                            </div>

                        </div>
                    </div>
                </div> --}}

                <div class="flex flex-col gap-2 mt-8">
                    <label class="text-[11px] font-bold text-slate-400">ملاحظات إضافية</label>
                    <textarea name="notes" rows="2" placeholder="اكتب أي ملاحظات هنا..."
                        class="p-4 w-full text-sm rounded-xl border-none ring-1 outline-none resize-none bg-slate-50 ring-slate-100 focus:ring-2 focus:ring-primary/20 text-slate-700">{{ old('notes') }}</textarea>
                </div>
            </div>


            {{-- ================= قسم المالية والدفع ================= --}}
            <div class="bg-white p-5 rounded-[1.75rem] border border-slate-50 shadow-[0_8px_30px_rgb(0,0,0,0.03)]">
                <div class="flex gap-2 items-center mb-4">
                    <span
                        class="material-symbols-outlined text-rose-500 bg-rose-50 p-1.5 rounded-lg text-[20px]">payments</span>
                    <h3 class="font-bold text-slate-700 font-headline">المالية والدفع</h3>
                </div>

                <div class="space-y-4">
                    <div class="flex flex-col gap-2">
                        <label class="text-[11px] font-bold text-slate-400">طريقة الدفع <span
                                class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="payment_method" x-model="paymentMethod"
                                class="px-4 w-full h-14 text-sm font-bold rounded-2xl border-none ring-1 appearance-none outline-none text-slate-700 bg-slate-50 ring-slate-100 focus:ring-2 focus:ring-primary/20">
                                @hasservice('Payment_Prepaid')
                                <option value="prepaid">مدفوع مقدماً</option>
                                @endhasservice
                                @hasservice('Payment_COD')
                                <option value="cod">الدفع عند الاستلام (على حساب المستلم)</option>
                                @endhasservice
                                @hasservice('Payment_Partial')
                                <option value="partial_payment">دفع جزئي</option>
                                @endhasservice
                                @hasservice('Payment_Credit')
                                <option value="customer_credit">آجل (على حساب المرسل)</option>
                                @endhasservice
                            </select>
                        </div>
                    </div>

                    <div class="flex flex-col gap-2">
                        <label class="text-[11px] font-bold text-slate-400">المبلغ الإجمالي (ريال) <span
                                class="text-red-500">*</span></label>

                        {{-- 💡 حقل مقفل يحسب المجموع تلقائياً ليتناسب مع تصميم الموبايل --}}
                        <input type="number" required name="total_amount" :value="totalAmount" readonly tabindex="-1"
                            placeholder="0.00"
                            class="px-4 w-full h-14 text-lg font-black text-left rounded-2xl border-none ring-1 shadow-inner cursor-not-allowed outline-none bg-slate-100 ring-slate-200 text-primary"
                            dir="ltr">
                        <p class="text-[9px] font-bold text-gray-400">يُحسب تلقائياً (الطرد + العسل)</p>
                    </div>

                    <div x-show="paymentMethod === 'partial_payment'" x-collapse class="flex flex-col gap-2">
                        <label class="text-[11px] font-bold text-rose-500">المبلغ المدفوع حالياً (ريال)</label>
                        <input type="number" name="partial_amount" value="{{ old('partial_amount') }}"
                            placeholder="0.00" min="0" :max="totalAmount"
                            class="px-4 w-full h-14 text-lg font-black text-left text-rose-600 rounded-2xl border-none ring-1 ring-rose-200 outline-none bg-rose-50/50 focus:ring-2 focus:ring-rose-400"
                            dir="ltr">
                    </div>

                    {{-- ================= خيار الاتفاق على السعر ================= --}}
                    <div class="mt-2">
                        <label @click="togglePriceAgreed()"
                            class="flex gap-3 items-center p-3.5 rounded-2xl border-2 transition-all duration-300 cursor-pointer select-none"
                            :class="priceAgreed
                        ? 'bg-emerald-50 border-emerald-400 shadow-sm shadow-emerald-500/10'
                        : 'bg-slate-50 border-slate-200'">

                            <input type="hidden" name="is_price_agreed" :value="priceAgreed ? '1' : '0'">

                            {{-- Toggle Switch --}}
                            <div class="relative w-11 h-6 rounded-full transition-colors duration-300 shrink-0"
                                :class="priceAgreed ? 'bg-emerald-500' : 'bg-slate-300'">
                                <div class="absolute top-0.5 w-5 h-5 bg-white rounded-full shadow-md transition-all duration-300 ease-in-out"
                                    :class="priceAgreed ? 'right-0.5' : 'right-[calc(100%-1.375rem)]'">
                                </div>
                            </div>

                            {{-- Icon --}}
                            <div class="flex justify-center items-center w-9 h-9 rounded-xl transition-all duration-300 shrink-0"
                                :class="priceAgreed ? 'bg-emerald-100 text-emerald-600' : 'bg-slate-200 text-slate-400'">
                                <span class="material-symbols-outlined text-[20px]">
                                    <template x-if="priceAgreed"><span>handshake</span></template>
                                    <template x-if="!priceAgreed"><span>pending</span></template>
                                </span>
                            </div>

                            {{-- Text --}}
                            <div class="flex-1">
                                <p class="text-xs font-bold transition-colors duration-300"
                                    :class="priceAgreed ? 'text-emerald-700' : 'text-slate-700'"
                                    x-text="priceAgreed ? 'تم الاتفاق على السعر' : 'لم يتم الاتفاق على السعر بعد'">
                                    تم الاتفاق على السعر
                                </p>
                            </div>

                            {{-- Check Badge --}}
                            <div class="transition-all duration-300"
                                :class="priceAgreed ? 'opacity-100 scale-100' : 'opacity-0 scale-75'">
                                <div
                                    class="flex justify-center items-center w-7 h-7 text-white bg-emerald-500 rounded-full shadow-sm">
                                    <span class="material-symbols-outlined text-[16px]">check</span>
                                </div>
                            </div>
                        </label>
                    </div>
                </div>
            </div>
        </div>
        {{-- زر الارسال --}}
        <div class="pt-2 pb-4">
            <button type="submit" :disabled="isSubmitting"
                class="flex items-center justify-center gap-2 w-full h-14 rounded-2xl font-bold text-sm shadow-[0_8px_20px_rgba(36,56,156,0.25)] transition-all duration-200"
                :class="isSubmitting ? 'bg-slate-400 text-slate-100 cursor-not-allowed' :
                        'bg-primary text-white hover:bg-primary/90 active:scale-95'">

                {{-- الحالة العادية --}}
                <span x-show="!isSubmitting" class="flex gap-2 items-center">
                    <span class="material-symbols-outlined text-[22px]">send</span>
                    اعتماد وإصدار السند
                </span>

                {{-- حالة التحميل --}}
                <span x-show="isSubmitting" x-cloak class="flex gap-2 items-center">
                    <svg class="w-5 h-5 text-white animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none"
                        viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4">
                        </circle>
                        <path class="opacity-75" fill="currentColor"
                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
                        </path>
                    </svg>
                    جاري الاعتماد...
                </span>
            </button>
        </div>
    </form>
</div>
@endsection
@section('script')
    <script>
        document.addEventListener('alpine:init', () => {

            /* =========================================================
               1. منطق اختيار الوجهة (المكتب -> الفرع مع البحث والفلترة)
            ========================================================= */
            Alpine.data('destinationLogic', (destinationsList, initialBranchId, initialOfficeId) => ({
                destinations: destinationsList || [],
                selectedOfficeId: initialOfficeId ? String(initialOfficeId) : '',
                selectedBranchId: initialBranchId ? String(initialBranchId) : '',
                selectedDestinationKey: '',
                searchQuery: '',
                isOpen: false,
                isSearching: false,

                init() {
                    // إذا تم تمرير فرع مسبقاً (سواء من old أو من البيانات الأولية)
                    if (this.selectedBranchId) {
                        const matched = this.destinations.find(d => {
                            const matchBranch = String(d.branch_id) === String(this.selectedBranchId);
                            if (this.selectedOfficeId) {
                                return matchBranch && String(d.office_id) === String(this.selectedOfficeId);
                            }
                            return matchBranch;
                        });

                        if (matched) {
                            this.selectedDestinationKey = matched.key;
                            this.selectedOfficeId = String(matched.office_id);
                            this.selectedBranchId = String(matched.branch_id);
                            this.searchQuery = matched.name;
                        }
                    }

                    // في حال لم يتم تحديد مكتب بعد، نعين مكتبنا الداخلي كافتراضي
                    if (!this.selectedOfficeId && this.destinations.length > 0) {
                        const internal = this.destinations.find(d => d.type === 'internal');
                        if (internal) {
                            this.selectedOfficeId = String(internal.office_id);
                        }
                    }

                    if (window.MursalOfflineDB && typeof window.MursalOfflineDB.getAll === 'function') {
                        Promise.resolve(window.MursalOfflineDB.getAll('destinations')).then(localDests => {
                            if (Array.isArray(localDests) && localDests.length > 0) {
                                const seenKeys = new Set(this.destinations.map(d => d.key));
                                localDests.forEach(d => {
                                    if (d && d.key && !seenKeys.has(d.key)) {
                                        this.destinations.push(d);
                                        seenKeys.add(d.key);
                                    }
                                });
                            }
                        }).catch(() => {});
                    }

                    this.updateValidity();
                },

                // تسمية الوجهة المحددة حالياً
                get selectedDestinationName() {
                    const found = this.destinations.find(d => d.key === this.selectedDestinationKey);
                    return found ? found.name : '';
                },

                // الوجهات المفلترة بالبحث
                get filteredDestinations() {
                    if (!this.searchQuery || !this.searchQuery.trim() || (!this.isSearching && this.searchQuery === this.selectedDestinationName)) {
                        return this.destinations;
                    }
                    const q = this.searchQuery.trim().toLowerCase();
                    return this.destinations.filter(d => 
                        (d.name && d.name.toLowerCase().includes(q)) ||
                        (d.group && d.group.toLowerCase().includes(q))
                    );
                },

                // تجميع الوجهات المفلترة حسب مجموعاتها
                get groupedFilteredDestinations() {
                    const groups = {};
                    this.filteredDestinations.forEach(dest => {
                        const grp = dest.group || 'أخرى';
                        if (!groups[grp]) {
                            groups[grp] = [];
                        }
                        groups[grp].push(dest);
                    });
                    return groups;
                },

                // هل توجد نتائج للبحث؟
                get hasResults() {
                    return this.filteredDestinations.length > 0;
                },

                updateValidity() {
                    this.$nextTick(() => {
                        if (this.$refs.destinationInput) {
                            // تفريغ رسالة التحقق ليتمكن من الحفظ بدون إجبار
                            this.$refs.destinationInput.setCustomValidity('');
                        }
                    });
                },

                // عند فتح أو إغلاق القائمة عبر السهم
                toggleDropdown() {
                    this.isOpen = !this.isOpen;
                    if (this.isOpen) {
                        this.$nextTick(() => {
                            if (this.$refs.destinationInput) {
                                this.$refs.destinationInput.focus();
                            }
                        });
                    }
                },

                // عند التركيز على الحقل
                onInputFocus(e) {
                    this.isOpen = true;
                    if (e && e.target) {
                        e.target.select();
                    }
                },

                // عند كتابة المستخدم في الحقل
                onInputChange() {
                    this.isSearching = true;
                    this.isOpen = true;
                    if (this.selectedDestinationName && this.searchQuery !== this.selectedDestinationName) {
                        this.selectedDestinationKey = '';
                        this.selectedBranchId = '';
                    }
                    this.updateValidity();
                },

                // اختيار وجهة من القائمة
                selectDestination(dest) {
                    if (dest) {
                        this.selectedDestinationKey = dest.key;
                        this.selectedOfficeId = String(dest.office_id);
                        this.selectedBranchId = String(dest.branch_id);
                        this.searchQuery = dest.name;
                    } else {
                        this.clearSelection();
                    }
                    this.isSearching = false;
                    this.isOpen = false;
                    this.updateValidity();
                },

                // مسح التحديد
                clearSelection() {
                    this.selectedDestinationKey = '';
                    this.selectedBranchId = '';
                    this.searchQuery = '';
                    this.isSearching = false;
                    this.isOpen = true;
                    this.updateValidity();
                },

                // عند النقر خارج القائمة
                onBlurOutside() {
                    this.isOpen = false;
                    this.isSearching = false;
                    if (this.selectedBranchId && this.selectedDestinationName) {
                        this.searchQuery = this.selectedDestinationName;
                    } else {
                        this.searchQuery = '';
                        this.selectedDestinationKey = '';
                        this.selectedBranchId = '';
                    }
                    this.updateValidity();
                }
            }));


            /* =========================================================
               2. منطق إدارة العملاء (مفتاح الدولة + البحث التلقائي)
            ========================================================= */
            Alpine.data('customerSelect', (customersList, countriesList, initialData) => ({
                // البيانات الأساسية
                customers: customersList || [],
                countries: countriesList || [],
                filteredCustomers: [],

                // متغيرات حالة الحقول (State)
                localPhoneNumber: '',
                nameInput: '',
                selectedCustomerId: null,

                // متغيرات حالة القوائم المنسدلة (UI State)
                selectedCountry: null,
                openCountryDropdown: false,
                searchCountryQuery: '',
                showCustomerDropdown: false,

                normalize(text) {
                    if (!text) return '';
                    return String(text)
                        .replace(/[\u064B-\u065F]/g, '')
                        .replace(/[أإآ]/g, 'ا')
                        .replace(/ة/g, 'ه')
                        .replace(/ى/g, 'ي')
                        .toLowerCase()
                        .trim();
                },

                init() {
                    if (initialData && (initialData.phone || initialData.name || initialData.id)) {
                        let phone = initialData.phone || '';
                        if (phone && /^\d/.test(phone)) phone = '+' + phone;

                        this.selectedCountry = this.countries.find(c => phone.startsWith(c.dial_code))
                            || this.countries.find(c => c.code === 'YE')
                            || this.countries[0];

                        if (this.selectedCountry && phone.startsWith(this.selectedCountry.dial_code)) {
                            this.localPhoneNumber = phone.substring(this.selectedCountry.dial_code.length);
                        } else {
                            this.localPhoneNumber = phone;
                        }

                        this.selectedCustomerId = initialData.id
                            ? (isNaN(Number(initialData.id)) ? initialData.id : Number(initialData.id))
                            : null;
                        this.nameInput = initialData.name || '';
                    } else {
                        this.selectedCountry = this.countries.find(c => c.code === 'YE') || this.countries[0];
                    }

                    this.loadOfflineCustomers();
                    window.addEventListener('mursal-local-entity-added', (e) => {
                        const detail = e?.detail || {};
                        if (detail.entity && (detail.store === 'customers' || detail.type === 'customer')) {
                            this.mergeCustomers([detail.entity]);
                        }
                        if (Array.isArray(detail.customers)) {
                            this.mergeCustomers(detail.customers);
                        }
                        this.loadOfflineCustomers();
                    });
                },

                mergeCustomers(extraList) {
                    if (!Array.isArray(extraList) || extraList.length === 0) return;
                    const cleanPhone = (p) => String(p || '').replace(/^\+/, '').trim();
                    const seenIds = new Set(this.customers.map(c => c && c.id != null ? String(c.id) : '').filter(Boolean));
                    const seenPhones = new Set(this.customers.map(c => cleanPhone(c?.phone)).filter(Boolean));

                    extraList.forEach(item => {
                        if (!item || (!item.name && !item.phone)) return;
                        const itemId = item.id != null ? String(item.id) : (item.client_temp_id ? String(item.client_temp_id) : '');
                        const itemPhone = cleanPhone(item.phone);

                        if (itemId && seenIds.has(itemId)) return;
                        if (itemPhone && seenPhones.has(itemPhone)) return;

                        const normalizedCustomer = {
                            ...item,
                            id: item.id ?? item.client_temp_id ?? ('OFF-CUST-' + Date.now() + '-' + Math.random().toString(36).slice(2, 6)),
                            name: item.name || '',
                            phone: item.phone || '',
                        };
                        this.customers.unshift(normalizedCustomer);
                        seenIds.add(String(normalizedCustomer.id));
                        if (itemPhone) seenPhones.add(itemPhone);
                    });
                },

                async loadOfflineCustomers() {
                    try {
                        if (window.MursalOfflineDB && typeof window.MursalOfflineDB.getAll === 'function') {
                            const localCustomers = await Promise.resolve(window.MursalOfflineDB.getAll('customers'));
                            this.mergeCustomers(localCustomers);
                        }
                    } catch (err) {
                        console.warn('Failed to merge offline customers:', err);
                    }
                },

                /* --- خصائص محسوبة (Getters) --- */

                // فلترة قائمة الدول بناءً على البحث
                get filteredCountries() {
                    if (this.searchCountryQuery === '') return this.countries;

                    const query = this.searchCountryQuery.toLowerCase();
                    return this.countries.filter(c =>
                        c.name.toLowerCase().includes(query) ||
                        c.dial_code.includes(query)
                    );
                },

                // تجميع الرقم الفعلي (المفتاح + الرقم المحلي) للإرسال والبحث
                get fullPhoneNumber() {
                    if (!this.localPhoneNumber) return '';

                    // إزالة علامة + من المفتاح للبحث في قاعدة البيانات
                    let dialCode = this.selectedCountry ? this.selectedCountry.dial_code.replace(
                        '+', '') : '';
                    return dialCode + this.localPhoneNumber;
                },

                /* --- دوال العمليات (Actions) --- */

                // البحث عن العميل أثناء الكتابة (بالرقم أو الاسم)
                searchCustomer() {
                    this.selectedCustomerId = null;
                    let rawPhone = (this.localPhoneNumber || '').trim();
                    let rawName = (this.nameInput || '').trim();
                    let rawQuery = rawPhone || rawName;
                    if (rawQuery === '') {
                        this.filteredCustomers = [];
                        this.showCustomerDropdown = false;
                        return;
                    }

                    let cleanLocal = rawPhone.replace(/^0+/, '');
                    let dialCode = this.selectedCountry ? this.selectedCountry.dial_code.replace('+', '') : '';
                    let fullTarget = dialCode + cleanLocal;

                    let normQuery = this.normalize(rawQuery);
                    let searchWords = normQuery.split(/\s+/);

                    this.filteredCustomers = this.customers.filter(c => {
                        if (!c) return false;

                        let nameMatch = false;
                        if (c.name && rawName !== '') {
                            let normalizedName = this.normalize(c.name);
                            nameMatch = searchWords.every(word => normalizedName.includes(word));
                        } else if (c.name && !/^\d+$/.test(rawQuery)) {
                            let normalizedName = this.normalize(c.name);
                            nameMatch = searchWords.every(word => normalizedName.includes(word));
                        }

                        let phoneMatch = false;
                        if (c.phone) {
                            let cPhone = String(c.phone).replace(/^\+/, '');
                            phoneMatch = (cleanLocal !== '' && (cPhone.includes(cleanLocal) || cPhone.includes(fullTarget))) ||
                                cPhone.includes(rawQuery);
                        }

                        return nameMatch || phoneMatch;
                    });
                    this.showCustomerDropdown = true;
                },

                // عند اختيار عميل من القائمة المنسدلة
                selectCustomer(customer) {
                    this.selectedCustomerId = customer.id;
                    this.nameInput = customer.name || '';

                    let phone = customer.phone ? String(customer.phone) : '';
                    if (phone) {
                        let phoneWithPlus = phone;
                        if (/^\d/.test(phoneWithPlus)) phoneWithPlus = '+' + phoneWithPlus;

                        let matchedCountry = this.countries
                            .slice()
                            .sort((a, b) => b.dial_code.length - a.dial_code.length)
                            .find(c => phoneWithPlus.startsWith(c.dial_code));

                        if (matchedCountry) {
                            this.selectedCountry = matchedCountry;
                            this.localPhoneNumber = phoneWithPlus.substring(matchedCountry.dial_code.length);
                        } else {
                            let cleanPhone = phone.replace(/^\+/, '');
                            let matchedCountryClean = this.countries
                                .slice()
                                .sort((a, b) => b.dial_code.length - a.dial_code.length)
                                .find(c => cleanPhone.startsWith(c.dial_code.replace('+', '')));

                            if (matchedCountryClean) {
                                this.selectedCountry = matchedCountryClean;
                                this.localPhoneNumber = cleanPhone.substring(matchedCountryClean.dial_code.replace('+', '').length);
                            } else {
                                this.localPhoneNumber = phone;
                            }
                        }
                    } else {
                        this.localPhoneNumber = '';
                    }

                    this.showCustomerDropdown = false;
                },

                // تصفير جميع الحقول للعودة لوضع "عميل جديد"
                resetSelection() {
                    this.selectedCustomerId = null;
                    this.localPhoneNumber = '';
                    this.nameInput = '';
                    this.showCustomerDropdown = false;
                }
            }));

        });
    </script>
@endsection