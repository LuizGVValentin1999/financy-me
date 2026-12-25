<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\BankRuleController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinancialEntryController;
use App\Http\Controllers\HouseController;
use App\Http\Controllers\InvestmentController;
use App\Http\Controllers\PriceController;
use App\Http\Controllers\MonthController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseEntryController;
use App\Http\Controllers\PurchaseInvoiceController;
use App\Http\Controllers\RecurringEntryController;
use App\Http\Controllers\StockController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check()
        ? redirect()->route('month')
        : redirect()->route('login');
});

Route::middleware('auth')->group(function () {
    // House selection routes (no house required yet)
    Route::get('/house/choose', [HouseController::class, 'choose'])->name('house.choose');
    Route::post('/house/create', [HouseController::class, 'store'])->name('house.store');
    Route::post('/house/join', [HouseController::class, 'join'])
        ->middleware('throttle:house-join')
        ->name('house.join');
    Route::get('/houses', [HouseController::class, 'list'])->name('houses.list');

    // Main app routes (require house selection)
    Route::middleware('house')->group(function () {
        Route::patch('/house/{house}/active', [HouseController::class, 'setActive'])->name('house.set-active');

        Route::get('/month', MonthController::class)->name('month');
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::patch('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::delete('/accounts/bulk', [AccountController::class, 'destroyMany'])->name('accounts.destroy-many');
        Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');

        Route::get('/financial', [FinancialEntryController::class, 'index'])->name('financial.index');
        Route::get('/financial/quick-options', [FinancialEntryController::class, 'quickOptions'])->name('financial.quick-options');
        Route::post('/financial', [FinancialEntryController::class, 'store'])->name('financial.store');
        Route::patch('/financial/{financialEntry}', [FinancialEntryController::class, 'update'])->name('financial.update');
        Route::patch('/financial/{financialEntry}/pay', [FinancialEntryController::class, 'pay'])->name('financial.pay');
        Route::delete('/financial/bulk', [FinancialEntryController::class, 'destroyMany'])->name('financial.destroy-many');
        Route::delete('/financial/{financialEntry}', [FinancialEntryController::class, 'destroy'])->name('financial.destroy');
        
        // Open Finance pessoal (Meu Pluggy) e conciliação
        Route::get('/investments', [InvestmentController::class, 'index'])->name('investments.index');
        Route::get('/prices', [PriceController::class, 'index'])->name('prices.index');
        Route::get('/bank', [BankController::class, 'index'])->name('bank.index');
        Route::post('/bank/connections', [BankController::class, 'storeConnection'])->name('bank.connections.store');
        Route::post('/bank/connections/{bankConnection}/sync', [BankController::class, 'sync'])
            ->middleware('throttle:10,1')
            ->name('bank.connections.sync');
        Route::delete('/bank/connections/{bankConnection}', [BankController::class, 'destroyConnection'])->name('bank.connections.destroy');
        Route::patch('/bank/accounts/{bankAccount}', [BankController::class, 'linkAccount'])->name('bank.accounts.link');
        Route::post('/bank/transactions/import', [BankController::class, 'import'])->name('bank.transactions.import');
        Route::post('/bank/transactions/ignore', [BankController::class, 'ignore'])->name('bank.transactions.ignore');
        Route::post('/bank/transactions/{bankTransaction}/undo', [BankController::class, 'undo'])->name('bank.transactions.undo');
        Route::post('/bank/rules', [BankRuleController::class, 'store'])->name('bank.rules.store');
        Route::post('/bank/rules/apply', [BankRuleController::class, 'apply'])->name('bank.rules.apply');
        Route::delete('/bank/rules/{bankRule}', [BankRuleController::class, 'destroy'])->name('bank.rules.destroy');

        // Contas fixas (recorrentes) e assinaturas detectadas
        Route::get('/recurring', [RecurringEntryController::class, 'index'])->name('recurring.index');
        Route::post('/recurring', [RecurringEntryController::class, 'store'])->name('recurring.store');
        Route::patch('/recurring/{recurringEntry}', [RecurringEntryController::class, 'update'])->name('recurring.update');
        Route::delete('/recurring/{recurringEntry}', [RecurringEntryController::class, 'destroy'])->name('recurring.destroy');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::patch('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::delete('/categories/bulk', [CategoryController::class, 'destroyMany'])->name('categories.destroy-many');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::post('/products/quick', [ProductController::class, 'quickStore'])->name('products.quick-store');
        Route::patch('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('/products/bulk', [ProductController::class, 'destroyMany'])->name('products.destroy-many');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');

        Route::get('/stock', [StockController::class, 'index'])->name('stock.index');
        Route::post('/stock/withdraw', [StockController::class, 'withdraw'])->name('stock.withdraw');

        Route::get('/purchases', [PurchaseEntryController::class, 'index'])->name('purchases.index');
        Route::post('/purchases', [PurchaseEntryController::class, 'store'])->name('purchases.store');
        Route::patch('/purchases/{purchaseEntry}', [PurchaseEntryController::class, 'update'])->name('purchases.update');
        Route::post('/purchases/import-link', [PurchaseEntryController::class, 'importFromLink'])->name('purchases.import-link');
        Route::post('/purchases/import-confirm', [PurchaseEntryController::class, 'confirmImported'])->name('purchases.import-confirm');
        Route::delete('/purchases/import-draft', [PurchaseEntryController::class, 'clearImported'])->name('purchases.import-clear');
        Route::delete('/purchases/bulk', [PurchaseEntryController::class, 'destroyMany'])->name('purchases.destroy-many');
        Route::delete('/purchases/{purchaseEntry}', [PurchaseEntryController::class, 'destroy'])->name('purchases.destroy');
        Route::get('/invoices', [PurchaseInvoiceController::class, 'index'])->name('invoices.index');
        Route::delete('/invoices/{purchaseInvoice}', [PurchaseInvoiceController::class, 'destroy'])->name('invoices.destroy');

        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::patch('/profile/notifications', [ProfileController::class, 'updateNotifications'])->name('profile.notifications');
        Route::delete('/profile/with-house', [ProfileController::class, 'destroyWithHouse'])->name('profile.destroy-with-house');
        Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    });
});

require __DIR__.'/auth.php';

Route::fallback(function () {
    if (! Auth::check()) {
        return redirect()->route('login');
    }

    return Inertia::render('Errors/NotFound')
        ->toResponse(request())
        ->setStatusCode(404);
});
