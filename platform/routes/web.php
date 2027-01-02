<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\DirectPaymentController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\MpesaController;
use App\Http\Controllers\PosterController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\ShopBundleController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SmsController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\WebsiteController;
use Illuminate\Support\Facades\Route;

// A mobile network puts thousands of phones behind one address. So what is counted per address must be generous,
// and what can be counted per payment or phone number is counted there.
Route::get('/', [WebsiteController::class, 'home'])->name('home');
Route::get('/sitemap.xml', [WebsiteController::class, 'sitemap'])->middleware('throttle:30,1,sitemap')->name('sitemap');
Route::get('/guide', [WebsiteController::class, 'guide'])->middleware('throttle:120,1,guide')->name('guide');
// Short on purpose: agents type it on the phone they sell with.
Route::view('/app', 'app')->name('app');
Route::get('/app/practice', function () {
    // The practice app is never part of the website upload, and this page does not exist on the live site.
    abort_unless(app()->environment('local') && ($files = glob(base_path('../builds/PapSeller-practice-*.apk'))), 404);

    return response()->download(end($files), 'PapSeller-practice.apk', ['Content-Type' => 'application/vnd.android.package-archive']);
})->name('app.practice');
Route::get('/shop/{agent}/{slug?}', [ShopController::class, 'show'])->whereNumber('agent')->name('shop');
Route::post('/shop/{agent}/buy', [ShopController::class, 'buy'])->whereNumber('agent')->middleware('throttle:30,1,buy')->name('shop.buy');
Route::get('/buy/{token}', [ShopController::class, 'follow'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:follow')->name('buy');
Route::get('/buy/{token}/stage', [ShopController::class, 'stage'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:follow')->name('buy.stage');

// The installer. SetupGate closes it for good once the site is ready.
Route::prefix('setup')->middleware('throttle:60,1,setup')->controller(SetupController::class)->group(function () {
    Route::get('/', 'show')->name('setup');
    Route::middleware('throttle:15,1,setup-send')->group(function () {
        Route::post('/start', 'start')->name('setup.start');
        Route::post('/database', 'database')->middleware('setup:open')->name('setup.database');
        Route::post('/admin', 'admin')->middleware('setup:open,database')->name('setup.admin');
        Route::post('/sms', 'sms')->middleware('setup:open,database,admin')->name('setup.sms');
        Route::post('/again', 'again')->middleware('setup:open,database,admin,sms')->name('setup.again');
        Route::post('/finish', 'finish')->middleware('setup:open,database,admin,sms,sent')->name('setup.finish');
    });
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::get('/login/code', [LoginController::class, 'code'])->name('login.code');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::get('/register/code', [RegisterController::class, 'code'])->name('register.code');
    Route::get('/password', [PasswordController::class, 'create'])->name('password.request');
    Route::get('/password/new', [PasswordController::class, 'edit'])->name('password.edit');

    Route::middleware('throttle:120,1,signin')->group(function () {
        Route::post('/login', [LoginController::class, 'store']);
        Route::post('/login/code', [LoginController::class, 'verify'])->name('login.verify');
        Route::post('/register', [RegisterController::class, 'store']);
        Route::post('/register/code', [RegisterController::class, 'verify'])->name('register.verify');
        Route::post('/password', [PasswordController::class, 'store']);
        Route::post('/password/new', [PasswordController::class, 'update'])->name('password.update');
    });
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::get('/account', [RegisterController::class, 'shop'])->name('account');
    Route::post('/account', [RegisterController::class, 'openShop']);
    Route::prefix('agent')->name('agent.')->middleware('role:agent')->controller(AgentController::class)->group(function () {
        Route::get('/', 'dashboard')->name('dashboard');
        Route::post('/selling', 'selling')->name('selling');
        Route::get('/settings', 'shopSettings')->name('settings');
        Route::post('/settings', 'settings');
        Route::controller(MpesaController::class)->group(function () {
            Route::get('/mpesa', 'shop')->name('mpesa');
            Route::post('/mpesa', 'saveShop')->middleware('throttle:10,1,mpesakeys');
            Route::delete('/mpesa', 'removeShop');
            Route::post('/mpesa/test', 'testShop')->middleware('throttle:3,1,mpesatest')->name('mpesa.test');
            Route::get('/mpesa/test', 'triedShop')->middleware('throttle:60,1,mpesatried');
        });
        Route::post('/mpesa/direct', [DirectPaymentController::class, 'connect'])->middleware('throttle:5,1,direct')->name('direct');
        Route::controller(SmsController::class)->group(function () {
            Route::get('/sms', 'shop')->name('sms');
            Route::post('/sms', 'saveShop')->middleware('throttle:10,1,smsaccount');
            Route::delete('/sms', 'removeShop');
        });
        Route::get('/orders', 'orders')->name('orders');
        Route::get('/orders/export', 'export')->middleware('throttle:10,1,export')->name('orders.export');
        Route::get('/customers', 'customers')->name('customers');
        Route::post('/orders/{order}', 'order')->whereNumber('order')->name('order');
        Route::get('/offers', 'offers')->name('offers');
        Route::post('/offers', 'saveOffers');
        Route::controller(ShopBundleController::class)->whereNumber('bundle')->group(function () {
            Route::get('/bundles/new', 'form')->name('bundle');
            Route::post('/bundles', 'save')->middleware('throttle:30,1,shopbundle')->name('bundles');
            Route::get('/bundles/{bundle}', 'form')->name('bundle.edit');
            Route::put('/bundles/{bundle}', 'save')->middleware('throttle:30,1,shopbundle');
            Route::delete('/bundles/{bundle}', 'remove');
        });
        Route::get('/poster', [PosterController::class, 'show'])->name('poster');
        Route::post('/poster', [PosterController::class, 'save']);
        Route::get('/poster/picture', [PosterController::class, 'picture'])->name('poster.picture');
        Route::get('/phones', 'phones')->name('phones');
        Route::post('/phones', 'addPhone');
        Route::delete('/phones/{device}', 'removePhone')->whereNumber('device')->name('phones.remove');
        Route::get('/tokens', [TokenController::class, 'show'])->name('tokens');
        Route::post('/tokens', [TokenController::class, 'buy'])->middleware('throttle:10,1,claim');
        Route::post('/tokens/prompt', [TokenController::class, 'prompt'])->middleware('throttle:6,1,prompt')->name('tokens.prompt');
        Route::get('/tokens/payment/{purchase}', [TokenController::class, 'payment'])->whereNumber('purchase')->middleware('throttle:60,1,payment')->name('tokens.payment');
        Route::get('/tokens/receipt/{purchase}', [FinanceController::class, 'receipt'])->whereNumber('purchase')->name('tokens.receipt');
        Route::post('/practice', 'practice')->name('practice');
    });

    Route::prefix('control')->name('admin.')->middleware('role:admin,finance,support')->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::get('/orders', [AdminController::class, 'orders'])->name('orders');
        Route::get('/agents', [AdminController::class, 'agents'])->name('agents');
        Route::get('/agents/{agent}', [AdminController::class, 'agent'])->whereNumber('agent')->name('agent');
        Route::middleware('role:admin,finance')->group(function () {
            Route::get('/tokens', [TokenController::class, 'admin'])->name('tokens');
            Route::get('/finance', [FinanceController::class, 'show'])->name('finance');
            Route::get('/finance/export', [FinanceController::class, 'export'])->middleware('throttle:10,1,finance')->name('finance.export');
            Route::get('/finance/receipt/{purchase}', [FinanceController::class, 'receipt'])->whereNumber('purchase')->name('finance.receipt');
            Route::post('/tokens/{purchase}/review', [TokenController::class, 'review'])->whereNumber('purchase')->name('tokens.review');
        });
        Route::middleware('role:admin')->group(function () {
            Route::post('/tokens/adjust', [TokenController::class, 'adjust'])->name('tokens.adjust');
            Route::post('/tokens/generate', [TokenController::class, 'generate'])->name('tokens.generate');
            Route::post('/tokens/rules', [TokenController::class, 'rules'])->name('tokens.rules');
            Route::post('/tokens/settings', [TokenController::class, 'settings'])->name('tokens.settings');
            Route::post('/tokens/packages/{package?}', [TokenController::class, 'package'])->whereNumber('package')->name('tokens.package');
            Route::delete('/tokens/packages/{package}', [TokenController::class, 'removePackage'])->whereNumber('package');
            Route::post('/tokens/examples', [TokenController::class, 'examples'])->name('tokens.examples');
            Route::patch('/agents/{agent}', [AdminController::class, 'updateAgent'])->name('agents.update');
            Route::get('/bundles', [AdminController::class, 'bundles'])->name('bundles');
            Route::post('/bundles', [AdminController::class, 'saveBundle']);
            Route::put('/bundles/{bundle}', [AdminController::class, 'saveBundle'])->name('bundles.update');
            Route::controller(MpesaController::class)->group(function () {
                Route::get('/mpesa', 'admin')->name('mpesa');
                Route::post('/mpesa', 'saveAdmin')->middleware('throttle:10,1,mpesakeys');
                Route::delete('/mpesa', 'removeAdmin');
                Route::post('/mpesa/test', 'testAdmin')->middleware('throttle:3,1,mpesatest')->name('mpesa.test');
                Route::get('/mpesa/test', 'triedAdmin')->middleware('throttle:60,1,mpesatried');
            });
            Route::get('/sms', [SmsController::class, 'show'])->name('sms');
            Route::post('/sms/settings', [SmsController::class, 'settings'])->name('sms.settings');
            Route::post('/sms/account', [SmsController::class, 'account'])->middleware('throttle:10,1,smsaccount')->name('sms.account');
            Route::post('/sms/test', [SmsController::class, 'test'])->middleware('throttle:5,1,smstest')->name('sms.test');
            Route::get('/website', [WebsiteController::class, 'show'])->name('website');
            Route::post('/website', [WebsiteController::class, 'save']);
            Route::post('/website/search', [WebsiteController::class, 'search'])->name('website.search');
            Route::get('/cron', [CronController::class, 'show'])->name('cron');
            Route::get('/audit', [AdminController::class, 'audit'])->name('audit');
        });
    });
});
