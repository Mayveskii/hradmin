<x-filament-panels::page>
    <div class="space-y-4">
        <div class="flex items-end gap-4">
            {{ $this->form }}
        </div>

        <div class="overflow-x-auto bg-white shadow rounded">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Неделя</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Этап</th>
                        <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Кол-во</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    @foreach ($this->getRows() as $row)
                        <tr>
                            <td class="px-4 py-2 whitespace-nowrap">{{ $row['week_start'] }}</td>
                            <td class="px-4 py-2 whitespace-nowrap">{{ $row['stage_label'] }}</td>
                            <td class="px-4 py-2 whitespace-nowrap text-right">{{ $row['cnt'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>


