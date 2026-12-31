<?php

use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\DirectPaymentController;
use App\Http\Controllers\MpesaController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\TokenController;
use App\Http\Middleware\AuthenticateDevice;
use Illuminate\Support\Facades\Route;

// Safaricom calls this. The address says "pay" because Daraja refuses addresses that contain its own brand names.
Route::post('/pay/test', [MpesaController::class, 'thanks'])->middleware('throttle:60,1,paytest');
// All these messages come from the same few Safaricom addresses, so they are counted per payment or shop and never together.
Route::post('/pay/{purchase}/{key}', [TokenController::class, 'hear'])->whereNumber('purchase')->middleware('throttle:safaricom')->name('pay.hear');

// A customer who bought on a shop's page.
Route::post('/buy/{checkout}/{key}', [ShopController::class, 'hear'])->whereNumber('checkout')->middleware('throttle:safaricom')->name('buy.hear');

// Customer payments to an agent's Paybill, straight from Safaricom.
Route::controller(DirectPaymentController::class)->middleware('throttle:safaricom')->group(function () {
    Route::post('/paid/{agent}/{key}', 'hear')->whereNumber('agent')->name('paid.hear');
    Route::post('/paid/{agent}/{key}/check', 'check')->whereNumber('agent');
});

// For hosts whose cron jobs can only open a web address.
Route::get('/cron/{key}', [CronController::class, 'run'])->where('key', '[a-f0-9]{40}')->middleware('throttle:6,1,cron')->name('cron.run');

Route::post('/device/pair', [DeviceController::class, 'pair'])->middleware('throttle:60,1,pair');

Route::middleware([AuthenticateDevice::class])->prefix('device')->group(function () {
    Route::post('/messages', [DeviceController::class, 'message']);
    Route::post('/state', [DeviceController::class, 'state']);
    Route::post('/orders/next', [DeviceController::class, 'next']);
    Route::post('/orders/{order}/result', [DeviceController::class, 'result'])->whereNumber('order');
});
