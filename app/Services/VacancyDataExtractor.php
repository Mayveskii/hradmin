<?php

namespace App\Services;

class VacancyDataExtractor
{
    public static function extract(string $comments): array
    {
        $data = [
            'candidate_name' => null,
            'candidate_age' => null,
            'candidate_profession' => null,
            'candidate_experience' => null,
            'candidate_skills' => null,
        ];

        // Извлечь ФИО
        if (preg_match('/\[b\]ФИО\[\/b\]:\s*(.+?)(?:\n|$)/u', $comments, $matches)) {
            $data['candidate_name'] = trim($matches[1]);
        }

        // Извлечь возраст
        if (preg_match('/\[b\]Возраст\[\/b\]:\s*(\d+)/u', $comments, $matches)) {
            $data['candidate_age'] = (int)$matches[1];
        }

        // Извлечь профессию
        if (preg_match('/\[b\]Профессия\[\/b\]:\s*(.+?)(?:\n|$)/u', $comments, $matches)) {
            $data['candidate_profession'] = trim($matches[1]);
        }

        // Извлечь опыт работы (до 1000 символов для краткости)
        if (preg_match('/\[b\]Опыт\[\/b\]:\s*(.+?)(?:\n\n\n|$)/su', $comments, $matches)) {
            $experience = trim($matches[1]);
            $data['candidate_experience'] = mb_substr($experience, 0, 1000);
        }

        // Извлечь ключевые навыки
        if (preg_match('/\[b\]Ключевые навыки\[\/b\]:\s*(.+?)(?:\n\n|$)/su', $comments, $matches)) {
            $data['candidate_skills'] = trim($matches[1]);
        }

        return $data;
    }
}
