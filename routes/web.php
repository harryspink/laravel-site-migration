<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::migrations.index')->name('dashboard');
    Route::livewire('migrations/new', 'pages::migrations.create')->name('migrations.create');
    Route::livewire('migrations/{migration}', 'pages::migrations.show')->name('migrations.show');
    Route::livewire('system', 'pages::system')->name('system');
});

require __DIR__.'/settings.php';
