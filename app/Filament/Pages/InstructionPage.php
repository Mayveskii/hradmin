<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

class InstructionPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-question-mark-circle';
    protected static ?string $navigationLabel = 'Инструкция';
    protected static ?string $title = 'Инструкция по работе с отчётами';
    protected static string $view = 'filament.pages.instruction-page';
    protected static ?int $navigationSort = 10;
}

