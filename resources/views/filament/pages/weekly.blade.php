<x-filament-panels::page>
    <x-filament::card>
        <div class="overflow-x-auto">
            <table class="fi-ta-table w-full table-auto text-sm text-gray-950 dark:text-white divide-y divide-gray-200 dark:divide-white\/10">
                <thead class="fi-ta-header bg-gray-50 dark:bg-white\/5">
                    <tr class="fi-ta-header-row">
                        <th class="fi-ta-header-cell px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Неделя</th>
                        <th class="fi-ta-header-cell px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Этап</th>
                        <th class="fi-ta-header-cell px-4 py-2 text-right font-medium text-gray-600 dark:text-gray-300">Кол-во</th>
                    </tr>
                </thead>
                <tbody class="fi-ta-body divide-y divide-gray-200 dark:divide-white\/10">
                    @forelse ($this->getRows() as $row)
                        <tr class="fi-ta-row hover:bg-gray-50 dark:hover:bg-white\/5 transition">
                            <td class="fi-ta-cell px-4 py-2 whitespace-nowrap">{{ $row['week_start'] }}</td>
                            <td class="fi-ta-cell px-4 py-2 whitespace-nowrap">{{ $row['stage_label'] }}</td>
                            <td class="fi-ta-cell px-4 py-2 whitespace-nowrap text-right">
                                <span class="fi-badge fi-color-primary inline-flex items-center rounded-md bg-primary-600\/10 px-2 py-0.5 text-primary-700 dark:text-primary-400">
                                    {{ $row['cnt'] }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-4 py-6 text-center text-sm text-gray-500 dark:text-gray-400">Нет данных</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::card>
</x-filament-panels::page>


