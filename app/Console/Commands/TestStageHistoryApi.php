<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\Bitrix24Client;

class TestStageHistoryApi extends Command
{
    protected $signature = 'test:stage-history {deal_id : ID сделки для проверки}';
    protected $description = 'Тестируем что возвращает API crm.stagehistory.list';

    public function handle()
    {
        $dealId = $this->argument('deal_id');
        $client = app(Bitrix24Client::class);

        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("ТЕСТ: Что возвращает crm.stagehistory.list для сделки #{$dealId}");
        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->line("");

        try {
            foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    $this->error("Ошибка API: " . json_encode($page['error']));
                    break;
                }

                $result = $page['result'] ?? [];
                
                if (empty($result)) {
                    $this->warn("Нет данных истории стадий");
                    continue;
                }

                $this->info("Найдено записей: " . count($result));
                $this->line("");

                // Показываем первые 3 записи с ПОЛНЫМ содержимым
                foreach (array_slice($result, 0, 3) as $index => $item) {
                    $this->comment("─────────────────────────────────────────────────────────────────────────");
                    $this->comment("Запись #" . ($index + 1));
                    $this->comment("─────────────────────────────────────────────────────────────────────────");
                    
                    // Выводим ВСЕ поля
                    foreach ($item as $key => $value) {
                        if (is_array($value)) {
                            $this->line("{$key}: " . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                        } else {
                            $this->line("{$key}: {$value}");
                        }
                    }
                    $this->line("");
                }

                break; // Берём только первую страницу для теста
            }

            $this->line("═══════════════════════════════════════════════════════════════════════════");
            $this->info("ИЩЕМ ПОЛЕ С АВТОРОМ ИЗМЕНЕНИЯ:");
            $this->line("═══════════════════════════════════════════════════════════════════════════");
            $this->info("Возможные поля:");
            $this->line("- CREATED_BY_ID / MODIFIED_BY_ID - кто создал/изменил");
            $this->line("- USER_ID - кто выполнил действие");
            $this->line("- RESPONSIBLE_ID - ответственный за сделку");
            $this->line("");
            $this->comment("Если такого поля НЕТ - значит API не возвращает автора изменения стадии");

        } catch (\Exception $e) {
            $this->error("Ошибка: " . $e->getMessage());
            return 1;
        }

        return 0;
    }
}

