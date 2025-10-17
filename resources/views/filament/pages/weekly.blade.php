<x-filament-panels::page x-data="{ showModal: false, modalDeals: [], modalStage: '' }">
    <x-filament::card>
        <div class="overflow-x-auto">
            <table class="fi-ta-table w-full table-auto text-base md:text-sm text-gray-900 dark:text-gray-100 divide-y divide-gray-200 dark:divide-white\/10">
                <thead class="fi-ta-header bg-gray-100 dark:bg-gray-800">
                    <tr class="fi-ta-header-row">
                        <th class="fi-ta-header-cell px-6 py-3 text-left font-semibold text-gray-900 dark:text-white">Неделя</th>
                        <th class="fi-ta-header-cell px-6 py-3 text-left font-semibold text-gray-900 dark:text-white">Этап</th>
                        <th class="fi-ta-header-cell px-6 py-3 text-right font-semibold text-gray-900 dark:text-white">Кол-во</th>
                    </tr>
                </thead>
                <tbody class="fi-ta-body divide-y divide-gray-200 dark:divide-white\/10">
                    @forelse ($this->getRows() as $row)
                        <tr class="fi-ta-row odd:bg-white even:bg-gray-50 dark:odd:bg-white\/5 dark:even:bg-white\/10 cursor-pointer" 
                            @click="$wire.openStage('{{ $row['unified_stage'] }}').then(data => { modalDeals = data.deals; modalStage = data.stage; showModal = true; })">
                            <td class="fi-ta-cell px-6 py-3 whitespace-nowrap">{{ $row['week_start'] }}</td>
                            <td class="fi-ta-cell px-6 py-3 whitespace-nowrap">{{ $row['stage_label'] }}</td>
                            <td class="fi-ta-cell px-6 py-3 whitespace-nowrap text-right">
                                <span class="fi-badge inline-flex items-center rounded-md bg-amber-500\/20 px-2.5 py-0.5 text-amber-400 font-semibold">
                                    {{ $row['cnt'] }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-6 py-6 text-center text-base md:text-sm text-gray-600 dark:text-gray-300">Нет данных</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::card>

    <div x-show="showModal" 
         x-cloak
         @click.self="showModal = false"
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/50">
        <div @click.stop class="bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-2xl w-full max-h-[80vh] overflow-hidden">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-white/10">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white" x-text="modalStage || 'Сделки'"></h2>
                <button @click="showModal = false" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="px-6 py-4 space-y-2 max-h-96 overflow-y-auto">
                <template x-for="d in modalDeals" :key="d.id">
                    <div class="flex items-center justify-between border-b border-gray-200 dark:border-white/10 py-2">
                        <div class="min-w-0">
                            <div class="font-medium truncate text-gray-900 dark:text-white">
                                #<span x-text="d.id"></span> — <span x-text="d.title"></span>
                            </div>
                            <div class="text-xs text-gray-600 dark:text-gray-300">
                                Создано: <span x-text="d.created"></span> · Ответственный: <span x-text="d.assigned"></span>
                            </div>
                        </div>
                    </div>
                </template>
                <div x-show="modalDeals.length === 0" class="text-sm text-gray-600 dark:text-gray-300">Нет сделок</div>
            </div>
        </div>
    </div>
</x-filament-panels::page>


