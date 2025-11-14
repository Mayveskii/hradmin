# HR Admin — Детальная воронка HR

## Архитектура

- **Источник данных:** Bitrix24 REST API (`crm.stagehistory.list`)
- **Локальное хранилище:** PostgreSQL (`deal_stage_snapshots` — история переходов стадий)
- **Синхронизация:** фоновый cron каждые 5 минут
- **UI:** мгновенное чтение из БД (< 500ms), кэш страниц 2 мин
- **Маппинг стадий:** `config/hr_funnel.php`

## Команды

### Первая синхронизация (full sync, последние 90 дней)
```bash
php artisan migrate
php artisan app:sync-stage-history --full
```

### Инкрементальная синхронизация (каждые 5 минут через cron)
```bash
php artisan app:sync-stage-history
```

### Проверка синхронизации (drift %)
```bash
php artisan app:verify-sync --limit=100
```

### Статус синхронизации (JSON endpoint)
```bash
curl http://localhost:8000/admin/sync-status
```

## Проверка Bitrix REST (все статусы без jq)

```bash
WEBHOOK=$(awk -F= '/^B24_BASE_URL=/{print $2}' .env) && \
curl --fail --globoff --compressed -sS -o /tmp/statuses.json "${WEBHOOK}crm.status.list.json" && \
python3 -c 'import json; d=json.load(open("/tmp/statuses.json","rb")); res=d.get("result",d); items=res.get("items",res) if isinstance(res,dict) else res; out=[(x.get("STATUS_ID") or x.get("ID"), x.get("NAME") or x.get("VALUE") or "") for x in (items or []) if str(x.get("ENTITY_ID",""))[:10]=="DEAL_STAGE" and (x.get("STATUS_ID") or x.get("ID"))]; [print(f"{c}\t{n}") for c,n in out]'
```

## Кэш

### Статусы Bitrix
- Ключ: `b24:statuses:v1`
- TTL: 15 минут

### Страницы отчётов
- Daily: `daily_report:{date}:{category}:{responsible}` — 2 мин
- Weekly: `weekly_report:{week_start}:{category}:{responsible}` — 2 мин

### Виджеты Dashboard
- `dash:by_stage:today` — 5 мин
- `dash:trend:7d` — 5 мин

## Cron (Laravel Scheduler)

