<?php

use App\Http\Controllers\Operator\OperatorDashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'operator'])->prefix('operator')->name('operator.')->group(function () {
    Route::get('/', OperatorDashboardController::class)->name('dashboard');
});
