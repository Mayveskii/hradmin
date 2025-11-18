<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\Bitrix24Client;
use Carbon\Carbon;

class TestTimelineApi extends Command
{
    protected $signature = 'test:timeline {deal_id : ID сделки} {date : Дата YYYY-MM-DD}';
    protected $description = 'Тестируем что возвращает crm.timeline.list для сделки';

    public function handle()
    {
        $dealId = $this->argument('deal_id');
        $date = $this->argument('date');
        $client = app(Bitrix24Client::class);

        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("ТЕСТ: Timeline (история событий) для сделки #{$dealId} за {$date}");
        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->line("");

        $dayStart = Carbon::parse($date)->startOfDay();
        $dayEnd = Carbon::parse($date)->endOfDay();

        try {
            // Пробуем получить timeline
            $response = $client->get('crm.timeline.list', [
                'filter' => [
                    'ENTITY_ID' => $dealId,
                    'ENTITY_TYPE' => 'deal',
                ],
                'order' => ['CREATED' => 'ASC']
            ]);

            if (isset($response['error'])) {
                $this->error("Ошибка API: " . $response['error_description']);
                
                // Пробуем альтернативный метод - активности
                $this->line("");
                $this->info("Пробуем crm.activity.list...");
                $this->testActivities($client, $dealId, $dayStart, $dayEnd);
                return 0;
            }

            $items = $response['result'] ?? [];
            
            if (empty($items)) {
                $this->warn("Timeline пустой. Пробуем crm.activity.list...");
                $this->testActivities($client, $dealId, $dayStart, $dayEnd);
                return 0;
            }

            $this->info("Найдено событий в timeline: " . count($items));
            $this->line("");

            // Фильтруем события за нужную дату
            $eventsForDate = array_filter($items, function($item) use ($dayStart, $dayEnd) {
                $created = $item['CREATED'] ?? $item['CREATED_TIME'] ?? null;
                if (!$created) return false;
                
                $createdAt = Carbon::parse($created);
                return $createdAt->between($dayStart, $dayEnd);
            });

            if (empty($eventsForDate)) {
                $this->warn("Нет событий за {$date}");
            } else {
                $this->info("События за {$date}: " . count($eventsForDate));
                $this->line("");

                foreach (array_slice($eventsForDate, 0, 5) as $index => $event) {
                    $this->comment("─── Событие #" . ($index + 1) . " ───");
                    foreach ($event as $key => $value) {
                        if (is_array($value)) {
                            $this->line("{$key}: " . json_encode($value, JSON_UNESCAPED_UNICODE));
                        } else {
                            $this->line("{$key}: {$value}");
                        }
                    }
                    $this->line("");
                }
            }

        } catch (\Exception $e) {
            $this->error("Ошибка timeline: " . $e->getMessage());
            $this->info("Пробуем crm.activity.list...");
            $this->testActivities($client, $dealId, $dayStart, $dayEnd);
        }

        return 0;
    }

    private function testActivities($client, $dealId, $dayStart, $dayEnd)
    {
        $this->line("");
        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("АКТИВНОСТИ (звонки, задачи, встречи) за указанную дату");
        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->line("");

        try {
            $response = $client->get('crm.activity.list', [
                'filter' => [
                    'OWNER_TYPE_ID' => 2, // 2 = deal
                    'OWNER_ID' => $dealId,
                ],
                'order' => ['CREATED' => 'ASC']
            ]);

            $items = $response['result'] ?? [];
            
            if (empty($items)) {
                $this->warn("Нет активностей");
                return;
            }

            $this->info("Всего активностей: " . count($items));
            $this->line("");

            // Фильтруем за дату
            $activitiesForDate = array_filter($items, function($item) use ($dayStart, $dayEnd) {
                $created = $item['CREATED'] ?? $item['LAST_UPDATED'] ?? null;
                if (!$created) return false;
                
                $createdAt = Carbon::parse($created);
                return $createdAt->between($dayStart, $dayEnd);
            });

            if (empty($activitiesForDate)) {
                $this->warn("Нет активностей за указанную дату");
                return;
            }

            $this->info("Активностей за дату: " . count($activitiesForDate));
            $this->line("");

            foreach (array_slice($activitiesForDate, 0, 5) as $index => $activity) {
                $this->comment("─── Активность #" . ($index + 1) . " ───");
                
                $type = $activity['TYPE_ID'] ?? 'unknown';
                $subject = $activity['SUBJECT'] ?? '';
                $responsible = $activity['RESPONSIBLE_ID'] ?? '';
                $created = $activity['CREATED'] ?? '';
                
                $this->line("Тип: {$type}");
                $this->line("Описание: {$subject}");
                $this->line("Ответственный ID: {$responsible}");
                $this->line("Создано: {$created}");
                $this->line("");
                
                // Показываем все поля
                foreach ($activity as $key => $value) {
                    if (is_array($value)) {
                        $this->line("  {$key}: " . json_encode($value, JSON_UNESCAPED_UNICODE));
                    } else {
                        $this->line("  {$key}: {$value}");
                    }
                }
                $this->line("");
            }

            $this->info("═══════════════════════════════════════════════════════════════════════════");
            $this->info("ВЫВОД:");
            $this->info("═══════════════════════════════════════════════════════════════════════════");
            $this->comment("Если есть активности (звонки, задачи, комментарии) за день");
            $this->comment("с RESPONSIBLE_ID = ID менеджера");
            $this->comment("→ значит менеджер РЕАЛЬНО работал со сделкой в этот день");
            $this->comment("→ можно считать сделку 'Просмотренной'");

        } catch (\Exception $e) {
            $this->error("Ошибка активностей: " . $e->getMessage());
        }
    }
}

