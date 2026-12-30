<?php

use App\Livewire\ShowStatistic;
use App\Livewire\ShowStore;
use App\Livewire\ShowStoreAnalytics;
use App\Livewire\Tracker;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', Tracker::class)->name('tracker');
Route::get('/store/{store}', ShowStore::class)->name('store.show');
Route::get('/statistic', ShowStatistic::class)->name('statistic.index');
Route::get('/statistic/store/{store}', ShowStoreAnalytics::class)->name('statistic.store');
