<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

class TestDailyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static string $view = 'filament.pages.test-daily';

    protected static ?string $slug = 'daily-test';

    protected static ?string $title = 'Test Daily Report';
}

