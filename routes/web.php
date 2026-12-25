<?php

use App\Http\Controllers\ProposalController;
use App\Http\Controllers\ProposalEmailController;
use App\Http\Controllers\ProposalInvoiceController;
use App\Http\Controllers\ProposalPaymentController;
use App\Http\Controllers\MiniAppController;
use App\Http\Controllers\ProposalImportController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/invoice/{code}', [ProposalInvoiceController::class, 'clientInvoice'])->where('code', '[a-f0-9]{64}')->middleware('throttle:30,1')->name('invoice.client');
Route::get('/invoice/{code}/pdf', [ProposalInvoiceController::class, 'clientInvoicePdf'])->where('code', '[a-f0-9]{64}')->middleware('throttle:15,1')->name('invoice.client.pdf');
Route::view('/', 'estimate');
Route::view('/history', 'estimate');
Route::view('/workspace', 'estimate');
Route::view('/integrations', 'estimate');
Route::view('/today', 'estimate');
Route::view('/telegram-inbox', 'estimate');
Route::view('/mini', 'mini');
Route::view('/reset-password/{token}', 'estimate')->name('password.reset');
Route::view('/p/{token}', 'estimate')->where('token', '[a-f0-9]{64}');
Route::post('/api/import-positions', ProposalImportController::class)->middleware('throttle:20,1');
Route::prefix('api/mini')->controller(MiniAppController::class)->group(function () {
    Route::get('/', 'home')->middleware('throttle:120,1');
    Route::post('/requests', 'create')->middleware('throttle:12,1');
    Route::post('/requests/{thread}/messages', 'followUp')->whereNumber('thread')->middleware('throttle:30,1');
});
Route::prefix('api/telegram')->middleware('auth')->controller(MiniAppController::class)->group(function () {
    Route::get('/inbox', 'inbox');
    Route::get('/status', 'status');
    Route::post('/inbox/{thread}/reply', 'reply')->whereNumber('thread');
});

