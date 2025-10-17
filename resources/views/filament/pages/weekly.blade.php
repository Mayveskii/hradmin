<x-filament-panels::page>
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
                        <tr class="fi-ta-row odd:bg-white even:bg-gray-50 dark:odd:bg-white\/5 dark:even:bg-white\/10 cursor-pointer" wire:click="openStage('{{ $row['unified_stage'] }}')">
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

    <x-filament::modal
        icon="heroicon-o-list-bullet"
        :visible="$this->showModal"
        :heading="($this->modalStage ?? 'Сделки')"
        :close-button="true"
        x-on:closed="$wire.closeModal()"
    >
        <div class="space-y-2 max-h-96 overflow-y-auto">
            @forelse ($this->modalDeals as $d)
                <div class="flex items-center justify-between border-b border-gray-200 dark:border-white/10 py-2">
                    <div class="min-w-0">
                        <div class="font-medium truncate">#{{ $d['id'] }} — {{ $d['title'] }}</div>
                        <div class="text-xs text-gray-600 dark:text-gray-300">Создано: {{ $d['created'] }} · Ответственный: {{ $d['assigned'] }}</div>
                    </div>
                </div>
            @empty
                <div class="text-sm text-gray-600 dark:text-gray-300">Нет сделок</div>
            @endforelse
        </div>
    </x-filament::modal>
</x-filament-panels::page>