```bash
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

Запускает:
- `app:sync-stage-history` каждые 5 минут

## Флаги .env

```env
USE_ETL=false
USE_TRINO=false
B24_BASE_URL=https://your.bitrix24.ru/rest/123/xxx/
B24_PROFILE_BASE_URL=https://your.bitrix24.ru
B24_STATUS_TTL_MIN=15
CACHE_STORE=redis  # или database
```

## Приёмка

✓ UI загружается < 500ms (данные из БД)
✓ Клик по строке → модал с детальными сделками < 2s
✓ Фоновый sync работает каждые 5 минут (логи в `etl_job_runs`)
✓ `php artisan app:verify-sync` показывает drift < 1%
✓ Отчёт показывает все этапы воронки HR с человекочитаемыми названиями
✓ Один кандидат учитывается на каждом этапе, который он прошёл за день

## Новые функции (v2.0.1)

✓ **Excel экспорт:** Кнопки "📥 Скачать Excel" в ежедневном и еженедельном отчётах
✓ **Работающие фильтры:** Фильтрация по дате, ответственному, категории с данными из БД
✓ **Улучшенные источники:** Использование SOURCE_ID вместо SOURCE_DESCRIPTION
✓ **Конфигурируемые URL:** URL профилей вынесены в конфигурацию
✓ **Мониторинг API:** Виджет с метриками использования Bitrix24 API
✓ **Улучшенный UI:** Модалы увеличены в 3 раза, добавлен поиск, иконки

## UX-фич и горячие клавиши

### Фильтры
- **Desktop:** форма над таблицей (дата, воронка, ответственный)
- **Mobile:** drawer сбоку (кнопка "Фильтры")

### Горячие клавиши
- `F` - открыть/закрыть фильтры
- `E` - экспорт в Excel
- `N` - следующая сделка (в модалке)
- `L` - предыдущая сделка (в модалке)
- `ESC` / `Q` - закрыть модалку
- `?` - показать справку по клавишам

### Экспорт в Excel
- Кнопка "Скачать Excel" в header (desktop)
- FAB-кнопка справа внизу (mobile)
- Файл: `HR_Report_Daily_YYYY-MM-DD.xlsx`

### Модалка сделки
- **Desktop:** 3-колоночный layout (список слева, детали справа)
- **Mobile:** sheet-style (slide-up снизу, swipe to close)
- Навигация: кнопки Prev/Next + горячие клавиши N/L
- Timeline переходов с цветовыми индикаторами:
  - 🟢 Зелёный: успешные этапы (трудоустройство)
  - 🔴 Красный: отказы
  - 🟡 Жёлтый: интервью, передача заказчику
  - 🔵 Синий: просмотр, отбор
- Контактные данные: телефон, email, источник
- Кнопка "Открыть в Bitrix" (новая вкладка)

### Dashboard виджеты
- **KPI-карточки:** трудоустроено сегодня, интервью за неделю, конверсия, вакансии
- **Воронка конверсии:** горизонтальный bar chart с % между этапами
- **Trends:** sparkline-графики с динамикой

### Адаптивность
- **Desktop:** > 1024px - полный layout
- **Tablet:** 768-1024px - компактная модалка, 2-колоночные фильтры
- **Mobile:** < 768px - drawer фильтров, sheet модалка, FAB-кнопки, увеличенный шрифт

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).



## 📊 Синхронизация данных для отчётов

### Автоматическая синхронизация (cron)

Данные автоматически синхронизируются **дважды в день** (в 13:00 и 16:00):
```bash
# Cron задача на сервере - синхронизирует ТОЛЬКО текущий день
0 13,16 * * * cd /var/www/hr-filament-app && /usr/bin/php8.2 artisan app:sync-day-report $(date +\%Y-\%m-\%d)
```

### Ручная синхронизация

```bash
# Синхронизация конкретного дня (например, сегодня)
php artisan app:sync-day-report 2025-11-13

# Синхронизация вчерашнего дня
php artisan app:sync-day-report 2025-11-12
```

### Как это работает

1. **Команда синхронизации:**
   - Удаляет старые данные за указанный день из БД
   - Запрашивает список сделок из Bitrix24 (по DATE_MODIFY за этот день)
   - Для каждой сделки загружает ТОЛЬКО историю за этот день:
     - Историю стадий (crm.stagehistory.list) - фильтрует по дате
     - Детали сделки (crm.deal.get)
     - Детали контакта (crm.contact.get)
     - Задачи за день (tasks.task.list) - фильтрует по дате
   - Сохраняет в таблицу `deal_stage_snapshots`

2. **Формирование отчёта (УМНАЯ СИНХРОНИЗАЦИЯ):**
   
   **ОТЧЁТ ЗА СЕГОДНЯ:**
   - ВСЕГДА обновляется из Bitrix24 при скачивании
   - Быстро: загружаются только изменённые СЕГОДНЯ сделки
   - Актуально: на момент скачивания отчёта
   - Пример: скачали в 10:00 → актуально на 10:00, скачали в 15:00 → актуально на 15:00
   
   **ОТЧЁТ ЗА ВЧЕРА/РАНЬШЕ:**
   - Читает ТОЛЬКО из БД (без запросов к Bitrix24)
   - Мгновенно: отчёт формируется за < 1 секунду
   - Стабильно: отчёт за 12.11 всегда одинаковый, не меняется
   
   **ЕСЛИ ДАННЫХ НЕТ В БД (первое скачивание):**
   - Синхронизирует из Bitrix24 (для любой даты)

3. **Актуальность данных:**
   - ✅ Отчёт за СЕГОДНЯ: всегда актуальный (обновляется при каждом скачивании)
   - ✅ Отчёт за ВЧЕРА: зафиксирован (читается из БД, мгновенно)
   - ✅ Отчёт за 12.11: зафиксирован на 18:00 12.11, больше НЕ меняется
   - ✅ Cron в 13:00 и 16:00: обновляет ТОЛЬКО текущий день в БД
   
   **ВАЖНО:** Прошлые дни НЕ перезаписываются, точность отчётов сохраняется!

   # Синхронизировать неделю (например, 11.11-17.11):
php artisan app:sync-week-report 2025-11-11

# Или вручную каждый день:
php artisan app:sync-day-report 2025-11-11
php artisan app:sync-day-report 2025-11-12

## 🔧 Работа с сервером через SSH (Windows PowerShell)

### Правильный формат SSH команд

```bash
# Простые команды
ssh root@192.168.111.63 "команда"

