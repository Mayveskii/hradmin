<x-filament-panels::page>
    <div class="space-y-6">
        
        {{-- Общее описание --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-primary-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                    <span>Для чего нужна эта система?</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <p class="text-lg">
                    Эта система автоматически собирает данные из <strong>Bitrix24</strong> и формирует отчёты о работе HR-отдела.
                </p>
                <p>
                    Вместо того чтобы вручную считать кандидатов и искать информацию в Bitrix24, 
                    вы можете скачать готовый Excel-отчёт с актуальными данными за любой день или неделю.
                </p>
            </div>
        </x-filament::section>

        {{-- Dashboard --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-success-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                    </svg>
                    <span>1. Dashboard (Главная страница)</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <p><strong>Что здесь:</strong></p>
                <ul>
                    <li><strong>Ключевые цифры:</strong> сколько кандидатов трудоустроено сегодня, сколько интервью проведено за неделю</li>
                    <li><strong>Воронка:</strong> сколько кандидатов на каждом этапе (просмотрено → отобрано → интервью → трудоустроено)</li>
                    <li><strong>Графики:</strong> динамика работы за последние дни</li>
                </ul>
                <p><strong>Для чего:</strong> Быстро посмотреть общую картину и понять, как идут дела.</p>
            </div>
        </x-filament::section>

        {{-- Ежедневный отчёт --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-warning-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                    </svg>
                    <span>2. Ежедневный отчёт</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <p><strong>Что это:</strong></p>
                <p>
                    Отчёт показывает <strong>всех кандидатов, с которыми была работа за конкретный день</strong> 
                    (например, за 12 ноября или за вчера).
                </p>
                
                <p><strong>Как скачать:</strong></p>
                <ol>
                    <li>Выберите дату в фильтре вверху страницы</li>
                    <li>Нажмите кнопку <strong>"📥 Скачать Excel"</strong> справа вверху</li>
                    <li>Откроется Excel-файл с отчётом</li>
                </ol>

                <p><strong>Что в отчёте:</strong></p>
                <ul>
                    <li><strong>ФИО кандидата</strong></li>
                    <li><strong>Вакансия</strong> и <strong>город</strong></li>
                    <li><strong>Ответственный HR</strong></li>
                    <li><strong>Галочки:</strong> что сделано с кандидатом (просмотрено, интервью проведено, собеседование с заказчиком, трудоустройство, отказы)</li>
                </ul>

                <p><strong>Важно:</strong></p>
                <ul>
                    <li>✅ Отчёт за <strong>сегодня</strong> → всегда актуальный (обновляется при каждом скачивании)</li>
                    <li>✅ Отчёт за <strong>вчера/раньше</strong> → зафиксирован (быстро скачивается, не меняется)</li>
                </ul>

                <p><strong>Фильтры:</strong></p>
                <p>Можно отфильтровать по:</p>
                <ul>
                    <li><strong>Дате</strong> (за какой день показать отчёт)</li>
                    <li><strong>Ответственному</strong> (показать только своих кандидатов)</li>
                    <li><strong>Вакансии</strong> (показать только конкретную вакансию)</li>
                </ul>
            </div>
        </x-filament::section>

        {{-- Еженедельный отчёт --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-info-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path>
                    </svg>
                    <span>3. Еженедельный отчёт</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <p><strong>Что это:</strong></p>
                <p>
                    Отчёт показывает <strong>всех кандидатов за целую неделю</strong> (с понедельника по воскресенье).
                </p>
                
                <p><strong>Как скачать:</strong></p>
                <ol>
                    <li>Выберите <strong>начало недели</strong> (понедельник) в фильтре</li>
                    <li>Нажмите <strong>"📥 Скачать Excel"</strong></li>
                    <li>Откроется Excel с недельным отчётом</li>
                </ol>

                <p><strong>Что в отчёте:</strong></p>
                <p>То же самое, что в дневном отчёте, но за всю неделю сразу.</p>

                <p><strong>Для чего:</strong></p>
                <ul>
                    <li>Подвести итоги недели</li>
                    <li>Понять, сколько кандидатов обработано за неделю</li>
                    <li>Отчитаться руководству</li>
                </ul>
            </div>
        </x-filament::section>

        {{-- Метрики --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-danger-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"></path>
                    </svg>
                    <span>4. Что означают метрики (галочки)</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 not-prose">
                    
                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Просмотрено</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Резюме кандидата открыли и посмотрели. Кандидат больше не в статусе "Новый отклик".
                        </p>
                    </div>

                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Не дозвонились</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Пытались позвонить, но кандидат не ответил.
                        </p>
                    </div>

                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Отобрано</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Кандидат подходит, решили продолжить работу с ним (перешёл дальше по воронке).
                        </p>
                    </div>

                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Интервью проведено</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            HR провёл первичное интервью с кандидатом.
                        </p>
                    </div>

                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Передано на рассмотрение</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Кандидата передали руководителю/заказчику для принятия решения.
                        </p>
                    </div>

                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Собеседование запланировано</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Назначена дата и время собеседования с заказчиком.
                        </p>
                    </div>

                    <div class="p-4 bg-green-50 dark:bg-green-900/20 rounded-lg border border-green-200 dark:border-green-800">
                        <h4 class="font-bold text-green-900 dark:text-green-400 mb-2">✓ Собеседование с заказчиком</h4>
                        <p class="text-sm text-green-700 dark:text-green-300">
                            Заказчик провёл собеседование, записал результат в задаче (название задачи содержит слово "собеседование").
                        </p>
                    </div>

                    <div class="p-4 bg-gray-50 dark:bg-gray-800 rounded-lg">
                        <h4 class="font-bold text-gray-900 dark:text-white mb-2">✓ Предложение о работе</h4>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Кандидату отправили оффер (предложение о работе).
                        </p>
                    </div>

                    <div class="p-4 bg-green-50 dark:bg-green-900/20 rounded-lg border border-green-200 dark:border-green-800">
                        <h4 class="font-bold text-green-900 dark:text-green-400 mb-2">✓ Трудоустройство</h4>
                        <p class="text-sm text-green-700 dark:text-green-300">
                            <strong>Кандидат вышел на работу!</strong> Сделка успешно завершена.
                        </p>
                    </div>

                    <div class="p-4 bg-red-50 dark:bg-red-900/20 rounded-lg border border-red-200 dark:border-red-800">
                        <h4 class="font-bold text-red-900 dark:text-red-400 mb-2">✓ Отказ после отклика</h4>
                        <p class="text-sm text-red-700 dark:text-red-300">
                            Кандидат не подошёл после первичного просмотра резюме.
                        </p>
                    </div>

                    <div class="p-4 bg-red-50 dark:bg-red-900/20 rounded-lg border border-red-200 dark:border-red-800">
                        <h4 class="font-bold text-red-900 dark:text-red-400 mb-2">✓ Отказ после интервью</h4>
                        <p class="text-sm text-red-700 dark:text-red-300">
                            Кандидат не подошёл после интервью или собеседования.
                        </p>
                    </div>

                    <div class="p-4 bg-red-50 dark:bg-red-900/20 rounded-lg border border-red-200 dark:border-red-800">
                        <h4 class="font-bold text-red-900 dark:text-red-400 mb-2">✓ Отказ кандидата</h4>
                        <p class="text-sm text-red-700 dark:text-red-300">
                            Сам кандидат отказался от вакансии.
                        </p>
                    </div>

                </div>
            </div>
        </x-filament::section>

        {{-- Советы --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-primary-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"></path>
                    </svg>
                    <span>Полезные советы</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <ul>
                    <li><strong>Скачивайте отчёты в конце дня</strong> — так данные будут самые полные</li>
                    <li><strong>Отчёты за прошлые дни не меняются</strong> — можно смело использовать их для отчётности</li>
                    <li><strong>Отчёт за сегодня всегда актуальный</strong> — скачали в 10:00, данные на 10:00; скачали в 15:00, данные на 15:00</li>
                    <li><strong>Используйте фильтры</strong> — чтобы быстро найти нужных кандидатов</li>
                    <li><strong>Dashboard обновляется автоматически</strong> — там всегда свежие данные</li>
                </ul>
            </div>
        </x-filament::section>

        {{-- Если что-то не работает --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2">
                    <svg class="w-6 h-6 text-warning-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                    </svg>
                    <span>Если что-то не работает</span>
                </div>
            </x-slot>
            
            <div class="prose dark:prose-invert max-w-none">
                <p><strong>Отчёт пустой или показывает мало кандидатов:</strong></p>
                <ul>
                    <li>Проверьте выбранную дату в фильтре</li>
                    <li>Убедитесь, что не выбран фильтр по конкретному HR (если нужен отчёт по всем)</li>
                    <li>Возможно, в этот день действительно не было активности</li>
                </ul>

                <p><strong>Не скачивается Excel:</strong></p>
                <ul>
                    <li>Подождите несколько секунд — отчёт формируется</li>
                    <li>Проверьте, разрешены ли скачивания файлов в браузере</li>
                </ul>

                <p><strong>Если проблема не решилась:</strong></p>
                <p>Напишите разработчику или руководителю — вам помогут! 😊</p>
            </div>
        </x-filament::section>

    </div>
</x-filament-panels::page>

