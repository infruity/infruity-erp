<?php

use App\Http\Middleware\EnsureFeatureEnabled;
use Illuminate\Support\Facades\Route;
use Modules\Transaction\Http\Controllers\WholesaleController;
use Modules\Transaction\Http\Controllers\SortirController;
use Modules\Transaction\Http\Controllers\TransferController;
use Modules\Transaction\Http\Controllers\ProductReceiptController;
use Modules\Master\Http\Controllers\ProductController;
use Modules\Transaction\Http\Controllers\StockOutController;
use Modules\Transaction\Http\Controllers\StockOpnameController;
use Modules\Transaction\Http\Controllers\HppAdjustmentController;
use Modules\Transaction\Http\Controllers\StockOutTypeController;
use Modules\Transaction\Http\Controllers\ProductionController;
use Modules\Transaction\Http\Controllers\ProductionParcelController;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::group(['prefix' => '/', 'middleware' => ['auth']], function () {
    Route::get('product-stock', [ProductController::class, 'get_stock'])->name('product-stock');
    Route::get('product-stock/{id}/show', [ProductController::class, 'show_stock'])->name('product-stock.show');
    Route::get('product-transaction/{id}/show', [ProductController::class, 'show_transaction'])->name('product-transaction.show');
    Route::get('product-stock/available-stock', [ProductController::class, 'get_data_available'])->name('ajax.stock-available');

    Route::resource('wholesale', WholesaleController::class)->names('wholesale')->except(['show', 'store']); // purchases are saved by save-transaction
    Route::get('wholesale/{id}/show', [WholesaleController::class, 'show'])->name('wholesale-show');
    Route::get('wholesale/receive-product/{id}', [WholesaleController::class, 'receive_product'])->name('wholesale.receive-product');
    Route::post('wholesale/save-receive', [WholesaleController::class, 'save_receive'])->name('wholesale-save-receive');
    Route::get('wholesale/show/{id}', [WholesaleController::class, 'show'])->name('wholesale.show');
    Route::post('wholesale/receive/{id}', [WholesaleController::class, 'receive_product'])->name('wholesale.receive_product');
    Route::get('wholesale/process/{id}', [WholesaleController::class, 'receive_process'])->name('wholesale.receive_process');
    Route::get('wholesale/get-product/{id}', [WholesaleController::class, 'get_product'])->name('wholesale.get-product');
    Route::post('wholesale/save-transaction', [WholesaleController::class, 'saveTransaction'])->name('wholesale.save-transaction');
    Route::post('wholesale/update-receive-product/{id}', [WholesaleController::class, 'update_receive_product'])->name('wholesale.update_receive_product');
    Route::post('wholesale/set-selesai/{id}', [WholesaleController::class, 'set_selesai'])->name('wholesale.set_selesai');
    Route::get('wholesale/table-product-data', [WholesaleController::class, 'getProductTableData'])->name('wholsale.product-table-data');

    Route::get('sortir/products', [SortirController::class, 'products'])->name('sortir.products');
    Route::resource('sortir', SortirController::class)->names('sortir')->except('show');
    Route::get('sortir/show/{id}', [SortirController::class, 'show'])->name('sortir.show');
    Route::post('sortir/save-transaction', [SortirController::class, 'saveTransaction'])->name('sortir.save-transaction');

    // Transfer - Pengirim
    Route::prefix('transfer-pengirim')->name('transfer-pengirim.')->group(function () {
        Route::get('/', [TransferController::class, 'index'])->name('index');
        Route::get('create', [TransferController::class, 'create'])->name('create');
        Route::post('store', [TransferController::class, 'store'])->name('store');
        Route::get('edit/{id}', [TransferController::class, 'edit'])->name('edit');
        Route::put('update/{id}', [TransferController::class, 'update'])->name('update');
        Route::delete('delete/{id}', [TransferController::class, 'destroy'])->name('destroy');
        Route::get('show/{id}', [TransferController::class, 'show'])->name('show');
        Route::post('set-selesai/{id}', [TransferController::class, 'set_selesai'])->name('set_selesai');
    });

    // Transfer - Penerima
    Route::prefix('transfer-penerima')->name('transfer-penerima.')->group(function () {
        Route::get('/', [TransferController::class, 'index'])->name('index');
        Route::get('create', [TransferController::class, 'create'])->name('create');
        Route::post('store', [TransferController::class, 'store'])->name('store');
        Route::get('edit/{id}', [TransferController::class, 'edit'])->name('edit');
        Route::put('update/{id}', [TransferController::class, 'update'])->name('update');
        Route::delete('delete/{id}', [TransferController::class, 'destroy'])->name('destroy');
        Route::get('show/{id}', [TransferController::class, 'show'])->name('show');
        Route::post('set-selesai/{id}', [TransferController::class, 'set_selesai'])->name('set_selesai');
    });

    // Transfer - Shared (AJAX)
    Route::get('transfer/products', [TransferController::class, 'products'])->name('transfer.products');
    Route::post('transfer/save-correction', [TransferController::class, 'saveCorrection'])->name('transfer.save-correction');
    Route::post('transfer/save-transaction', [TransferController::class, 'saveTransaction'])->name('transfer.save-transaction');

    Route::resource('product-receipt', ProductReceiptController::class)->names('product-receipt')->except('show');

    // Stok Keluar is not in use: hidden (404) until FEATURE_STOCK_OUT_PAGES is switched on.
    Route::resource('stock-out', StockOutController::class)->names('stock-out')->except('show')->middleware(EnsureFeatureEnabled::class . ':stock_out_pages');

    Route::resource('stock-opname', StockOpnameController::class)->names('stock-opname')->except(['show', 'create']);
    Route::get('stock-opname/{id}/history', [StockOpnameController::class, 'get_history'])->name('stock-opname.history');
    Route::get('stock-opname/{id}/discussion', [StockOpnameController::class, 'get_discussion'])->name('stock-opname.discussion');
    Route::post('stock-opname/{id}/discussion', [StockOpnameController::class, 'post_discussion'])->name('stock-opname.discussion.post');
    Route::post('stock-opname/{id}/finalize', [StockOpnameController::class, 'finalize'])->name('stock-opname.finalize');
    Route::post('stock-opname/{id}/sales-review', [StockOpnameController::class, 'sales_review'])->name('stock-opname.sales-review');
    Route::post('stock-opname/{id}/adjust', [StockOpnameController::class, 'adjust'])->name('stock-opname.adjust');
    Route::get('stock-opname-export', [StockOpnameController::class, 'export'])->name('stock-opname.export');
    Route::get('stock-opname-preview', [StockOpnameController::class, 'preview'])->name('stock-opname.preview');

    Route::middleware(EnsureFeatureEnabled::class . ':hpp_adjustment')->group(function () {
        Route::get('hpp-adjustment', [HppAdjustmentController::class, 'index'])->name('hpp-adjustment.index');
        Route::get('hpp-adjustment/create', [HppAdjustmentController::class, 'create'])->name('hpp-adjustment.create');
        Route::get('hpp-adjustment/product/{id}', [HppAdjustmentController::class, 'product'])->whereNumber('id')->name('hpp-adjustment.product');
        Route::post('hpp-adjustment', [HppAdjustmentController::class, 'store'])->name('hpp-adjustment.store');
        Route::get('hpp-adjustment/{id}/edit', [HppAdjustmentController::class, 'edit'])->whereNumber('id')->name('hpp-adjustment.edit');
        Route::delete('hpp-adjustment/{id}', [HppAdjustmentController::class, 'destroy'])->whereNumber('id')->name('hpp-adjustment.destroy');
        Route::put('hpp-adjustment/{id}', [HppAdjustmentController::class, 'update'])->whereNumber('id')->name('hpp-adjustment.update');
    });

    // Jenis Stok Keluar goes with Stok Keluar: hidden (404) until FEATURE_STOCK_OUT_TYPE_PAGES is switched on.
    Route::resource('stock-out-type', StockOutTypeController::class)->names('stock-out-type')->except('show')->middleware(EnsureFeatureEnabled::class . ':stock_out_type_pages');

    Route::resource('production', ProductionController::class)->names('production')->except(['show', 'update']); // the edit screen saves through store
    Route::post('production/save-completion', [ProductionController::class, 'saveCompletion'])->name('production.save-completion');
    Route::get('production/{id}/detail', [ProductionController::class, 'show'])->name('production.detail');
    Route::get('production/{id}/print', [ProductionController::class, 'printProduction'])->name('production.print');
    Route::get('products/get-receipt', [ProductReceiptController::class, 'getReceipt'])->name('products.get-receipt');
    Route::get('production/get-receipt/{id}', [ProductReceiptController::class, 'get_product'])->name('production.get-receipt');
    Route::get('production/get-recipe-data/{id}', [ProductReceiptController::class, 'getRecipeData'])->name('production.get-recipe-data');
    Route::get('production/get-detail/{id}', [ProductionController::class, 'get_detail_product'])->name('production.get-detail');

    Route::resource('receipt', ProductReceiptController::class)->names('receipt')->except('show');
    Route::post('receipt/save-ajax', [ProductReceiptController::class, 'save_additional_ingredient'])->name('receipt.save-ajax');
    Route::delete('receipt/delete-product/{id}', [ProductReceiptController::class, 'delete_additional_ingredient'])->name('receipt.delete-ajax');
    Route::get('receipt/edit-product/{id}', [ProductReceiptController::class, 'edit_additional_ingredient'])->name('receipt.edit-ajax');
    Route::put('receipt/update-product/{id}', [ProductReceiptController::class, 'update_additional_ingredient'])->name('receipt.update-ajax');

    Route::resource('parcel', ProductionParcelController::class)->names('parcel')->except('show');
    Route::get('parcel/show/{id}', [ProductionParcelController::class, 'show'])->name('parcel.show');
    Route::get('parcel/process/{id}', [ProductionParcelController::class, 'process'])->name('parcel.process');
    Route::get('parcel/get-product/{id}', [ProductionParcelController::class, 'get_product'])->name('parcel.get-product');
    Route::get('parcel/edit-product/{id}', [ProductionParcelController::class, 'edit_product'])->name('parcel.edit-product');
    Route::put('parcel/update-product/{id}', [ProductionParcelController::class, 'update_product'])->name('parcel.update-product');
    Route::post('parcel/save-product', [ProductionParcelController::class, 'save_product'])->name('parcel.save-product');
    Route::delete('parcel/delete-product/{id}', [ProductionParcelController::class, 'delete_product'])->name('parcel.delete_product');
    Route::post('parcel/set-selesai/{id}', [ProductionParcelController::class, 'set_selesai'])->name('parcel.set_selesai');
});

