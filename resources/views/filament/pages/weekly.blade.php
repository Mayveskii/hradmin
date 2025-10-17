<x-filament-panels::page>
<div x-data="{
        showModal: false,
        showFilters: @entangle('showFilters'),
        showHelp: false,
        showShortcuts: false,
        deals: [],
        stageName: '',
        currentDealIndex: 0,
        activeTab: 'info',
        
        openStage(stageLabel) {
            $wire.openStage(stageLabel).then(data => {
                this.deals = data.deals;
                this.stageName = data.stageName;
                this.currentDealIndex = 0;
                this.showModal = true;
                this.activeTab = 'info';
            });
        },
        
        nextDeal() {
            if (this.currentDealIndex < this.deals.length - 1) {
                this.currentDealIndex++;
            }
        },
        
        prevDeal() {
            if (this.currentDealIndex > 0) {
                this.currentDealIndex--;
            }
        },
        
        get currentDeal() {
            return this.deals[this.currentDealIndex] || {};
        },
        
        copyDealInfo(deal) {
            const info = `ID: ${deal.id}\nНазвание: ${deal.title}\nТелефон: ${deal.phone}\nEmail: ${deal.email}\nОтветственный: ${deal.responsible}\nИсточник: ${deal.source}`;
            navigator.clipboard.writeText(info).then(() => {
                alert('Информация скопирована в буфер обмена!');
            });
        }
    }"
    @keydown.window.escape="showModal = false; showFilters = false; showShortcuts = false"
    @keydown.window.n.prevent="showModal && nextDeal()"
    @keydown.window.l.prevent="showModal && prevDeal()"
    @keydown.window.f.prevent="showFilters = !showFilters"
    @keydown.window.e.prevent="$wire.exportExcel()"
    @keydown.window.shift./.prevent="showShortcuts = !showShortcuts">
    {{-- Фильтры (Desktop) --}}
    <div class="mb-4 hidden lg:block">
        <x-filament::card>
            <div class="grid grid-cols-3 gap-4">
                <div>
                    <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Начало недели</label>
                    <input type="date" 
                           wire:model.live="weekStart"
                           class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white" />
                </div>
                
                <div>
                    <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Воронка</label>
                    <select wire:model.live="categoryId" 
                            class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                        <option value="">Все</option>
                        <option value="0">Общая</option>
                        <option value="1">Категория 1</option>
                        <option value="3">Категория 3</option>
                        <option value="5">Категория 5</option>
                        <option value="7">Категория 7</option>
                    </select>
                </div>
                
                <div>
                    <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Ответственный</label>
                    <select wire:model.live="responsibleId" 
                            class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                        <option value="">Все</option>
                        @foreach($this->getUserOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="mt-4">
                <button wire:click="resetFilters" 
                        class="text-sm text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-200">
                    ↻ Сбросить фильтры
                </button>
            </div>
        </x-filament::card>
    </div>

    {{-- Кнопка фильтров (Mobile) --}}
    <div class="mb-4 lg:hidden">
        <button @click="showFilters = true" class="fi-btn fi-btn-size-md fi-color-gray w-full">
            <span class="fi-btn-label">Фильтры</span>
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
                
                <div>
                    <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Начало недели</label>
                    <input type="date" 
                           wire:model.live="weekStart"
                           class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white" />
                </div>
                
                <div>
                    <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Воронка</label>
                    <select wire:model.live="categoryId" 
                            class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                        <option value="">Все</option>
                        <option value="0">Общая</option>
                        <option value="1">Категория 1</option>
                        <option value="3">Категория 3</option>
                        <option value="5">Категория 5</option>
                        <option value="7">Категория 7</option>
                    </select>
                </div>
                
                <div>
                    <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Ответственный</label>
                    <select wire:model.live="responsibleId" 
                            class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                        <option value="">Все</option>
                        @foreach($this->getUserOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                
                <button wire:click="resetFilters" 
                        class="w-full text-sm text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-200 p-2 border border-gray-300 dark:border-gray-600 rounded-lg">
                    ↻ Сбросить фильтры
                </button>
            </div>
        </div>
    </div>

    {{-- Таблица --}}
    <x-filament::card>
        <div class="overflow-x-auto">
            <table class="fi-ta-table w-full table-auto text-base md:text-sm text-gray-900 dark:text-gray-100 divide-y divide-gray-200 dark:divide-white/10">
                <thead class="fi-ta-header bg-gray-100 dark:bg-gray-900">
                    <tr class="fi-ta-header-row">
                        <th class="fi-ta-header-cell px-6 py-4 text-left font-semibold text-gray-900 dark:text-white">Неделя</th>
                        <th class="fi-ta-header-cell px-6 py-4 text-left font-semibold text-gray-900 dark:text-white">Этап</th>
                        <th class="fi-ta-header-cell px-6 py-4 text-right font-semibold text-gray-900 dark:text-white">Кол-во</th>
                    </tr>
                </thead>
                <tbody class="fi-ta-body divide-y divide-gray-200 dark:divide-white/10">
                    @forelse ($this->getRows() as $row)
                        <tr class="fi-ta-row odd:bg-white even:bg-gray-50 dark:odd:bg-white/5 dark:even:bg-gray-800 cursor-pointer transition-all duration-150 hover:shadow-md" 
                            @click="openStage('{{ $row['unified_stage'] }}')">
                            <td class="fi-ta-cell px-6 py-4 whitespace-nowrap">{{ $row['week_start'] }}</td>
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
                 class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-4xl w-full max-h-[90vh] overflow-hidden"
                 x-transition:enter="transform transition ease-out duration-300"
                 x-transition:enter-start="scale-95 opacity-0"
                 x-transition:enter-end="scale-100 opacity-100">
                
                {{-- Header --}}
                <div class="flex items-center justify-between p-6 border-b dark:border-white/10">
                    <div>
                        <h2 class="text-xl font-bold text-gray-900 dark:text-white" x-text="stageName"></h2>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            Сделка <span x-text="currentDealIndex + 1"></span> из <span x-text="deals.length"></span>
                        </p>
                    </div>
                    <button @click="showModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>
                
                {{-- Tabs --}}
                <div class="flex border-b dark:border-white/10">
                    <button @click="activeTab = 'info'" 
                            :class="activeTab === 'info' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-6 py-3 font-medium text-sm">
                        📋 Информация
                    </button>
                    <button @click="activeTab = 'timeline'" 
                            :class="activeTab === 'timeline' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-6 py-3 font-medium text-sm">
                        ⏱️ Timeline
                    </button>
                    <button @click="activeTab = 'actions'" 
                            :class="activeTab === 'actions' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-6 py-3 font-medium text-sm">
                        ⚡ Действия
                    </button>
                </div>
                
                {{-- Content --}}
                <div class="p-6 overflow-y-auto max-h-[60vh]">
                    {{-- Tab: Информация --}}
                    <div x-show="activeTab === 'info'">
                        <dl class="grid grid-cols-2 gap-4">
                            <div>
                                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">Сделка</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-white" x-text="currentDeal.title"></dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">ID</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-white" x-text="currentDeal.id"></dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">Телефон</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="'tel:' + currentDeal.phone" 
                                       x-text="currentDeal.phone"
                                       class="text-blue-600 hover:underline"></a>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">Email</dt>
                                <dd class="mt-1 text-sm">
                                    <a :href="'mailto:' + currentDeal.email" 
                                       x-text="currentDeal.email"
                                       class="text-blue-600 hover:underline"></a>
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">Источник</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-white" x-text="currentDeal.source"></dd>
                            </div>
                            <div>
                                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">Ответственный</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-white" x-text="currentDeal.responsible"></dd>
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
                                    class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-gray-700 dark:hover:text-white flex items-center justify-center gap-2">
                                🔗 Bitrix24
                            </button>
                            <button @click="copyDealInfo(currentDeal)"
                                    class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-gray-700 dark:hover:text-white flex items-center justify-center gap-2">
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
                            class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-gray-700 dark:hover:text-white">
                        ← Предыдущая (L)
                    </button>
                    <span class="text-sm text-gray-600 dark:text-gray-300">
                        Используйте N / L для навигации
                    </span>
                    <button @click="nextDeal()" 
                            :disabled="currentDealIndex === deals.length - 1"
                            :class="currentDealIndex === deals.length - 1 ? 'opacity-50 cursor-not-allowed' : ''"
                            class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-white rounded-lg hover:bg-gray-100 hover:text-gray-900 dark:hover:bg-gray-700 dark:hover:text-white">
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
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">F</kbd> - Фильтры</li>
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">E</kbd> - Экспорт Excel</li>
            <li><kbd class="px-2 py-1 bg-gray-100 dark:bg-gray-700 rounded">?</kbd> - Эта подсказка</li>
        </ul>
    </div>

    {{-- FAB кнопка экспорта (мобильные) --}}
    <button @click="$wire.exportExcel()"
            class="lg:hidden fixed bottom-4 right-4 w-14 h-14 bg-blue-600 text-white rounded-full shadow-lg flex items-center justify-center z-40 hover:bg-blue-700">
        📥
    </button>

</div>
</x-filament-panels::page>
