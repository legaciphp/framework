<?php

use Legaci\Foundation\Application;
use Legaci\Support\Facades\Route;

Route::get('/', function () {
    return [
        'name' => config('app.name'),
        'framework' => 'Legaci',
        'version' => Application::VERSION,
    ];
})->name('home');
