# Команды для деплоя на сервер

## НА СЕРВЕРЕ (Linux):

```bash
cd /root/hr-filament-app

# 1. Получить изменения
git pull origin feature/ux-improvements

# 2. Очистить кеш
php artisan view:clear
php artisan cache:clear
php artisan config:clear

# 3. Перезапустить queue worker (если используется)
php artisan queue:restart

# 4. Проверить статус страниц
curl -I http://192.168.111.63:8000/admin/daily-report
curl -I http://192.168.111.63:8000/admin/weekly-report
```

## Финальная проверка

Открыть в браузере:
- http://192.168.111.63:8000/admin/daily-report
- http://192.168.111.63:8000/admin/weekly-report

### Проверить:
- ✅ Нет ошибки `Component::$container must not be accessed`
- ✅ Страница загружается без ошибок
- ✅ Фильтры открываются по клику (или по F)
- ✅ Изменение фильтров обновляет данные таблицы (live update)
- ✅ Клик на строку открывает модалку
- ✅ Табы в модалке переключаются (Информация / Timeline / Действия)
- ✅ Навигация N/L работает в модалке
- ✅ ESC закрывает модалку
- ✅ Кнопки "Позвонить", "Email", "Bitrix24", "Копировать" работают
- ✅ Progress bar отображается корректно
- ✅ Timeline показывает все переходы с цветовым кодированием
- ✅ Горячие клавиши работают (F, E, N, L, ESC, ?)
- ✅ Экспорт в Excel работает (кнопка в header и горячая клавиша E)
- ✅ Мобильная версия корректна (drawer фильтров, FAB кнопка)

## Что было исправлено

### ❌ Проблема:
Ошибка `Typed property Filament\Forms\Components\Component::$container must not be accessed before initialization` при обращении к `/admin/daily-report` и `/admin/weekly-report`.

### ✅ Решение:
1. Удалены imports: `Filament\Forms\Components\DatePicker`, `Filament\Forms\Components\Select`
2. Удален метод `getFormSchema()` из `DailyReport.php` и `WeeklyReport.php`
3. Добавлено публичное свойство `public bool $showFilters = false;` для управления drawer-ом
4. Обновлен метод `mount()` для инициализации фильтров из query параметров
5. Добавлены методы: `exportExcel()`, `resetFilters()`
6. Обновлен метод `openStage()`:
   - Возвращает `stageName` вместо `stage`
   - Добавлено поле `responsible` (имя ответственного)
   - Добавлено поле `progress` (прогресс по воронке в %)
   - Исправлен парсинг `phone` и `email` (доступ к `[0]['VALUE']`)
   - Исправлен `source` на `SOURCE_DESCRIPTION`
7. Добавлен метод `calculateProgress()` для расчета прогресса
8. Blade-шаблоны (`daily.blade.php`, `weekly.blade.php`):
   - Заменены вызовы `{{ $this->getFormSchema()[...] }}` на нативные HTML-формы
   - Фильтры реализованы через `<input type="date">` и `<select>` с `wire:model.live`
   - Добавлены табы в модалке: Информация / Timeline / Действия
   - Добавлен tab "Действия" с кнопками: Позвонить, Email, Bitrix24, Копировать
   - Добавлен Progress Bar в tab "Информация"
   - Улучшена адаптивность (drawer фильтров, FAB кнопка экспорта)
   - Добавлена подсказка по горячим клавишам (? для открытия)
   - Все горячие клавиши работают через Alpine.js

### 🎯 Совместимость:
- ✅ PHP 8.2.29
- ✅ Laravel 12.34.0
- ✅ Filament 3.3.43
- ✅ Livewire 3.6.4
- ✅ Alpine.js (встроен в Livewire)