# Чтение .env
ssh root@192.168.111.63 "cat /var/www/hr-filament-app/.env | grep DB_"

# SQL запросы через psql (ОБЯЗАТЕЛЬНО одинарные кавычки снаружи)
ssh root@192.168.111.63 'PGPASSWORD=admin123 psql -h 127.0.0.1 -p 5435 -U admin -d hr_analytics -t -c "SELECT * FROM table LIMIT 10;"'

# Laravel Tinker (ОБЯЗАТЕЛЬНО двойные кавычки внутри)
ssh root@192.168.111.63 "cd /var/www/hr-filament-app && php artisan tinker --execute='DB::table(\"users\")->count();'"
```

### Параметры подключения к БД (из .env)
- **Host:** 127.0.0.1
- **Port:** 5435
- **Database:** hr_analytics
- **User:** admin
- **Password:** admin123

### Примеры запросов для отладки

```bash
# Проверить записи для конкретной сделки
ssh root@192.168.111.63 'PGPASSWORD=admin123 psql -h 127.0.0.1 -p 5435 -U admin -d hr_analytics -t -c "SELECT deal_id, stage_id, changed_at FROM deal_stage_snapshots WHERE deal_id = 12345 ORDER BY changed_at DESC LIMIT 20;"'

# Проверить данные за конкретный день
ssh root@192.168.111.63 'PGPASSWORD=admin123 psql -h 127.0.0.1 -p 5435 -U admin -d hr_analytics -t -c "SELECT COUNT(*) FROM deal_stage_snapshots WHERE DATE(changed_at) = '"'"'2025-11-14'"'"';"'

# Через Tinker (поиск по названию)
ssh root@192.168.111.63 "cd /var/www/hr-filament-app && php artisan tinker --execute='echo DB::table(\"deal_stage_snapshots\")->where(\"deal_title\", \"LIKE\", \"%Иванов%\")->value(\"deal_id\");'"
```

### ⚠️ ВАЖНО для Windows PowerShell
- НЕ используйте `grep`, `awk`, `sed` после pipe `|` - они не работают в PowerShell
- Используйте `"cat file | grep text"` внутри SSH команды (на стороне сервера)
- Для экранирования одинарных кавычек в bash: `'"'"'`

## 🐛 Известные особенности работы отчетов

### Записи с временем 00:00:00 (snapshot на начало дня)

**Что это:**
При синхронизации, если сделка изменилась за день (DATE_MODIFY), но БЕЗ смены стадии (выполнена задача, обновлено поле, добавлен комментарий), создается "snapshot" запись с:
- `stage_id` = текущая стадия сделки
- `changed_at` = YYYY-MM-DD 00:00:00 (полночь)
- `synced_at` = null

**Зачем нужны:**
Чтобы сделки с активностью (задачи, обновления полей) попали в отчет, даже если не было переходов стадий.

**Проблема:**
Эти записи НЕ являются реальными переходами. Если сделка вчера была в стадии C1:1, а сегодня перешла в C1:9 (отказ), то:
1. При синхронизации сегодня создается snapshot: C1:1 с 00:00:00
2. При переходе создается реальная запись: C1:9 с 11:29:26
3. В БД за сегодня ДВЕ записи: C1:1 и C1:9
4. Без фильтра отчет покажет что сделка "Передана на рассмотрение" (C1:1) сегодня - НЕВЕРНО!

**Решение (реализовано):**
В коде отчетов добавлен фильтр `whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")` - исключает записи с 00:00:00 при определении стадий.

Сделки все равно попадают в отчет (через `whereDate('changed_at')` без фильтра времени), но стадии учитываются только РЕАЛЬНЫЕ (с временем ≠ 00:00:00).