Route::group(['prefix' => '/', 'middleware' => ['auth']], function () {
    Route::get('product-stock/data', [ProductController::class, 'get_data_stock'])->name('product-stock-data');
    Route::get('product-stock-data-show', [ProductController::class, 'get_data_stock_show'])->name('product-stock-data-show');
    Route::get('product-transaction-data', [ProductController::class, 'get_data_transaction'])->name('product-transaction-data');
    Route::get('wholesale/data', [WholesaleController::class, 'get_data'])->name('wholesale-data');
    Route::get('sortir/data', [SortirController::class, 'get_data'])->name('sortir-data');
    Route::get('transfer/data', [TransferController::class, 'get_data'])->name('transfer-data');
    Route::get('stock-out/data', [StockOutController::class, 'get_data'])->name('stock-out.data')->middleware(EnsureFeatureEnabled::class . ':stock_out_pages');
    Route::get('stock-opname/data', [StockOpnameController::class, 'get_data'])->name('stock-opname.data');
    Route::get('stock-out-type/data', [StockOutTypeController::class, 'get_data'])->name('stock-out-type.data')->middleware(EnsureFeatureEnabled::class . ':stock_out_type_pages');
    Route::get('production/data', [ProductionController::class, 'get_data'])->name('production-data');
    Route::get('receipt/data', [ProductReceiptController::class, 'get_data'])->name('receipt-data');
    Route::get('parcel/data', [ProductionParcelController::class, 'get_data'])->name('parcel-data');
});
