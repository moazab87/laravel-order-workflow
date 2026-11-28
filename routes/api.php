<?php

use App\Http\OrderController;
use Illuminate\Support\Facades\Route;

Route::post('/orders', [OrderController::class, 'create']);
Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm'])->where('order', '[1-9][0-9]{0,17}');
Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->where('order', '[1-9][0-9]{0,17}');
