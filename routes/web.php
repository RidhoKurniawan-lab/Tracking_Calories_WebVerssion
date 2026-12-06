<?php

use App\Http\Controllers\TrackerController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', [TrackerController::class, 'index'])->name('dashboard');
Route::post('/refresh', [TrackerController::class, 'refresh'])->name('tracker.refresh');
Route::post('/log/workout', [TrackerController::class, 'storeWorkout'])->name('tracker.workout.store');
Route::post('/log/calories', [TrackerController::class, 'storeCalories'])->name('tracker.calories.store');
Route::post('/log/food-ai', [TrackerController::class, 'storeFoodAi'])->name('tracker.food_ai.store');

// Compatible with bot.py / iOS Shortcuts direct POST /workout
Route::post('/workout', [TrackerController::class, 'webhookWorkout'])
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('workout.webhook');
