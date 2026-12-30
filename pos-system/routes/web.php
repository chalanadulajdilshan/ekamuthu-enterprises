<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\DrawerController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\BarcodeController;
use App\Http\Controllers\CashBookController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DeployController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\LiveStockController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SaleReturnController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\StockInController;
use App\Http\Controllers\SubCategoryController;
use App\Http\Controllers\SupplierController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

// Deploy hook for GitHub Actions (token-protected, no session/CSRF, 3 calls per minute).
Route::post('/_deploy', DeployController::class)
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->middleware('throttle:3,1')
    ->name('deploy');

// Public company website (display only: no login, no cart, no selling).
Route::middleware('throttle:120,1')->prefix('shop')->group(function () {
    Route::get('/', [ShopController::class, 'home'])->name('shop.home');
    Route::get('/products', [ShopController::class, 'index'])->name('shop');
    Route::get('/item/{id}', [ShopController::class, 'show'])->whereNumber('id')->name('shop.item');
    Route::get('/rent', [ShopController::class, 'rent'])->name('shop.rent');
    Route::get('/rent/{id}', [ShopController::class, 'rentItem'])->whereNumber('id')->name('shop.rent.item');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware(['auth', 'branch'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::post('/branch', [AuthController::class, 'switchBranch'])->name('branch.switch');

    // ---- POS (all users) ----
    Route::get('/', [PosController::class, 'index'])->name('pos');
    Route::prefix('pos')->name('pos.')->group(function () {
        Route::get('/products', [PosController::class, 'products'])->name('products');
        Route::get('/lookup', [PosController::class, 'lookup'])->name('lookup');
        Route::get('/stock', [PosController::class, 'stock'])->name('stock');
        Route::post('/checkout', [PosController::class, 'checkout'])->name('checkout');
        Route::get('/receipt/last', [PosController::class, 'lastReceipt'])->name('receipt.last');
        Route::get('/receipt/{sale}', [PosController::class, 'receipt'])->name('receipt');
        Route::get('/held', [PosController::class, 'heldList'])->name('held');
        Route::post('/held', [PosController::class, 'hold'])->name('hold');
        Route::get('/held/{held}', [PosController::class, 'heldRestore'])->name('held.restore');
        Route::delete('/held/{held}', [PosController::class, 'heldDelete'])->name('held.delete');
    });

    // ---- Sales returns (all users, from the POS) ----
    Route::get('/returns', [SaleReturnController::class, 'index'])->name('returns.index');
    Route::get('/returns/new', [SaleReturnController::class, 'create'])->name('returns.create');
    Route::post('/returns', [SaleReturnController::class, 'store'])->name('returns.store');
    Route::get('/returns/{saleReturn}', [SaleReturnController::class, 'show'])->name('returns.show');

    // ---- Live stock (all users, read-only) ----
    Route::get('/live-stock', [LiveStockController::class, 'index'])->name('live-stock');

    // ---- Stock In by barcode scan (all users, phone friendly) ----
    Route::prefix('stock-in')->name('stock-in.')->group(function () {
        Route::get('/', [StockInController::class, 'index'])->name('index');
        Route::get('/lookup', [StockInController::class, 'lookup'])->name('lookup');
        Route::get('/products', [StockInController::class, 'products'])->name('products');
        Route::post('/', [StockInController::class, 'store'])->name('store');
    });

    // ---- Print barcode labels by GRN (all users) ----
    Route::get('/barcodes', [BarcodeController::class, 'index'])->name('barcodes.index');
    Route::get('/barcodes/grn/{purchase}', [BarcodeController::class, 'grn'])->name('barcodes.grn');

    // ---- Cash book (all users view / add; admin deletes) ----
    Route::get('/cash-book', [CashBookController::class, 'index'])->name('cash-book.index');
    Route::post('/cash-book', [CashBookController::class, 'store'])->name('cash-book.store');
    Route::delete('/cash-book/{entry}', [CashBookController::class, 'destroy'])->middleware('admin')->name('cash-book.destroy');

    // ---- Cash drawer (all users: own drawer; admin can close others) ----
    Route::get('/drawer', [DrawerController::class, 'index'])->name('drawer.index');
    Route::post('/drawer/open', [DrawerController::class, 'open'])->name('drawer.open');
    Route::post('/drawer/{drawer}/close', [DrawerController::class, 'close'])->name('drawer.close');

    // ---- Business expenses (all users add; admin deletes / manages categories) ----
    Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');

    // ---- Customers (all users) ----
    Route::get('/customers/search', [CustomerController::class, 'search'])->name('customers.search');
    Route::resource('customers', CustomerController::class)->except(['create', 'edit']);
    Route::post('/customers/{customer}/payment', [CustomerController::class, 'payment'])->name('customers.payment');

    // ---- Back office (admin) ----
    Route::middleware('admin')->group(function () {
        Route::get('/products/search', [ProductController::class, 'search'])->name('products.search');
        Route::get('/products/next-code', [ProductController::class, 'nextCode'])->name('products.next-code');
        Route::post('/products/invoice-handoff', [ProductController::class, 'beginInvoiceProduct'])
            ->name('products.invoice-handoff');
        Route::post('/products/invoice-register', [ProductController::class, 'store'])
            ->block(60, 10)->name('products.invoice-store');
        Route::resource('products', ProductController::class)->except(['show']);
        Route::resource('categories', CategoryController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::get('/categories/{category}/sub-categories', [SubCategoryController::class, 'forCategory'])->name('categories.subs');
        Route::resource('sub-categories', SubCategoryController::class)->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['sub-categories' => 'subCategory']);
        Route::resource('brands', BrandController::class)->only(['index', 'store', 'update', 'destroy']);

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
        Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->name('inventory.adjust');
        Route::get('/inventory/{product}/movements', [InventoryController::class, 'movements'])->name('inventory.movements');

        // Stock control
        Route::get('/stock/adjustments', [StockController::class, 'adjustments'])->name('stock.adjustments');
        Route::get('/stock/damages', [StockController::class, 'damages'])->name('stock.damages');
        Route::post('/stock/damages', [StockController::class, 'storeDamage'])->name('stock.damages.store');
        Route::get('/stock/valuation', [StockController::class, 'valuation'])->name('stock.valuation');

        // Purchasing: PO -> GRN (partial receiving) -> supplier invoice -> payment / return
        Route::resource('purchase-orders', PurchaseOrderController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('/purchase-orders/{purchaseOrder}/status', [PurchaseOrderController::class, 'status'])->name('purchase-orders.status');
        Route::post('/purchases/invoice-scan/match', [PurchaseController::class, 'matchInvoice'])->name('purchases.invoice-scan.match');
        Route::post('/purchases/invoice-scan/transfer', [PurchaseController::class, 'reviewTransfer'])->name('purchases.invoice-scan.transfer');
        Route::post('/purchases/invoice-scan/mappings', [PurchaseController::class, 'approveInvoiceMatch'])
            ->middleware('admin')->name('purchases.invoice-scan.mappings.approve');
        Route::post('/purchases/invoice-scan/mappings/{mapping}/deactivate', [PurchaseController::class, 'deactivateInvoiceMatch'])
            ->middleware('admin')->name('purchases.invoice-scan.mappings.deactivate');
        Route::get('/purchases/invoice-scan/mappings', [PurchaseController::class, 'invoiceMappings'])
            ->middleware('admin')->name('purchases.invoice-scan.mappings.index');
        Route::post('/purchases/invoice-scan/vision', \App\Http\Controllers\InvoiceVisionController::class)
            ->middleware('throttle:6,1')->name('purchases.invoice-scan.vision');
        Route::post('/purchases/invoice-scan/replay', [\App\Http\Controllers\InvoiceVisionController::class, 'replay'])
            ->middleware('throttle:30,1')->name('purchases.invoice-scan.replay');
        Route::post('/purchases/invoice-scan/replay/review',
            [\App\Http\Controllers\InvoiceVisionController::class, 'saveReview'])
            ->middleware('throttle:30,1')->name('purchases.invoice-scan.replay.review');
        Route::get('/purchases/invoices', [PurchaseController::class, 'invoices'])->name('purchases.invoices');
        Route::resource('purchases', PurchaseController::class)->only(['index', 'create', 'store', 'show']);
        Route::resource('purchase-returns', PurchaseReturnController::class)->only(['index', 'create', 'store', 'show'])
            ->parameters(['purchase-returns' => 'purchaseReturn']);

        // Accounts
        Route::delete('/expenses/{entry}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
        Route::post('/expense-categories', [ExpenseController::class, 'storeCategory'])->name('expenses.categories.store');
        Route::post('/expense-categories/{category}/toggle', [ExpenseController::class, 'toggleCategory'])->name('expenses.categories.toggle');
        Route::get('/bank', [BankController::class, 'index'])->name('bank.index');
        Route::post('/bank/accounts', [BankController::class, 'storeAccount'])->name('bank.accounts.store');
        Route::put('/bank/accounts/{account}', [BankController::class, 'updateAccount'])->name('bank.accounts.update');
        Route::post('/bank/transactions', [BankController::class, 'storeTransaction'])->name('bank.transactions.store');
        Route::delete('/bank/transactions/{txn}', [BankController::class, 'destroyTransaction'])->name('bank.transactions.destroy');
        Route::get('/purchases/{purchase}/labels', [PurchaseController::class, 'labels'])->name('purchases.labels');

        Route::resource('suppliers', SupplierController::class)->except(['create', 'edit']);
        Route::post('/suppliers/{supplier}/payment', [SupplierController::class, 'payment'])->name('suppliers.payment');

        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('/sales', [ReportController::class, 'sales'])->name('sales');
            Route::get('/bills', [ReportController::class, 'bills'])->name('bills');
            Route::get('/bills/{sale}', [ReportController::class, 'showBill'])->name('bill');
            Route::post('/bills/{sale}/void', [ReportController::class, 'voidBill'])->name('void');
            Route::get('/products', [ReportController::class, 'products'])->name('products');
            Route::get('/out-of-stock', [ReportController::class, 'outOfStock'])->name('out-of-stock');
            Route::get('/stock-movement', [ReportController::class, 'stockMovement'])->name('stock-movement');
            Route::get('/item-movement', [ReportController::class, 'itemMovement'])->name('item-movement');
            Route::get('/profit', [FinanceReportController::class, 'profit'])->name('profit');
            Route::get('/supplier-outstanding', [FinanceReportController::class, 'supplierOutstanding'])->name('supplier-outstanding');
            Route::get('/price-history', [FinanceReportController::class, 'priceHistory'])->name('price-history');
            Route::get('/supplier-payments', [FinanceReportController::class, 'supplierPayments'])->name('supplier-payments');
            Route::get('/customer-collections', [FinanceReportController::class, 'customerCollections'])->name('customer-collections');
        });

        Route::get('/settings', [SettingController::class, 'index'])->name('settings');
        Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
        Route::post('/settings/branches', [SettingController::class, 'storeBranch'])->name('settings.branches.store');
        Route::put('/settings/branches/{branch}', [SettingController::class, 'updateBranch'])->name('settings.branches.update');
        Route::post('/settings/users', [SettingController::class, 'storeUser'])->name('settings.users.store');
        Route::put('/settings/users/{user}', [SettingController::class, 'updateUser'])->name('settings.users.update');
    });
});
