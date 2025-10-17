<x-filament-panels::page
    x-data="{
        showModal: false,
        showFilters: false,
        showHelp: false,
        deals: [],
        currentIndex: 0,
        modalStage: '',
        sortColumn: null,
        sortDirection: 'asc',
        get currentDeal() {
            return this.deals[this.currentIndex] || null;
        },
        nextDeal() {
            if (this.currentIndex < this.deals.length - 1) {
                this.currentIndex++;
                this.$nextTick(() => this.scrollToActiveDeal());
            }
        },
        prevDeal() {
            if (this.currentIndex > 0) {
                this.currentIndex--;
                this.$nextTick(() => this.scrollToActiveDeal());
            }
        },
        scrollToActiveDeal() {
            const el = this.$refs.dealsList?.querySelector('.deal-active');
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        },
        handleKeydown(e) {
            if (e.key === 'Escape' || e.key === 'q') {
                if (this.showModal) this.showModal = false;
                else if (this.showFilters) this.showFilters = false;
                else if (this.showHelp) this.showHelp = false;
            }
            if (this.showModal) {
                if (e.key === 'n' || e.key === 'N') {
                    e.preventDefault();
                    this.nextDeal();
                }
                if (e.key === 'l' || e.key === 'L') {
                    e.preventDefault();
                    this.prevDeal();
                }
            }
            if (!this.showModal && !this.showHelp) {
                if (e.key === 'f' || e.key === 'F') {
                    e.preventDefault();
                    this.showFilters = !this.showFilters;
                }
                if (e.key === 'e' || e.key === 'E') {
                    e.preventDefault();
                    $wire.call('getHeaderActions')[0].action();
                }
                if (e.key === '?') {
                    e.preventDefault();
                    this.showHelp = true;
                }
            }
        }
    }"
    @keydown.window="handleKeydown($event)"
