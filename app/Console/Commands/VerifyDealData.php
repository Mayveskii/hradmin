<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use Carbon\Carbon;
use Illuminate\Console\Command;

class VerifyDealData extends Command
{
    protected $signature = 'app:verify-deal-data {date} {responsibleName} {--output= : Путь к файлу для сохранения отчёта}';
    protected $description = 'Проверяет данные каждой сделки за указанную дату для указанного ответственного';

    private Bitrix24Client $client;
    private array $discrepancies = [];
    private array $outputBuffer = [];

    public function handle(): int
    {
        $date = $this->argument('date');
        $responsibleName = $this->argument('responsibleName');
        $outputFile = $this->option('output');

        $this->client = app(Bitrix24Client::class);

        $this->output("=== ПРОВЕРКА ДАННЫХ ЗА {$date} ДЛЯ {$responsibleName} ===\n");

        // Получаем все сделки из локальной БД за эту дату
        $localDeals = DealStageSnapshot::whereDate('changed_at', $date)
            ->where('assigned_by_name', 'LIKE', "%{$responsibleName}%")
            ->get()
            ->groupBy('deal_id');

        if ($localDeals->isEmpty()) {
            $this->output("Сделки не найдены в БД для {$responsibleName} за {$date}");
            return 1;
        }

        $this->output("Найдено " . count($localDeals) . " сделок в локальной БД\n");

        $totalChecked = 0;
        $totalDiscrepancies = 0;

        foreach ($localDeals as $dealId => $snapshots) {
            $totalChecked++;
            $this->output("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
            $this->output("Проверка сделки #{$dealId}");
            
            // Последний снимок из БД
            $latestLocal = $snapshots->sortByDesc('changed_at')->first();
            $this->output("Название: " . ($latestLocal->deal_title ?: 'Не указано'));
            $this->output("Телефон: " . ($latestLocal->deal_phone ?: 'Не указан'));
            
            // Получаем актуальные данные из Bitrix24
            $bitrixDeal = $this->getBitrixDealData((int)$dealId);
            
            if (!$bitrixDeal) {
                $this->output("  ❌ Не удалось получить данные из Bitrix24");
                continue;
            }

            // Получаем историю стадий из Bitrix24 за этот день
            $bitrixStages = $this->getBitrixStageHistory((int)$dealId, $date);
            
            // Получаем историю стадий из локальной БД
            $localStages = $snapshots->map(function($s) {
                return [
                    'stage_id' => $s->stage_id,
                    'changed_at' => $s->changed_at->format('Y-m-d H:i:s'),
                ];
            })->toArray();

            // Сверяем основные поля
            $this->checkField('Название (TITLE)', $latestLocal->deal_title, $bitrixDeal['TITLE'] ?? null, $dealId);
            $this->checkField('Текущая стадия (STAGE_ID)', $latestLocal->stage_id, $bitrixDeal['STAGE_ID'] ?? null, $dealId);
            $this->checkField('Ответственный ID (ASSIGNED_BY_ID)', $latestLocal->assigned_by_id, $bitrixDeal['ASSIGNED_BY_ID'] ?? null, $dealId);
            $this->checkField('Город (UF_CRM_VAC_CITY)', $latestLocal->city, $bitrixDeal['UF_CRM_VAC_CITY'] ?? null, $dealId);
            $this->checkField('Вакансия (UF_CRM_HH_TITLE_VACANCY)', $latestLocal->vacancy_title, $bitrixDeal['UF_CRM_HH_TITLE_VACANCY'] ?? null, $dealId);
            $this->checkField('Интервью проведено (UF_CRM_1760529061059)', 
                $latestLocal->interview_completed ? 'true' : 'false', 
                $this->normalizeBoolean($bitrixDeal['UF_CRM_1760529061059'] ?? null) ? 'true' : 'false', 
                $dealId
            );
            $this->checkField('Отобрано (UF_CRM_1758696624647)', $latestLocal->uf_crm_selected, $bitrixDeal['UF_CRM_1758696624647'] ?? null, $dealId);
            $this->checkField('Заказчик (UF_CRM_1731319113)', $latestLocal->customer_name, $this->resolveUserName($bitrixDeal['UF_CRM_1731319113'] ?? null), $dealId);
            
            // Проверяем контакт
            if (!empty($bitrixDeal['CONTACT_ID'])) {
                $contact = $this->getBitrixContact((int)$bitrixDeal['CONTACT_ID']);
                if ($contact) {
                    $bitrixFullName = trim(($contact['NAME'] ?? '') . ' ' . ($contact['LAST_NAME'] ?? ''));
                    $this->checkField('ФИО контакта', $latestLocal->deal_title, $bitrixFullName, $dealId);
                    
                    $bitrixPhone = '';
                    if (!empty($contact['PHONE']) && is_array($contact['PHONE'])) {
                        $bitrixPhone = $contact['PHONE'][0]['VALUE'] ?? '';
                    }
                    $this->checkField('Телефон', $latestLocal->deal_phone, $bitrixPhone, $dealId);
                }
            }

            // Сверяем историю стадий за этот день
            $this->output("\n  📋 История стадий за {$date}:");
            $this->output("  Локальная БД: " . count($localStages) . " переходов");
            $this->output("  Bitrix24: " . count($bitrixStages) . " переходов");
            
            if (count($localStages) !== count($bitrixStages)) {
                $this->output("  ⚠️  РАЗНОЕ КОЛИЧЕСТВО ПЕРЕХОДОВ!");
                $totalDiscrepancies++;
                $this->discrepancies[] = [
                    'deal_id' => $dealId,
                    'field' => 'История стадий',
                    'local' => count($localStages) . ' переходов',
                    'bitrix' => count($bitrixStages) . ' переходов',
                ];
            }

            // Показываем локальные стадии
            if (!empty($localStages)) {
                $this->output("\n  Локальные стадии:");
                foreach ($localStages as $stage) {
                    $this->output("    - {$stage['stage_id']} @ {$stage['changed_at']}");
                }
            }

            // Показываем стадии из Bitrix24
            if (!empty($bitrixStages)) {
                $this->output("\n  Bitrix24 стадии:");
                foreach ($bitrixStages as $stage) {
                    $this->output("    - {$stage['stage_id']} @ {$stage['changed_at']}");
                }
            }

            // Получаем и проверяем задачи
            $this->output("\n  📝 Проверка задач и результатов:");
            $tasks = $this->getBitrixTasks((int)$dealId, $date);
            if (!empty($tasks)) {
                foreach ($tasks as $task) {
                    $this->output("    Задача #{$task['id']}: {$task['title']}");
                    if (!empty($task['results'])) {
                        foreach ($task['results'] as $result) {
                            $this->output("      Результат: {$result['text']} @ {$result['createdAt']}");
                        }
                    }
                }
            } else {
                $this->output("    Задачи не найдены");
            }

            $this->output("");
        }

        // Итоговый отчёт
        $this->output("\n━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
        $this->output("=== ИТОГОВЫЙ ОТЧЁТ ===");
        $this->output("Проверено сделок: {$totalChecked}");
        $this->output("Найдено расхождений: " . count($this->discrepancies));
        
        if (!empty($this->discrepancies)) {
            $this->output("\n📊 СПИСОК ВСЕХ РАСХОЖДЕНИЙ:\n");
            foreach ($this->discrepancies as $disc) {
                $this->output("Сделка #{$disc['deal_id']} - {$disc['field']}");
                $this->output("  БД:      {$disc['local']}");
                $this->output("  Bitrix24: {$disc['bitrix']}");
                $this->output("");
            }
        } else {
            $this->output("\n✅ Расхождений не найдено! Данные полностью совпадают.");
        }

        // Сохраняем в файл если указан
        if ($outputFile) {
            file_put_contents($outputFile, implode("\n", $this->outputBuffer));
            $this->info("\n📄 Отчёт сохранён в: {$outputFile}");
        }

        return 0;
    }

    private function output(string $message): void
    {
        $this->outputBuffer[] = strip_tags($message);
        $this->line($message);
    }

    private function checkField(string $fieldName, $localValue, $bitrixValue, int $dealId): void
    {
        $localStr = $localValue === null ? 'NULL' : (string)$localValue;
        $bitrixStr = $bitrixValue === null ? 'NULL' : (string)$bitrixValue;

        if ($localStr !== $bitrixStr) {
            $this->output("  ❌ {$fieldName}: НЕ СОВПАДАЕТ");
            $this->output("    БД:      '{$localStr}'");
            $this->output("    Bitrix24: '{$bitrixStr}'");
            
            $this->discrepancies[] = [
                'deal_id' => $dealId,
                'field' => $fieldName,
                'local' => $localStr,
                'bitrix' => $bitrixStr,
            ];
        } else {
            $this->output("  ✓ {$fieldName}: '{$localStr}'");
        }
    }

    private function getBitrixDealData(int $dealId): ?array
    {
        try {
            $response = $this->client->get('crm.deal.get', ['ID' => $dealId]);
            return $response['result'] ?? null;
        } catch (\Exception $e) {
            $this->error("Ошибка получения сделки из B24: " . $e->getMessage());
            return null;
        }
    }

    private function getBitrixContact(int $contactId): ?array
    {
        try {
            $response = $this->client->get('crm.contact.get', ['ID' => $contactId]);
            return $response['result'] ?? null;
        } catch (\Exception $e) {
            $this->error("Ошибка получения контакта из B24: " . $e->getMessage());
            return null;
        }
    }

    private function getBitrixStageHistory(int $dealId, string $date): array
    {
        try {
            $dayStart = Carbon::parse($date)->startOfDay();
            $dayEnd = Carbon::parse($date)->endOfDay();

            $response = $this->client->get('crm.stagehistory.list.json', [
                'entityTypeId' => 2,
                'filter' => ['OWNER_ID' => $dealId],
            ]);

            $items = $response['result']['items'] ?? [];
            $filtered = [];

            foreach ($items as $item) {
                $createdAt = Carbon::parse($item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? null);
                if ($createdAt->gte($dayStart) && $createdAt->lte($dayEnd)) {
                    $filtered[] = [
                        'stage_id' => $item['STAGE_ID'] ?? $item['STATUS_ID'] ?? null,
                        'changed_at' => $createdAt->format('Y-m-d H:i:s'),
                    ];
                }
            }

            return $filtered;
        } catch (\Exception $e) {
            $this->error("Ошибка получения истории стадий из B24: " . $e->getMessage());
            return [];
        }
    }

    private function getBitrixTasks(int $dealId, string $date): array
    {
        try {
            $dayStart = Carbon::parse($date)->startOfDay();
            $dayEnd = Carbon::parse($date)->endOfDay();

            $response = $this->client->get('tasks.task.list', [
                'filter' => ['UF_CRM_TASK' => "D_{$dealId}"],
                'select' => ['ID', 'TITLE', 'RESPONSIBLE_ID'],
            ]);

            $tasks = $response['result']['tasks'] ?? [];
            $result = [];

            foreach ($tasks as $task) {
                $taskId = $task['id'] ?? $task['ID'] ?? null;
                if (!$taskId) continue;

                $resultsResponse = $this->client->get('tasks.task.result.list', ['taskId' => $taskId]);
                $results = $resultsResponse['result'] ?? [];
                
                $filteredResults = [];
                foreach ($results as $taskResult) {
                    if (isset($taskResult['createdAt'])) {
                        $resultCreatedAt = Carbon::parse($taskResult['createdAt']);
                        if ($resultCreatedAt->gte($dayStart) && $resultCreatedAt->lte($dayEnd)) {
                            $filteredResults[] = [
                                'text' => $taskResult['text'] ?? '',
                                'createdAt' => $resultCreatedAt->format('Y-m-d H:i:s'),
                            ];
                        }
                    }
                }

                if (!empty($filteredResults)) {
                    $result[] = [
                        'id' => $taskId,
                        'title' => $task['title'] ?? $task['TITLE'] ?? '',
                        'results' => $filteredResults,
                    ];
                }
            }

            return $result;
        } catch (\Exception $e) {
            $this->error("Ошибка получения задач из B24: " . $e->getMessage());
            return [];
        }
    }

    private function normalizeBoolean($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int)$value === 1;
        }
        if (is_string($value)) {
            $normalized = trim(mb_strtolower($value));
            return in_array($normalized, ['1', 'y', 'yes', 'да', 'true'], true);
        }
        return false;
    }

    private function resolveUserName(?string $userId): ?string
    {
        if (empty($userId)) {
            return null;
        }

        try {
            $response = $this->client->get('user.get', ['ID' => $userId]);
            $users = $response['result'] ?? [];
            
            if (is_array($users) && isset($users[0])) {
                $user = $users[0];
                return trim(($user['NAME'] ?? '') . ' ' . ($user['LAST_NAME'] ?? ''));
            }
        } catch (\Exception $e) {
            // ignore
        }

        return null;
    }
}

