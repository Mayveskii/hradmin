<x-filament-panels::page>
<div x-data="{
        showModal: false,
        showHelp: false,
        showShortcuts: false,
        deals: [],
        filteredDeals: [],
        searchQuery: '',
        stageName: '',
        currentDealIndex: 0,
        activeTab: 'info',
        
        openStage(stageLabel) {
            $wire.openStage(stageLabel).then(data => {
                this.deals = data.deals;
                this.filteredDeals = data.deals;
                this.stageName = data.stageName;
                this.currentDealIndex = 0;
                this.searchQuery = '';
                this.showModal = true;
                this.activeTab = 'info';
            });
        },
        
        nextDeal() {
            if (this.currentDealIndex < this.filteredDeals.length - 1) {
                this.currentDealIndex++;
            }
        },
        
        prevDeal() {
            if (this.currentDealIndex > 0) {
                this.currentDealIndex--;
            }
        },
        
        get currentDeal() {
            return this.filteredDeals[this.currentDealIndex] || {};
        },
        
        searchDeals() {
            if (!this.searchQuery.trim()) {
                this.filteredDeals = this.deals;
                this.currentDealIndex = 0;
                return;
            }
            
            const query = this.searchQuery.toLowerCase();
            this.filteredDeals = this.deals.filter(deal => 
                deal.title?.toLowerCase().includes(query) ||
                deal.phone?.toLowerCase().includes(query) ||
                deal.email?.toLowerCase().includes(query) ||
                deal.id?.toString().includes(query) ||
                deal.responsible?.toLowerCase().includes(query)
            );
            this.currentDealIndex = 0;
        },
        
        copyDealInfo(deal) {
            const info = `ID: ${deal.id}\nНазвание: ${deal.title}\nТелефон: ${deal.phone}\nEmail: ${deal.email}\nОтветственный: ${deal.responsible}\nИсточник: ${deal.source}\nВакансия: ${deal.vacancy_title}\nЗаказчик: ${deal.customer_name}`;
            navigator.clipboard.writeText(info).then(() => {
                alert('Информация скопирована в буфер обмена!');
            });
        }
    }"
    @keydown.window.escape="showModal = false; showFilters = false; showShortcuts = false; searchQuery = ''"
    @keydown.window.n.prevent="showModal && nextDeal()"
    @keydown.window.l.prevent="showModal && prevDeal()"
    @keydown.window.shift./.prevent="showShortcuts = !showShortcuts"
    @keydown.window.arrowup.prevent="showModal && prevDeal()"
    @keydown.window.arrowdown.prevent="showModal && nextDeal()"
    @keydown.window.enter.prevent="showModal && searchDeals()">

    {{-- Фильтры --}}
    <x-filament::card>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 p-6">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Дата отчёта</label>
                <input type="date" 
                       wire:model.live="reportDate" 
                       class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Ответственный <span class="text-red-500">*</span></label>
                <select wire:model.live="responsibleId" 
                        class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                    <option value="">Выберите сотрудника</option>
                    @foreach($this->getUserOptions() as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Категория</label>
                <select wire:model.live="categoryId" 
                        class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                    @foreach($this->getCategoryOptions() as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Вакансия</label>
                <select wire:model.live="vacancyFilter" 
                        class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                    <option value="">Все вакансии</option>
                    @foreach($this->getAvailableVacancies() as $vacancy)
                        <option value="{{ $vacancy }}">{{ $vacancy }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end">
                <button wire:click="resetFilters" 
                        class="w-full px-4 py-2 bg-gray-500 text-white rounded-lg hover:bg-gray-600 flex items-center justify-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                    </svg>
                    Сбросить
                </button>
            </div>
        </div>
    </x-filament::card>

    {{-- Информация о фильтрации --}}
    @if(isset($this->getRows()['filter_info']) && $this->getRows()['filter_info']['has_filters'])
        <x-filament::card>
            <div class="bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg p-4">
                <div class="flex items-center">
                    <svg class="h-5 w-5 text-blue-600 dark:text-blue-400 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.707A1 1 0 013 7V4z"/>
                    </svg>
                    <div>
                        <div class="text-sm font-medium text-blue-900 dark:text-blue-100">
                            Активные фильтры: {{ $this->getRows()['filter_info']['active_filters'] }}
                        </div>
                        <div class="text-sm text-blue-700 dark:text-blue-300">
                            Найдено записей: <span class="font-semibold">{{ $this->getRows()['filter_info']['total_filtered'] }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </x-filament::card>
    @endif

    {{-- Таблица --}}
    <x-filament::card>
        <div class="overflow-x-auto">
            <table class="fi-ta-table w-full table-auto text-base md:text-sm text-gray-900 dark:text-gray-100 divide-y divide-gray-200 dark:divide-white/10">
                <thead class="fi-ta-header bg-gray-100 dark:bg-gray-900">
                    <tr class="fi-ta-header-row">
                        <th class="fi-ta-header-cell px-6 py-4 text-left font-semibold text-gray-900 dark:text-white">Дата</th>
                        <th class="fi-ta-header-cell px-6 py-4 text-left font-semibold text-gray-900 dark:text-white">Этап</th>
                        <th class="fi-ta-header-cell px-6 py-4 text-right font-semibold text-gray-900 dark:text-white">Кол-во</th>
                    </tr>
                </thead>
                <tbody class="fi-ta-body divide-y divide-gray-200 dark:divide-white/10">
                    @forelse ($this->getRows() as $row)
                        @if(isset($row['unified_stage']))
                        <tr class="fi-ta-row odd:bg-white even:bg-gray-50 dark:odd:bg-white/5 dark:even:bg-gray-800 cursor-pointer transition-all duration-150 hover:shadow-md" 
                            @click="openStage('{{ $row['unified_stage'] }}')">
                            <td class="fi-ta-cell px-6 py-4 whitespace-nowrap">{{ $row['report_date'] }}</td>
                            <td class="fi-ta-cell px-6 py-4 whitespace-nowrap">{{ $row['stage_label'] }}</td>
                            <td class="fi-ta-cell px-6 py-4 whitespace-nowrap text-right">
                                @php
                                    $stageId = $row['unified_stage'];
                                    $stageColors = config('stage_colors', []);
                                    $color = 'amber';
                                    foreach ($stageColors as $colorName => $stages) {
                                        if (in_array($stageId, $stages)) {
                                            $colorMap = ['success' => 'green', 'danger' => 'red', 'warning' => 'yellow', 'info' => 'blue'];
                                            $color = $colorMap[$colorName] ?? 'amber';
                                            break;
                                        }
                                    }
                                @endphp
                                <span class="fi-badge inline-flex items-center rounded-md bg-gradient-to-r from-{{ $color }}-400 to-{{ $color }}-600 px-3 py-1 text-white font-semibold">
                                    {{ $row['cnt'] }}
                                </span>
                            </td>
                        </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="3" class="px-6 py-8 text-center text-base md:text-sm text-gray-600 dark:text-gray-300">
                                @if(isset($this->getRows()['empty_message']))
                                    <div class="text-amber-600 dark:text-amber-400 font-medium">
                                        {{ $this->getRows()['empty_message'] }}
                                    </div>
                                    <div class="text-sm text-gray-500 mt-2">
                                        Попробуйте изменить фильтры или выбрать другую дату
                                    </div>
                                @else
                                    Нет данных
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::card>

    {{-- Модалка с табами --}}
    <div x-show="showModal" 
         x-cloak
         class="fixed inset-0 z-50 overflow-y-auto"
         style="display: none;">
         
        {{-- Backdrop --}}
        <div class="fixed inset-0 bg-black/70" @click="showModal = false"></div>
        
        {{-- Modal content --}}
        <div class="relative min-h-screen flex items-center justify-center p-4">
            <div @click.stop 
                 class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-6xl w-full max-h-[90vh] overflow-hidden"
                 x-transition:enter="transform transition ease-out duration-300"
                 x-transition:enter-start="scale-95 opacity-0"
                 x-transition:enter-end="scale-100 opacity-100">
                
                {{-- Header --}}
                <div class="flex items-center justify-between p-6 border-b dark:border-white/10">
                    <div class="flex-1">
                        <h2 class="text-2xl font-bold text-gray-900 dark:text-white" x-text="stageName"></h2>
                        <p class="text-base text-gray-500 dark:text-gray-400">
                            Сделка <span x-text="currentDealIndex + 1"></span> из <span x-text="deals.length"></span>
                        </p>
                    </div>
                    <button @click="showModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>
                
                {{-- Search Bar --}}
                <div class="px-6 py-4 border-b dark:border-white/10 bg-gray-50 dark:bg-gray-700/50">
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                            </svg>
                        </div>
                        <input type="text" 
                               x-model="searchQuery" 
                               @input="searchDeals()"
                               placeholder="Поиск по имени, телефону, email, ID..."
                               class="block w-full pl-10 pr-3 py-3 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-800 text-gray-900 dark:text-white placeholder-gray-500 dark:placeholder-gray-400 focus:ring-2 focus:ring-blue-500 focus:border-transparent text-base">
                        <div x-show="searchQuery" class="absolute inset-y-0 right-0 pr-3 flex items-center">
                            <button @click="searchQuery = ''; searchDeals()" class="text-gray-400 hover:text-gray-600">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>
                
                {{-- Tabs --}}
                <div class="flex border-b dark:border-white/10">
                    <button @click="activeTab = 'info'" 
                            :class="activeTab === 'info' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-6 py-4 font-medium text-base">
                        📋 Информация
                    </button>
                    <button @click="activeTab = 'timeline'" 
                            :class="activeTab === 'timeline' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-6 py-4 font-medium text-base">
                        ⏱️ Timeline
                    </button>
                    <button @click="activeTab = 'actions'" 
                            :class="activeTab === 'actions' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-6 py-4 font-medium text-base">
                        ⚡ Действия
                    </button>
                </div>
                
                {{-- Content --}}
                <div class="p-8 overflow-y-auto max-h-[60vh]">
                    {{-- Tab: Информация --}}
                    <div x-show="activeTab === 'info'">
                        <dl class="grid grid-cols-2 gap-6">
                            <div class="flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Сделка</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white font-semibold" x-text="currentDeal.title"></dd>
                                </div>
                            </div>
                            <div class="flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 20l4-16m2 16l4-16M6 9h14M4 15h14"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">ID</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white font-mono" x-text="currentDeal.id"></dd>
                                </div>
                            </div>
                            <div class="flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Телефон</dt>
                                    <dd class="mt-1 text-lg">
                                        <a :href="'tel:' + currentDeal.phone" 
                                           x-text="currentDeal.phone"
                                           class="text-blue-600 hover:underline font-medium"></a>
                                    </dd>
                                </div>
                            </div>
                            <div class="flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Email</dt>
                                    <dd class="mt-1 text-lg">
                                        <a :href="'mailto:' + currentDeal.email" 
                                           x-text="currentDeal.email"
                                           class="text-blue-600 hover:underline font-medium"></a>
                                    </dd>
                                </div>
                            </div>
                            <div class="flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Источник</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white" x-text="currentDeal.source"></dd>
                                </div>
                            </div>
                            <div class="flex items-start space-x-3">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Ответственный</dt>
                                    <dd class="mt-1 text-lg">
                                        <a :href="currentDeal.responsible_url" 
                                           target="_blank" 
                                           class="text-blue-600 dark:text-blue-400 hover:text-blue-800 dark:hover:text-blue-300 underline font-semibold"
                                           x-text="currentDeal.responsible"></a>
                                    </dd>
                                </div>
                            </div>
                            
                            <!-- Город -->
                            <div class="flex items-start space-x-3" x-show="currentDeal.city && currentDeal.city !== ''">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Город</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white" x-text="currentDeal.city"></dd>
                                </div>
                            </div>
                            
                            <!-- Вакансия -->
                            <div class="flex items-start space-x-3" x-show="currentDeal.vacancy_title && currentDeal.vacancy_title !== 'Не указано'">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2-2v2m8 0V6a2 2 0 012 2v6a2 2 0 01-2 2H6a2 2 0 01-2-2V8a2 2 0 012-2V6"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Вакансия</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white" x-text="currentDeal.vacancy_title"></dd>
                                </div>
                            </div>
                            
                            <!-- Кандидат -->
                            <div class="flex items-start space-x-3" x-show="currentDeal.candidate_name && currentDeal.candidate_name !== 'Не указано'">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Кандидат</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white">
                                        <span x-text="currentDeal.candidate_name"></span>
                                        <span x-show="currentDeal.candidate_age" class="text-gray-500" x-text="' (' + currentDeal.candidate_age + ' лет)'"></span>
                                    </dd>
                                </div>
                            </div>
                            
                            <!-- Профессия -->
                            <div class="flex items-start space-x-3" x-show="currentDeal.candidate_profession && currentDeal.candidate_profession !== 'Не указано'">
                                <div class="flex-shrink-0">
                                    <svg class="h-5 w-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                                    </svg>
                                </div>
                                <div>
                                    <dt class="text-base font-medium text-gray-500 dark:text-gray-400">Профессия</dt>
                                    <dd class="mt-1 text-lg text-gray-900 dark:text-white" x-text="currentDeal.candidate_profession"></dd>
                                </div>
                            </div>
                        </dl>
                        
                        {{-- Progress Bar --}}
                        <div class="mt-6">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-sm font-medium text-gray-900 dark:text-white">Прогресс по воронке</span>
                                <span class="text-sm text-gray-500 dark:text-gray-400" x-text="(currentDeal.progress || 0) + '%'"></span>
                            </div>
                            <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-2">
                                <div class="bg-blue-600 h-2 rounded-full transition-all duration-500"
                                     :style="'width: ' + (currentDeal.progress || 0) + '%'"></div>
                            </div>
                        </div>
                    </div>
                    
                    {{-- Tab: Timeline --}}
                    <div x-show="activeTab === 'timeline'">
                        <ul class="space-y-4">
                            <template x-for="(event, idx) in (currentDeal.timeline || [])" :key="idx">
                                <li class="flex gap-4">
                                    <div class="flex flex-col items-center">
                                        <div class="w-3 h-3 rounded-full"
                                             :class="{
                                                 'bg-green-500': event.color === 'success',
                                                 'bg-red-500': event.color === 'danger',
                                                 'bg-yellow-500': event.color === 'warning',
                                                 'bg-blue-500': event.color === 'info'
                                             }">
                                        </div>
                                        <div class="w-0.5 h-full bg-gray-300 dark:bg-gray-600 mt-2" 
                                             x-show="idx < (currentDeal.timeline || []).length - 1"></div>
                                    </div>
                                    <div class="flex-1 pb-4">
                                        <p class="text-sm font-medium text-gray-900 dark:text-white" x-text="event.label"></p>
                                        <p class="text-xs text-gray-600 dark:text-gray-400" x-text="event.changed_at"></p>
                                    </div>
                                </li>
                            </template>
                        </ul>
                    </div>
                    
                    {{-- Tab: Действия --}}
                    <div x-show="activeTab === 'actions'">
                        <div class="grid grid-cols-2 gap-4">
                            <button @click="window.location.href = 'tel:' + currentDeal.phone"
                                    class="px-4 py-2 bg-primary-600 text-white rounded-lg hover:bg-primary-700 flex items-center justify-center gap-2">
                                📞 Позвонить
                            </button>
                            <button @click="window.location.href = 'mailto:' + currentDeal.email"
                                    class="px-4 py-2 bg-gray-600 text-white rounded-lg hover:bg-gray-700 flex items-center justify-center gap-2">
                                ✉️ Email
                            </button>
                            <button @click="window.open(currentDeal.bitrix_url, '_blank')"
                                    class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:opacity-80 flex items-center justify-center gap-2">
                                🔗 Bitrix24
                            </button>
                            <button @click="copyDealInfo(currentDeal)"
                                    class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:opacity-80 flex items-center justify-center gap-2">
                                📋 Копировать
                            </button>
                        </div>
                    </div>
                </div>
                
                {{-- Footer: Navigation --}}
                <div class="flex items-center justify-between p-6 border-t dark:border-white/10">
                    <button @click="prevDeal()" 
                            :disabled="currentDealIndex === 0"
                            :class="currentDealIndex === 0 ? 'opacity-50 cursor-not-allowed' : ''"
                            class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:opacity-80">
                        ← Предыдущая (L)
                    </button>
                    <span class="text-sm text-gray-600 dark:text-gray-300">
                        Используйте N / L для навигации
                    </span>
                    <button @click="nextDeal()" 
                            :disabled="currentDealIndex === deals.length - 1"
                            :class="currentDealIndex === deals.length - 1 ? 'opacity-50 cursor-not-allowed' : ''"
                            class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:opacity-80">
                        Следующая (N) →
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- Подсказка по горячим клавишам --}}
    <div x-show="showShortcuts" 
         x-cloak
         x-transition
         class="fixed bottom-4 right-4 bg-white dark:bg-gray-800 rounded-lg shadow-xl p-4 z-50 max-w-sm">
        <div class="flex items-center justify-between mb-2">
            <h3 class="font-bold text-gray-900 dark:text-white">⌨️ Горячие клавиши</h3>
            <button @click="showShortcuts = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">×</button>
        </div>
        <ul class="text-sm space-y-1 text-gray-700 dark:text-gray-300">
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">N</kbd> - Следующая сделка</li>
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">L</kbd> - Предыдущая сделка</li>
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">ESC</kbd> - Закрыть</li>
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">?</kbd> - Эта подсказка</li>
        </ul>
    </div>


</div>
</x-filament-panels::page>