Route::prefix('api')->controller(ProposalController::class)->group(function () {
    Route::get('/catalog', 'catalog');
    Route::get('/proposals', 'index');
    Route::get('/proposal-tasks', 'tasks');
    Route::get('/proposal-list', 'listing');
    Route::get('/proposal-list/{token}', 'listingDetails')->where('token', '[a-f0-9]{64}');
    Route::get('/projects/{token}', 'projectCard')->where('token', '[a-f0-9]{64}');
    Route::post('/proposals', 'store');
    Route::post('/review', 'review');
    Route::get('/proposals/{token}', 'show')->where('token', '[a-f0-9]{64}');
    Route::get('/proposals/{token}/pdf', 'download')->where('token', '[a-f0-9]{64}');
    Route::get('/proposals/{token}/xlsx', 'spreadsheet')->where('token', '[a-f0-9]{64}');
    Route::post('/proposals/{token}/archive', 'archive')->where('token', '[a-f0-9]{64}');
    Route::post('/bank-receipts/inspect', [ProposalPaymentController::class, 'inspectBankBatch'])->middleware(['auth', 'throttle:30,1']);
    Route::post('/bank-receipts/apply', [ProposalPaymentController::class, 'applyBankBatch'])->middleware(['auth', 'throttle:20,1']);
    Route::middleware('auth')->where(['token' => '[a-f0-9]{64}'])->group(function () {
        Route::post('/proposals/{token}/invoices', [ProposalInvoiceController::class, 'issueInvoice']);
        Route::post('/proposals/{token}/invoices/{invoice}/share', [ProposalInvoiceController::class, 'shareInvoice'])->whereNumber('invoice');
        Route::delete('/proposals/{token}/invoices/{invoice}/share', [ProposalInvoiceController::class, 'revokeInvoiceShare'])->whereNumber('invoice');
        Route::post('/proposals/{token}/invoices/{invoice}/email', \App\Http\Controllers\InvoiceEmailController::class)
            ->whereNumber('invoice')->middleware('throttle:10,1');
        Route::get('/proposals/{token}/invoices/{invoice}', [ProposalInvoiceController::class, 'downloadInvoice'])->whereNumber('invoice');
        Route::post('/proposals/{token}/invoices/{invoice}/cancel', [ProposalInvoiceController::class, 'cancelInvoice'])->whereNumber('invoice');
        Route::post('/proposals/{token}/bank-receipts/inspect', [ProposalPaymentController::class, 'inspectBankReceipts'])->middleware('throttle:30,1');
        Route::post('/proposals/{token}/bank-receipts/apply', [ProposalPaymentController::class, 'applyBankReceipts'])->middleware('throttle:20,1');
    });
    Route::get('/proposals/{token}/invoice-draft', [ProposalInvoiceController::class, 'invoiceDraft'])->where('token', '[a-f0-9]{64}')->middleware('auth');
    Route::get('/proposals/{token}/receipts', [ProposalPaymentController::class, 'receipts'])->where('token', '[a-f0-9]{64}');
    Route::get('/proposals/{token}/provider-payments/{attempt}', [ProposalPaymentController::class, 'providerPaymentStatus'])->where('token', '[a-f0-9]{64}')->whereUuid('attempt')->middleware('throttle:30,1');
    Route::post('/proposals/{token}/provider-payments/{payment}', [ProposalPaymentController::class, 'createProviderPayment'])->where('token', '[a-f0-9]{64}')->whereNumber('payment')->middleware(['auth', 'throttle:10,1']);
    Route::post('/proposals/{token}/provider-payments/{attempt}/sync', [ProposalPaymentController::class, 'syncProviderPayment'])->where('token', '[a-f0-9]{64}')->whereUuid('attempt')->middleware(['auth', 'throttle:20,1']);
    Route::post('/proposals/{token}/contact-task', 'updateContactTask')->where('token', '[a-f0-9]{64}')->middleware('auth');
    Route::post('/proposals/{token}/reconciliation', [ProposalPaymentController::class, 'reconcilePayments'])->where('token', '[a-f0-9]{64}')->middleware('auth');
    Route::post('/proposals/{token}/receipts', [ProposalPaymentController::class, 'storeReceipt'])->where('token', '[a-f0-9]{64}');
    Route::post('/proposals/{token}/receipts/{receipt}/void', [ProposalPaymentController::class, 'voidReceipt'])->where('token', '[a-f0-9]{64}')->whereNumber('receipt');
    Route::post('/proposals/{token}/view', 'recordView')->where('token', '[a-f0-9]{64}')->middleware('throttle:30,1');
    Route::post('/proposals/{token}/email', [ProposalEmailController::class, 'sendEmail'])->where('token', '[a-f0-9]{64}')->middleware(['auth', 'throttle:5,1']);
    Route::post('/proposals/{token}/payment-links/{payment}', [ProposalPaymentController::class, 'savePaymentLink'])->where('token', '[a-f0-9]{64}')->whereNumber('payment')->middleware('auth');
    Route::get('/proposals/{token}/payment-document/{payment}', [ProposalInvoiceController::class, 'paymentDocument'])->where('token', '[a-f0-9]{64}')->whereNumber('payment')->middleware('throttle:15,1');
    Route::post('/proposals/{token}/accept', 'accept')->where('token', '[a-f0-9]{64}');
    Route::post('/proposals/{token}/withdraw', 'withdraw')->where('token', '[a-f0-9]{64}');
    Route::post('/proposals/{token}/changes', 'requestChanges')->where('token', '[a-f0-9]{64}')->middleware('throttle:10,1');
});

Route::get('/api/proposal-insights', \App\Http\Controllers\ProposalInsightsController::class)->middleware(['auth', 'throttle:30,1']);
Route::get('/api/receipt-register.csv', \App\Http\Controllers\ReceiptRegisterController::class)->middleware(['auth', 'throttle:10,1']);
Route::get('/api/payment-exceptions', \App\Http\Controllers\ProposalPaymentExceptionsController::class)->middleware('auth');
Route::get('/api/estimate-operations', \App\Http\Controllers\EstimateOperationsController::class)->middleware('auth');

Route::prefix('api')->controller(WorkspaceController::class)->group(function () {
    Route::get('/session', 'session');
    Route::post('/session/register', 'register')->middleware('throttle:5,1');
    Route::post('/session/login', 'login')->middleware('throttle:10,1');
    Route::post('/session/logout', 'logout');
    Route::post('/session/forgot', 'forgot')->middleware('throttle:5,1');
    Route::post('/session/reset', 'reset')->middleware('throttle:8,1');
    Route::middleware('auth')->where(['kind' => 'drafts|clients|services|templates|contractors|service_sets', 'id' => '[0-9]+'])->group(function () {
        Route::get('/workspace', 'workspace');
        Route::get('/workspace/{kind}', 'records');
        Route::get('/workspace/{kind}/{id}', 'showRecord');
        Route::post('/workspace/{kind}/{id?}', 'save');
        Route::delete('/workspace/{kind}/{id}', 'remove');
    });
});