>
    {{-- Фильтры (Desktop) --}}
    <div class="mb-4 hidden lg:block">
        <x-filament::card>
            <div class="grid grid-cols-3 gap-4">
                <div>
                    {{ $this->getFormSchema()[0] ?? '' }}
                </div>
                <div>
                    {{ $this->getFormSchema()[1] ?? '' }}
                </div>
                <div>
                    {{ $this->getFormSchema()[2] ?? '' }}
                </div>
            </div>
        </x-filament::card>
    </div>

    {{-- Кнопка фильтров (Mobile) --}}
    <div class="mb-4 lg:hidden">
        <button @click="showFilters = true" class="fi-btn fi-btn-size-md fi-color-gray w-full">
            <span class="fi-btn-label">Фильтры</span>
            <svg class="fi-btn-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/></svg>
        </button>
    </div>

    {{-- Drawer фильтров (Mobile) --}}
    <div x-show="showFilters" 
         x-cloak
         @click.self="showFilters = false"
         class="fixed inset-0 z-40 lg:hidden">
        <div class="fixed inset-0 bg-black/50"></div>
        <div class="fixed inset-y-0 right-0 w-80 bg-white dark:bg-gray-900 shadow-xl overflow-y-auto"
             x-transition:enter="transform transition ease-out duration-300"
             x-transition:enter-start="translate-x-full"
             x-transition:enter-end="translate-x-0"
             x-transition:leave="transform transition ease-in duration-200"
             x-transition:leave-start="translate-x-0"
             x-transition:leave-end="translate-x-full">
            <div class="p-6 space-y-4">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Фильтры</h2>
                    <button @click="showFilters = false" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                {{ $this->getFormSchema()[0] ?? '' }}
                {{ $this->getFormSchema()[1] ?? '' }}
                {{ $this->getFormSchema()[2] ?? '' }}
            </div>
        </div>
    </div>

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
                        <tr class="fi-ta-row odd:bg-white even:bg-gray-50 dark:odd:bg-white/5 dark:even:bg-gray-800 cursor-pointer transition-all duration-150 hover:shadow-md" 
                            @click="$wire.openStage('{{ $row['unified_stage'] }}').then(data => { deals = data.deals; modalStage = data.stage; currentIndex = 0; showModal = true; })">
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
                    @empty
                        <tr>
                            <td colspan="3" class="px-6 py-8 text-center text-base md:text-sm text-gray-600 dark:text-gray-300">Нет данных</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::card>

    {{-- Модалка с деталями сделки --}}
    <div x-show="showModal" 
         x-cloak
         @click.self="showModal = false"
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-50 flex items-end lg:items-center justify-center bg-black/70">
        
        {{-- Desktop/Tablet модалка --}}
        <div @click.stop 
             class="hidden lg:block bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-3xl w-full max-h-[90vh] overflow-hidden"
             x-transition:enter="transform transition ease-out duration-300"
             x-transition:enter-start="scale-95 opacity-0"
             x-transition:enter-end="scale-100 opacity-100"
             x-transition:leave="transform transition ease-in duration-200"
             x-transition:leave-start="scale-100 opacity-100"
             x-transition:leave-end="scale-95 opacity-0">
            
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-white/10">
                <h2 class="text-xl font-semibold text-gray-900 dark:text-white" x-text="modalStage || 'Сделки'"></h2>
                <button @click="showModal = false" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200" aria-label="Закрыть">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="grid grid-cols-3 gap-6 p-6 max-h-[calc(90vh-140px)] overflow-y-auto" x-ref="dealsList">
                {{-- Список сделок слева --}}
                <div class="col-span-1 space-y-2 border-r border-gray-200 dark:border-white/10 pr-4">
                    <template x-for="(deal, idx) in deals" :key="deal.id">
                        <div @click="currentIndex = idx" 
                             :class="currentIndex === idx ? 'deal-active bg-blue-50 dark:bg-blue-900/20 border-blue-500' : 'bg-gray-50 dark:bg-gray-700/50 border-gray-200 dark:border-white/10'"
                             class="p-3 rounded-lg border-2 cursor-pointer transition-all hover:shadow-md">
                            <div class="font-medium text-sm text-gray-900 dark:text-white">
                                #<span x-text="deal.id"></span> — <span x-text="deal.title"></span>
                            </div>
                            <div class="text-xs text-gray-600 dark:text-gray-300 mt-1">
                                <span x-text="deal.created"></span>
                            </div>
                        </div>
                    </template>
                    <div x-show="deals.length === 0" class="text-sm text-gray-600 dark:text-gray-300">Нет сделок</div>
                </div>

                {{-- Детали текущей сделки справа --}}
                <div class="col-span-2" x-show="currentDeal">
                    <div class="space-y-4">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900 dark:text-white">
                                #<span x-text="currentDeal?.id"></span> — <span x-text="currentDeal?.title"></span>
                            </h3>
                        </div>

                        <div class="grid grid-cols-2 gap-4 text-sm">
                            <div>
                                <span class="font-semibold text-gray-700 dark:text-gray-300">Создано:</span>
                                <span class="text-gray-900 dark:text-white" x-text="currentDeal?.created"></span>
                            </div>
                            <div>
                                <span class="font-semibold text-gray-700 dark:text-gray-300">Ответственный:</span>
                                <span class="text-gray-900 dark:text-white" x-text="currentDeal?.assigned"></span>
                            </div>
                            <div>
                                <span class="font-semibold text-gray-700 dark:text-gray-300">Телефон:</span>
                                <span class="text-gray-900 dark:text-white" x-text="currentDeal?.phone || 'Не указан'"></span>
                            </div>
                            <div>
                                <span class="font-semibold text-gray-700 dark:text-gray-300">Email:</span>
                                <span class="text-gray-900 dark:text-white" x-text="currentDeal?.email || 'Не указан'"></span>
                            </div>
                            <div class="col-span-2">
                                <span class="font-semibold text-gray-700 dark:text-gray-300">Источник:</span>
                                <span class="text-gray-900 dark:text-white" x-text="currentDeal?.source"></span>
                            </div>
                        </div>

                        <div>
                            <a :href="currentDeal?.bitrix_url" target="_blank" class="fi-btn fi-btn-size-sm fi-color-primary inline-flex items-center gap-2">
                                <span>Открыть в Bitrix</span>
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                            </a>
                        </div>

                        {{-- Timeline переходов --}}
                        <div class="mt-6">
                            <h4 class="font-semibold text-gray-900 dark:text-white mb-3">История переходов</h4>
                            <div class="relative pl-8 space-y-4">
                                <div class="absolute left-3 top-0 bottom-0 w-0.5 bg-gray-300 dark:bg-gray-600"></div>
                                <template x-for="(event, idx) in (currentDeal?.timeline || [])" :key="idx">
                                    <div class="relative">
                                        <div :class="{
                                            'bg-green-500': event.color === 'success',
                                            'bg-red-500': event.color === 'danger',
                                            'bg-yellow-500': event.color === 'warning',
                                            'bg-blue-500': event.color === 'info'
                                        }" class="absolute -left-5 w-3 h-3 rounded-full border-2 border-white dark:border-gray-800"></div>
                                        <div class="text-sm">
                                            <div class="font-medium text-gray-900 dark:text-white" x-text="event.label"></div>
                                            <div class="text-xs text-gray-600 dark:text-gray-400" x-text="event.changed_at"></div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Навигация --}}
            <div class="flex items-center justify-between px-6 py-4 border-t border-gray-200 dark:border-white/10 bg-gray-50 dark:bg-gray-900">
                <button @click="prevDeal()" :disabled="currentIndex === 0" 
                        class="fi-btn fi-btn-size-md fi-color-gray disabled:opacity-50">
                    ← Prev (L)
                </button>
                <span class="text-sm text-gray-600 dark:text-gray-300">
                    Сделка <span x-text="currentIndex + 1"></span> из <span x-text="deals.length"></span>
                </span>
                <button @click="nextDeal()" :disabled="currentIndex >= deals.length - 1" 
                        class="fi-btn fi-btn-size-md fi-color-gray disabled:opacity-50">
                    Next (N) →
                </button>
            </div>
        </div>

        {{-- Mobile sheet-style модалка --}}
        <div @click.stop 
             class="lg:hidden bg-white dark:bg-gray-800 rounded-t-2xl shadow-xl w-full max-h-[95vh] overflow-hidden"
             x-transition:enter="transform transition ease-out duration-300"
             x-transition:enter-start="translate-y-full"
             x-transition:enter-end="translate-y-0"
             x-transition:leave="transform transition ease-in duration-200"
             x-transition:leave-start="translate-y-0"
             x-transition:leave-end="translate-y-full">
            
            <div class="flex items-center justify-between px-4 py-3 border-b border-gray-200 dark:border-white/10">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white" x-text="modalStage || 'Сделки'"></h2>
                <button @click="showModal = false" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div class="p-4 max-h-[calc(95vh-120px)] overflow-y-auto" x-show="currentDeal">
                <div class="space-y-4">
                    <div>
                        <h3 class="text-base font-bold text-gray-900 dark:text-white">
                            #<span x-text="currentDeal?.id"></span> — <span x-text="currentDeal?.title"></span>
                        </h3>
                    </div>

                    <div class="space-y-2 text-sm">
                        <div><strong>Создано:</strong> <span x-text="currentDeal?.created"></span></div>
                        <div><strong>Ответственный:</strong> <span x-text="currentDeal?.assigned"></span></div>
                        <div><strong>Телефон:</strong> <span x-text="currentDeal?.phone || 'Не указан'"></span></div>
                        <div><strong>Email:</strong> <span x-text="currentDeal?.email || 'Не указан'"></span></div>
                        <div><strong>Источник:</strong> <span x-text="currentDeal?.source"></span></div>
                    </div>

                    <div>
                        <a :href="currentDeal?.bitrix_url" target="_blank" class="fi-btn fi-btn-size-sm fi-color-primary w-full">
                            Открыть в Bitrix
                        </a>
                    </div>

                    <div class="mt-4">
                        <h4 class="font-semibold text-gray-900 dark:text-white mb-2">История</h4>
                        <div class="space-y-2">
                            <template x-for="(event, idx) in (currentDeal?.timeline || [])" :key="idx">
                                <div :class="{
                                    'bg-green-50 border-green-500': event.color === 'success',
                                    'bg-red-50 border-red-500': event.color === 'danger',
                                    'bg-yellow-50 border-yellow-500': event.color === 'warning',
                                    'bg-blue-50 border-blue-500': event.color === 'info'
                                }" class="p-2 rounded border-l-4 text-sm">
                                    <div class="font-medium text-gray-900 dark:text-white" x-text="event.label"></div>
                                    <div class="text-xs text-gray-600 dark:text-gray-400" x-text="event.changed_at"></div>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-between px-4 py-3 border-t border-gray-200 dark:border-white/10">
                <button @click="prevDeal()" :disabled="currentIndex === 0" class="fi-btn fi-btn-size-sm fi-color-gray disabled:opacity-50">← Prev</button>
                <span class="text-sm text-gray-600 dark:text-gray-300"><span x-text="currentIndex + 1"></span>/<span x-text="deals.length"></span></span>
                <button @click="nextDeal()" :disabled="currentIndex >= deals.length - 1" class="fi-btn fi-btn-size-sm fi-color-gray disabled:opacity-50">Next →</button>
            </div>
        </div>
    </div>

    {{-- Модалка с подсказками по горячим клавишам --}}
    <div x-show="showHelp" 
         x-cloak
         @click.self="showHelp = false"
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/70">
        <div @click.stop class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-md w-full p-6">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-xl font-semibold text-gray-900 dark:text-white">Горячие клавиши</h2>
                <button @click="showHelp = false" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="space-y-2 text-sm">
                <div class="flex justify-between"><kbd class="px-2 py-1 bg-gray-200 dark:bg-gray-700 rounded">F</kbd> <span>Открыть/закрыть фильтры</span></div>
                <div class="flex justify-between"><kbd class="px-2 py-1 bg-gray-200 dark:bg-gray-700 rounded">E</kbd> <span>Экспорт в Excel</span></div>
                <div class="flex justify-between"><kbd class="px-2 py-1 bg-gray-200 dark:bg-gray-700 rounded">N</kbd> <span>Следующая сделка (в модалке)</span></div>
                <div class="flex justify-between"><kbd class="px-2 py-1 bg-gray-200 dark:bg-gray-700 rounded">L</kbd> <span>Предыдущая сделка (в модалке)</span></div>
                <div class="flex justify-between"><kbd class="px-2 py-1 bg-gray-200 dark:bg-gray-700 rounded">ESC / Q</kbd> <span>Закрыть модалку</span></div>
                <div class="flex justify-between"><kbd class="px-2 py-1 bg-gray-200 dark:bg-gray-700 rounded">?</kbd> <span>Эта подсказка</span></div>
            </div>
        </div>
    </div>

    {{-- FAB для экспорта на мобильных --}}
    <div class="lg:hidden fixed bottom-6 right-6 z-30">
        <button @click="$wire.call('getHeaderActions')[0].action()" 
                class="w-14 h-14 bg-green-500 hover:bg-green-600 text-white rounded-full shadow-lg flex items-center justify-center">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
        </button>
    </div>
</x-filament-panels::page>
