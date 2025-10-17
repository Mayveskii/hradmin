<x-filament-panels::page>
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
                        <tr class="fi-ta-row odd:bg-white even:bg-gray-50 dark:odd:bg-white/5 dark:even:bg-gray-800 cursor-pointer transition-all duration-150 hover:shadow-md">
                            <td class="fi-ta-cell px-6 py-4 whitespace-nowrap text-gray-900 dark:text-white">{{ $row['week_start'] }}</td>
                            <td class="fi-ta-cell px-6 py-4 whitespace-nowrap text-gray-900 dark:text-white">{{ $row['stage_label'] }}</td>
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
                                <span class="fi-badge inline-flex items-center rounded-md bg-{{ $color }}-500/20 px-3 py-1 text-{{ $color }}-400 font-semibold">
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
</x-filament-panels::page>
