<?php

use App\Http\Controllers\TrackerController;
use Illuminate\Support\Facades\Route;

Route::post('/workout', [TrackerController::class, 'webhookWorkout'])->name('api.workout.webhook');
Route::post('/calories/ai', [TrackerController::class, 'webhookFoodAi'])->name('api.calories.ai');
Route::post('/telegram/webhook', [TrackerController::class, 'webhookTelegram'])->name('api.telegram.webhook');
