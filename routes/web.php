<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AfterSaleController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\BreakController;
use App\Http\Controllers\CallListController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ChatReportController;
use App\Http\Controllers\CodPayoutController;
use App\Http\Controllers\CourierAccountController;
use App\Http\Controllers\CustomerCallController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerImportController;
use App\Http\Controllers\CustomerJourneyController;
use App\Http\Controllers\DeskController;
use App\Http\Controllers\FakeReportController;
use App\Http\Controllers\GoogleDriveController;
use App\Http\Controllers\HandoverController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HoldLimitController;
use App\Http\Controllers\HotlineController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\MarketingController;
use App\Http\Controllers\MetaAdsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationRuleController;
use App\Http\Controllers\OrderActivityController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderExportController;
use App\Http\Controllers\OrderSearchController;
use App\Http\Controllers\OwnDeliveryController;
use App\Http\Controllers\OrderSettingsController;
use App\Http\Controllers\PackagingController;
use App\Http\Controllers\PackerReportController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PointsController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\ReturnReportController;
use App\Http\Controllers\RiderCallController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesReportController;
use App\Http\Controllers\ScorecardController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TelegramController;
use App\Http\Controllers\TrackingSettingsController;
use App\Http\Controllers\UpsellReportController;
use App\Http\Controllers\UsdLotController;
use App\Http\Controllers\UserAccessController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VerificationRuleController;
use App\Http\Controllers\ViewportLogController;
use App\Http\Controllers\Webhooks\SteadfastWebhookController;
use App\Http\Controllers\Webhooks\WooCommerceWebhookController;
use App\Http\Controllers\WebsiteApiController;
use App\Http\Controllers\WebsiteStatusController;
use App\Http\Controllers\WorkTimeController;
use App\Models\User;
use App\Services\Calls\CallProof;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Called by other systems (no login; each verifies its own signature).
Route::post('/webhooks/woocommerce', WooCommerceWebhookController::class)->middleware('throttle:120,1')->name('webhooks.woocommerce');
Route::post('/webhooks/steadfast', SteadfastWebhookController::class)->middleware('throttle:300,1')->name('webhooks.steadfast');
Route::post('/webhooks/telegram', [TelegramController::class, 'webhook'])->middleware('throttle:300,1')->name('webhooks.telegram');

// Telegram Mini App (signs in with Telegram's signed initData, not a session).
Route::get('/tg/app', [TelegramController::class, 'app'])->name('tg.app');
Route::post('/tg/app/data', [TelegramController::class, 'appData'])->middleware('throttle:60,1')->name('tg.app.data');
Route::post('/tg/app/report', [TelegramController::class, 'appReport'])->middleware('throttle:60,1')->name('tg.app.report');

// Public, no sign-in: Google asks for both before the Drive connection can be published.
Route::view('/privacy', 'legal', ['page' => 'privacy'])->name('legal.privacy');
Route::view('/terms', 'legal', ['page' => 'terms'])->name('legal.terms');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);

    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:6,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:6,1')->name('password.update');
});

Route::middleware('auth')->group(function () {
    Route::get('/', [LoginController::class, 'home'])->name('home');
    Route::get('/dashboard', [ReportController::class, 'dashboard'])->name('dashboard');
    Route::get('/kpi', [ReportController::class, 'kpi'])->name('kpi.index'); // own numbers for everyone; kpi.view sees the team
    Route::get('/analysis', [ReportController::class, 'analysis'])->middleware('can:analysis.view')->name('analysis.index');
    Route::middleware('can:analysis.view')->controller(SalesReportController::class)->group(function () {
        Route::get('/sales-report', 'index')->name('sales-report.index');
        Route::get('/sales-report/orders', 'orders')->name('sales-report.orders');
        Route::get('/sales-report/print', 'print')->name('sales-report.print');
        Route::get('/sales-report/excel', 'excel')->name('sales-report.excel');
        Route::get('/sales-report/daily-sheet', 'dailySheet')->name('sales-report.daily-sheet');
    });
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Google Authenticator: set up once, then a code once per device every 7 days (EnsureTwoFactor, owner 2026-12-02).
    Route::get('/two-factor/setup', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
    Route::post('/two-factor/setup', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('two-factor.confirm');
    Route::get('/two-factor', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorController::class, 'verify'])->middleware('throttle:10,1')->name('two-factor.verify');
    Route::post('/users/{user}/reset-two-factor', [TwoFactorController::class, 'reset'])->whereNumber('user')->middleware('can:staff.edit')->name('users.reset-two-factor');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    Route::post('/locations/bulk', [LocationController::class, 'bulk'])->middleware('can:locations.edit')->name('locations.bulk');
    Route::resource('locations', LocationController::class)->except('show')
        ->middlewareFor('index', 'can:locations.view')
        ->middlewareFor(['create', 'store'], 'can:locations.create')
        ->middlewareFor(['edit', 'update'], 'can:locations.edit')
        ->middlewareFor('destroy', 'can:locations.delete');

    // Catalog. Static paths before the resource so they are not read as {product}.
    Route::get('/products/search', [ProductController::class, 'search'])->middleware('can:products.view')->name('products.search');
    Route::get('/products/stock', [StockController::class, 'index'])->middleware('can:products.view')->name('products.stock');
    Route::get('/products/stock/{variant}/history', [StockController::class, 'history'])->whereNumber('variant')->middleware('can:products.view')->name('products.stock.history');
    Route::post('/products/stock/cancel-request', [StockController::class, 'cancelRequest'])->middleware('can:products.view')->name('products.stock.cancel-request');
    Route::post('/products/stock/{variant}', [StockController::class, 'count'])->whereNumber('variant')->middleware('can:products.availability')->name('products.stock.count');
    Route::get('/products/availability', [AvailabilityController::class, 'index'])->middleware('can:products.availability')->name('products.availability');
    Route::post('/products/availability', [AvailabilityController::class, 'update'])->middleware('can:products.availability')->name('products.availability.update');
    Route::middleware('can:products.create')->group(function () {
        Route::get('/products/import', [ProductImportController::class, 'index'])->name('products.import');
        Route::post('/products/import', [ProductImportController::class, 'store'])->name('products.import.store');
        Route::get('/products/import/{import}', [ProductImportController::class, 'show'])->whereNumber('import')->name('products.import.show');
        Route::post('/products/import/{import}/step', [ProductImportController::class, 'step'])->whereNumber('import')->name('products.import.step');
    });
    Route::resource('products', ProductController::class)->except('show')
        ->middlewareFor('index', 'can:products.view')
        ->middlewareFor(['create', 'store'], 'can:products.create')
        ->middlewareFor(['edit', 'update'], 'can:products.edit')
        ->middlewareFor('destroy', 'can:products.delete');
    Route::resource('categories', CategoryController::class)->only(['index', 'store', 'update', 'destroy'])
        ->middleware('can:products.edit');

    // Orders
    Route::get('/orders/delivery-charge', [OrderController::class, 'deliveryCharge'])->middleware('can:orders.create')->name('orders.delivery-charge');
    Route::get('/orders', [OrderController::class, 'index'])->middleware('can:orders.view')->name('orders.index');
    Route::get('/orders/export/count', [OrderExportController::class, 'count'])->middleware('can:orders.export')->name('orders.export.count');
    Route::get('/orders/export/excel', [OrderExportController::class, 'excel'])->middleware('can:orders.export')->name('orders.export.excel');
    Route::get('/orders/export/print', [OrderExportController::class, 'print'])->middleware('can:orders.export')->name('orders.export.print');
    Route::post('/orders/{order}/website-status', WebsiteStatusController::class)->whereNumber('order')->middleware('can:orders.edit')->name('orders.website-status');
    Route::post('/orders/sync-website', [OrderController::class, 'syncWebsite'])->middleware('can:orders.reassign')->name('orders.sync-website');
    // Order management desk (moderators). New orders are only ever given by Take next.
    Route::get('/desk', [DeskController::class, 'index'])->middleware('can:orders.edit')->name('desk.index');
    Route::post('/desk/hold-limit', [HoldLimitController::class, 'ask'])->middleware(['can:orders.edit', 'throttle:10,1'])->name('hold-limits.ask');
    Route::get('/upsell', UpsellReportController::class)->middleware('can:orders.edit')->name('upsell.index');
    Route::get('/hold-limits', [HoldLimitController::class, 'index'])->middleware('can:orders.approve')->name('hold-limits.index');
    Route::post('/hold-limits/{id}', [HoldLimitController::class, 'decide'])->whereNumber('id')->middleware('can:orders.approve')->name('hold-limits.decide');
    // Report as fake (owner 2026-12-04): a moderator reports, a manager or owner decides (FakeReportController).
    Route::post('/desk/orders/{order}/fake', [FakeReportController::class, 'ask'])->middleware(['can:orders.edit', 'throttle:10,1'])->name('fake-reports.ask');
    Route::get('/fake-reports', [FakeReportController::class, 'index'])->middleware('can:orders.approve')->name('fake-reports.index');
    Route::post('/fake-reports/{id}', [FakeReportController::class, 'decide'])->whereNumber('id')->middleware('can:orders.approve')->name('fake-reports.decide');
    Route::post('/orders/{order}/after-sale', [AfterSaleController::class, 'ask'])->whereNumber('order')->middleware(['can:orders.edit', 'throttle:10,1'])->name('after-sales.ask');
    Route::get('/exchange-refund', [AfterSaleController::class, 'index'])->middleware('can:orders.approve')->name('after-sales.index');
    Route::post('/exchange-refund/{id}', [AfterSaleController::class, 'decide'])->whereNumber('id')->middleware('can:orders.approve')->name('after-sales.decide');
    Route::post('/exchange-refund/{id}/received', [AfterSaleController::class, 'receive'])->whereNumber('id')->middleware('can:orders.approve')->name('after-sales.receive');
    Route::post('/desk/next', [DeskController::class, 'takeNext'])->middleware('can:orders.take')->name('desk.next');
    Route::get('/desk/notice/{order}', [DeskController::class, 'fromNotice'])->whereNumber('order')->name('desk.notice');
    Route::get('/desk/pulse', [DeskController::class, 'pulse'])->middleware('can:orders.take')->name('desk.pulse');
    Route::post('/desk/{order}/act', [DeskController::class, 'act'])->middleware('can:orders.edit')->name('desk.act');
    Route::post('/desk/stock-arrived/{product}', [DeskController::class, 'stockArrived'])->whereNumber('product')->middleware('can:orders.approve')->name('desk.stock-arrived');
    Route::post('/desk/{order}/extend', [DeskController::class, 'extend'])->middleware('can:orders.edit')->name('desk.extend');

    Route::get('/desk/control', [TeamController::class, 'control'])->middleware('can:orders.reassign')->name('desk.control');
    Route::get('/desk/control/list', [TeamController::class, 'controlList'])->middleware('can:orders.reassign')->name('desk.control.list');
    Route::get('/orders/activity', [OrderActivityController::class, 'index'])->middleware('can:orders.reassign')->name('orders.activity');
    Route::get('/chat-report', [ChatReportController::class, 'index'])->middleware('can:orders.reassign')->name('chat-report.index');
    Route::get('/riders-report', [RiderCallController::class, 'report'])->middleware('can:orders.reassign')->name('riders-report.index');
    Route::get('/rider-calls/find', [RiderCallController::class, 'find'])->middleware('can:rider-calls')->name('rider-calls.find');
    Route::post('/rider-calls', [RiderCallController::class, 'store'])->middleware('can:rider-calls')->name('rider-calls.store');
    Route::get('/customer-calls/find', [CustomerCallController::class, 'find'])->name('customer-calls.find');
    Route::get('/customer-calls/live', [CustomerCallController::class, 'live'])->name('customer-calls.live');
    Route::post('/customer-calls/incoming', [CustomerCallController::class, 'incoming'])->name('customer-calls.incoming');
    Route::get('/calls-report', [CustomerCallController::class, 'report'])->middleware('can:orders.reassign')->name('calls-report.index');
    Route::post('/customer-calls', [CustomerCallController::class, 'start'])->middleware('can:orders.edit')->name('customer-calls.start');
    Route::patch('/customer-calls/{call}', [CustomerCallController::class, 'finish'])->whereNumber('call')->middleware('can:orders.edit')->name('customer-calls.finish');
    Route::get('/returns-report', [ReturnReportController::class, 'index'])->middleware('can:orders.reassign')->name('returns-report.index');
    Route::post('/returns/{order}/reason', [ReturnReportController::class, 'reason'])->middleware('can:orders.edit')->name('returns.reason');
    Route::get('/packers-report', [PackerReportController::class, 'index'])->middleware('can:packaging.manage')->name('packers-report.index');
    Route::get('/scorecard', [ScorecardController::class, 'index'])->middleware('can:orders.reassign')->name('scorecard.index');
    Route::post('/scorecard/close', [ScorecardController::class, 'close'])->middleware('can:staff.edit')->name('scorecard.close');
    Route::post('/scorecard/{user}/bonus', [ScorecardController::class, 'bonus'])->whereNumber('user')->middleware('can:staff.edit')->name('scorecard.bonus');
    Route::get('/work-time', [WorkTimeController::class, 'index'])->middleware('can:orders.reassign')->name('work-time.index');
    Route::get('/attendance', [TeamController::class, 'attendance'])->middleware('can:attendance.view')->name('attendance.index');
    Route::middleware('can:attendance.edit')->group(function () {
        Route::post('/attendance/breaks/{break}', [TeamController::class, 'correctBreak'])->whereNumber('break')->name('attendance.breaks.correct');
        Route::post('/attendance/days/{day}/extra', [TeamController::class, 'approveExtra'])->whereNumber('day')->name('attendance.extra');
    });
    Route::post('/users/{user}/schedule', [TeamController::class, 'schedule'])->middleware('can:staff.edit')->name('users.schedule');
    Route::post('/kpi/targets', [TeamController::class, 'targets'])->middleware('can:settings.edit')->name('kpi.targets');

    // Breaks: everyone.
    Route::get('/breaks/reasons', [BreakController::class, 'reasons'])->name('breaks.reasons');
    Route::post('/breaks', [BreakController::class, 'start'])->name('breaks.start');
    Route::post('/breaks/end', [BreakController::class, 'end'])->name('breaks.end');
    // Chat mode: everyone with a chat channel (checked in ChatService).
    Route::get('/chat', [ChatController::class, 'state'])->name('chat.state');
    Route::post('/chat/start', [ChatController::class, 'start'])->name('chat.start');
    Route::post('/chat/stop', [ChatController::class, 'stop'])->name('chat.stop');
    Route::post('/chat/events', [ChatController::class, 'record'])->name('chat.record');

    Route::get('/orders/create', [OrderController::class, 'create'])->middleware('can:orders.create')->name('orders.create');
    Route::post('/orders', [OrderController::class, 'store'])->middleware('can:orders.create')->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->middleware('can:orders.view')->name('orders.show');
    Route::post('/orders/{order}/transition', [OrderController::class, 'transition'])->middleware('can:orders.view')->name('orders.transition');
    Route::post('/orders/{order}/notes', [OrderController::class, 'note'])->middleware('can:orders.view')->name('orders.notes');
    Route::post('/orders/{order}/presence', [OrderController::class, 'presence'])->middleware('can:orders.view')->name('orders.presence');
    Route::post('/orders/{order}/cod-updated', [OrderController::class, 'codUpdated'])->middleware('can:orders.edit')->name('orders.cod-updated');
    Route::post('/orders/{order}/courier-cancelled', [OrderController::class, 'courierCancelled'])->middleware('can:orders.edit')->name('orders.courier-cancelled');
    Route::post('/orders/{order}/return-ask', [OrderController::class, 'returnAsk'])->middleware('can:orders.edit')->name('orders.return-ask');
    Route::post('/orders/{order}/courier-told', [OrderController::class, 'courierTold'])->middleware('can:orders.approve')->name('orders.courier-told');
    Route::post('/orders/{order}/take-back', [OrderController::class, 'takeBack'])->middleware('can:orders.edit')->name('orders.take-back');
    // Own delivery (owner 2026-12-23): our own rider takes the order, not the courier. Managers for every order, moderators for the orders they hold.
    Route::middleware('can:orders.own_delivery')->group(function () {
        Route::post('/orders/{order}/delivery-by', [OwnDeliveryController::class, 'choose'])->name('orders.delivery-by');
        Route::get('/own-delivery', [OwnDeliveryController::class, 'index'])->name('own-delivery.index');
        Route::post('/own-delivery/give', [OwnDeliveryController::class, 'give'])->name('own-delivery.give');
        Route::post('/own-delivery/{order}/finish', [OwnDeliveryController::class, 'finish'])->name('own-delivery.finish');
        Route::post('/own-delivery/{order}/undo', [OwnDeliveryController::class, 'undo'])->name('own-delivery.undo');
    });
    Route::get('/orders/{order}/edit', [OrderController::class, 'edit'])->middleware('can:orders.edit')->name('orders.edit');
    Route::post('/orders/{order}/amend', [OrderController::class, 'amend'])->middleware('can:orders.edit')->name('orders.amend');
    Route::post('/orders/{order}/merge', [OrderController::class, 'merge'])->middleware('can:orders.edit')->name('orders.merge');
    Route::post('/orders/{order}/courier-mismatch', [OrderController::class, 'clearCourierMismatch'])->middleware('can:orders.approve')->name('orders.courier-mismatch.clear');
    Route::post('/orders/{order}/amendments/{amendment}', [OrderController::class, 'decideAmendment'])->whereNumber('amendment')->middleware('can:orders.approve')->name('orders.amendments.decide');
    Route::post('/orders/{order}/reassign', [OrderController::class, 'reassign'])->middleware('can:orders.reassign')->name('orders.reassign');
    Route::post('/orders/{order}/payments/{payment}', [OrderController::class, 'verifyPayment'])->whereNumber('payment')->name('orders.payments.verify');
    Route::post('/orders/{order}/payments', [OrderController::class, 'storePayment'])->middleware('can:orders.edit')->name('orders.payments.store');
    Route::post('/orders/{order}/advance-date', [OrderController::class, 'advanceWillPayBy'])->middleware('can:orders.edit')->name('orders.advance-date');
    Route::post('/orders/{order}/advance-waiver', [OrderController::class, 'askWaiver'])->middleware('can:orders.edit')->name('orders.advance-waiver');
    Route::post('/orders/{order}/advance-waiver/self', [OrderController::class, 'selfWaiver'])->middleware('can:orders.edit')->name('orders.advance-waiver.self');
    Route::post('/orders/{order}/advance-waiver/decide', [OrderController::class, 'decideWaiver'])->middleware('can:orders.approve')->name('orders.advance-waiver.decide');
    Route::post('/orders/{order}/block', [OrderController::class, 'block'])->middleware('can:orders.approve')->name('orders.block');
    Route::get('/orders/{order}/block-info', [OrderController::class, 'blockInfo'])->middleware('can:orders.approve')->name('orders.block-info');
    Route::post('/orders/{order}/unblock', [OrderController::class, 'unblock'])->middleware('can:orders.approve')->name('orders.unblock');
    Route::post('/orders/{order}/stock-waiver', [OrderController::class, 'askStockWaiver'])->middleware('can:orders.edit')->name('orders.stock-waiver');
    Route::post('/orders/{order}/split', [OrderController::class, 'split'])->middleware('can:orders.edit')->name('orders.split');
    Route::post('/orders/{order}/stock-waiver/decide', [OrderController::class, 'decideStockWaiver'])->middleware('can:orders.approve')->name('orders.stock-waiver.decide');
    Route::get('/order-search', [OrderSearchController::class, 'index'])->name('orders.search'); // every staff member

    // Call lists: managers make and give them; callers work the ones given to them.
    Route::controller(CallListController::class)->group(function () {
        Route::middleware('can:calls.manage')->group(function () {
            Route::get('/call-lists', 'index')->name('calls.lists');
            Route::get('/call-lists/create', 'create')->name('calls.lists.create');
            Route::post('/call-lists', 'store')->name('calls.lists.store');
            Route::get('/call-lists/{list}', 'show')->whereNumber('list')->name('calls.lists.show');
            Route::get('/call-lists/{list}/items/{item}', 'item')->whereNumber(['list', 'item'])->name('calls.lists.item');
            Route::get('/call-lists/{list}/excel', 'exportExcel')->whereNumber('list')->name('calls.lists.excel');
            Route::get('/call-lists/{list}/print', 'exportPrint')->whereNumber('list')->name('calls.lists.print');
            Route::put('/call-lists/{list}', 'update')->whereNumber('list')->name('calls.lists.update');
        });
        Route::middleware('can:calls.work')->group(function () {
            Route::get('/my-calls', 'mine')->name('calls.mine');
            Route::get('/my-calls/history', 'myHistory')->name('calls.history');
            Route::get('/my-calls/numbers/{item}', 'myItem')->whereNumber('item')->name('calls.mine.item');
            Route::get('/my-calls/{list}', 'work')->whereNumber('list')->name('calls.work');
            Route::post('/my-calls/{list}/{item}', 'record')->whereNumber(['list', 'item'])->name('calls.record');
            Route::post('/my-calls/{list}/{item}/skip', 'skip')->whereNumber(['list', 'item'])->name('calls.skip');
            Route::post('/my-calls/{list}/{item}/touch', 'touch')->whereNumber(['list', 'item'])->name('calls.touch');
        });
    });
    Route::get('/call-proof/{call}', [CallListController::class, 'proof'])->whereNumber('call')->name('calls.proof');
    Route::get('/rider-call-proof/{call}', fn (Request $request, int $call) => app(CallProof::class)->response('rider_calls', $call, $request->user()))
        ->whereNumber('call')->name('rider-calls.proof');
    Route::get('/journey', [CustomerJourneyController::class, 'index'])->middleware('can:customers.view')->name('journey.index');
    Route::get('/journey/{customer}', [CustomerJourneyController::class, 'show'])->middleware('can:customers.view')->withTrashed()->name('journey.show');
    Route::get('/payments', [PaymentController::class, 'index'])->name('payments.index');
    Route::post('/payments/decide', [PaymentController::class, 'decide'])->name('payments.decide');
    Route::get('/payments/cod', [CodPayoutController::class, 'index'])->name('cod.index');
    Route::post('/payments/cod', [CodPayoutController::class, 'upload'])->name('cod.upload');
    Route::get('/payments/refunds', [RefundController::class, 'index'])->name('refunds.index');
    Route::post('/payments/refunds/{order}/refund', [RefundController::class, 'refund'])->name('refunds.refund');
    Route::post('/payments/refunds/{order}/credit', [RefundController::class, 'credit'])->name('refunds.credit');

    // Courier desk
    Route::get('/shipping', [ShippingController::class, 'index'])->middleware('can:shipping.view')->name('shipping.index');
    Route::post('/shipping/book', [ShippingController::class, 'book'])->middleware('can:shipping.create')->name('shipping.book');
    Route::get('/shipping/labels', [ShippingController::class, 'labels'])->middleware('can:shipping.view')->name('shipping.labels');
    Route::post('/shipping/resync', [ShippingController::class, 'resync'])->name('shipping.resync'); // booking or Parcel status people (checked inside)
    Route::post('/shipping/{order}/reprint', [ShippingController::class, 'reprint'])->middleware('can:shipping.create')->name('shipping.reprint');

    // Packaging and handover
    // The module used to live at /packing: old bookmarks and notification links still land.
    Route::get('/packing/{rest?}', fn (?string $rest = null) => redirect('/packaging'.($rest ? '/'.$rest : '')))->where('rest', '.*');
    Route::middleware('can:packaging.view')->group(function () {
        Route::get('/packaging', [PackagingController::class, 'index'])->name('packaging.index');
        // GET only: Route::redirect answers every verb and, once routes are cached, swallowed the scan POST below.
        Route::get('/packaging/scan', fn () => redirect('/packaging'))->name('packaging.scan');
        Route::get('/packaging/labels', [PackagingController::class, 'labels'])->name('packaging.labels');
        Route::get('/packaging/sheet', [PackagingController::class, 'sheet'])->name('packaging.sheet');
        Route::get('/packaging/pulse', [PackagingController::class, 'pulse'])->name('packaging.pulse');
        Route::get('/packaging/orders/{order}', [PackagingController::class, 'preview'])->name('packaging.preview');
        Route::get('/packaging/batches/{batch}', [PackagingController::class, 'batch'])->whereNumber('batch')->name('packaging.batch');
        Route::get('/packaging/batches/{batch}/list', [PackagingController::class, 'batchList'])->whereNumber('batch')->name('packaging.batch-list');
        Route::view('/packaging/printer-test', 'packaging.printer-test')->name('packaging.printer-test');
        Route::post('/packaging/report', [PackagingController::class, 'report'])->name('packaging.report');
        Route::get('/packaging/issues', [PackagingController::class, 'issues'])->name('packaging.issues');
        Route::get('/returns', [ReturnController::class, 'index'])->name('returns.index');
        // Reprint labels: the packers, and the packaging managers to look back and reprint (checked inside).
        Route::get('/packaging/print-station', [PackagingController::class, 'printStation'])->name('packaging.print-station');
        Route::post('/packaging/print-station/batch', [PackagingController::class, 'stationBatch'])->name('packaging.station-batch');
        Route::post('/packaging/print-station/label', [PackagingController::class, 'stationLabel'])->name('packaging.station-label');
        Route::post('/packaging/issues/{report}', [PackagingController::class, 'resolve'])->whereNumber('report')->name('packaging.issues.resolve');
        Route::get('/handover', [HandoverController::class, 'index'])->name('handover.index');
        Route::get('/handover/{session}', [HandoverController::class, 'show'])->whereNumber('session')->name('handover.show');
        Route::get('/handover/{session}/manifest', [HandoverController::class, 'manifest'])->whereNumber('session')->name('handover.manifest');
        Route::get('/handover/{session}/excel', [OrderExportController::class, 'handoverExcel'])->whereNumber('session')->name('handover.excel');
        Route::get('/handover/{session}/print', [OrderExportController::class, 'handoverPrint'])->whereNumber('session')->name('handover.print');
    });
    Route::post('/packaging/shift', [PackagingController::class, 'shift'])->middleware('can:packaging.manage')->name('packaging.shift');
    Route::post('/packaging/pause', [PackagingController::class, 'pause'])->name('packaging.pause'); // managers (checked inside)
    Route::post('/packaging/orders/{order}/resume-held', [PackagingController::class, 'resumeHeld'])->middleware('can:orders.approve')->name('packaging.resume-held');
    Route::middleware('can:packaging.create')->group(function () {
        Route::post('/packaging/scan', [PackagingController::class, 'scan'])->name('packaging.scan.post');
        Route::post('/returns/find', [ReturnController::class, 'find'])->name('returns.find');
        Route::post('/returns/receive-many', [ReturnController::class, 'receiveMany'])->name('returns.receive-many');
        Route::post('/returns/{order}', [ReturnController::class, 'receive'])->name('returns.receive');
        Route::post('/packaging/orders/{order}/pack', [PackagingController::class, 'pack'])->name('packaging.pack');
        Route::post('/packaging/orders/{order}/hold', [PackagingController::class, 'hold'])->name('packaging.hold');
        Route::post('/packaging/orders/{order}/brought', [PackagingController::class, 'brought'])->name('packaging.brought');
        Route::post('/packaging/orders/{order}/unpacked', [PackagingController::class, 'unpacked'])->name('packaging.unpacked');
        Route::get('/packaging/undo-pack-history', [PackagingController::class, 'unpackedHistory'])->name('packaging.undo-history');
        Route::post('/packaging/release', [PackagingController::class, 'release'])->name('packaging.release');
        Route::post('/packaging/batches/next', [PackagingController::class, 'nextBatch'])->name('packaging.next-batch');
        Route::post('/packaging/batches/{batch}/printed', [PackagingController::class, 'batchPrinted'])->whereNumber('batch')->name('packaging.batch-printed');
        Route::post('/packaging/orders/{order}/mark/{mark}', [PackagingController::class, 'mark'])->whereIn('mark', ['packed', 'label'])->name('packaging.mark');
        Route::post('/packaging/orders/{order}/undo-ask', [PackagingController::class, 'undoAsk'])->name('packaging.undo-ask');
        Route::post('/packaging/orders/{order}/done', [PackagingController::class, 'markDone'])->name('packaging.mark-done');
        Route::post('/packaging/undo/{undo}', [PackagingController::class, 'undoDecide'])->whereNumber('undo')->name('packaging.undo-decide');
        Route::post('/packaging/orders/{order}/undo', [PackagingController::class, 'undoNow'])->name('packaging.undo-now');
        Route::post('/packaging/batches/{batch}/picked', [PackagingController::class, 'picked'])->whereNumber('batch')->name('packaging.picked');
        Route::post('/packaging/batches/{batch}/done', [PackagingController::class, 'done'])->whereNumber('batch')->name('packaging.done');
        Route::post('/handover', [HandoverController::class, 'start'])->name('handover.start');
        Route::post('/handover/own', [HandoverController::class, 'own'])->name('handover.own');
        Route::post('/handover/{session}/scan', [HandoverController::class, 'scan'])->whereNumber('session')->name('handover.scan');
        Route::post('/handover/{session}/manual', [HandoverController::class, 'manual'])->whereNumber('session')->name('handover.manual');
        Route::post('/handover/{session}/rider', [HandoverController::class, 'rider'])->whereNumber('session')->name('handover.rider');
        Route::post('/handover/{session}/close', [HandoverController::class, 'close'])->whereNumber('session')->name('handover.close');
    });

    // Rider hotline and delivery issues
    Route::get('/hotline', [HotlineController::class, 'index'])->middleware('can:hotline.view')->name('hotline.index');
    Route::post('/hotline/{order}/solved', [HotlineController::class, 'solved'])->middleware('can:hotline.view')->name('hotline.solved');
    Route::post('/hotline/{order}/issue', [HotlineController::class, 'openIssue'])->middleware('can:hotline.create')->name('hotline.issue');
    Route::get('/issues', [HotlineController::class, 'issues'])->middleware('can:orders.view')->name('issues.index');
    Route::post('/issues/{issue}/resolve', [HotlineController::class, 'resolve'])->whereNumber('issue')->middleware('can:orders.view')->name('issues.resolve');

    // Customers
    Route::middleware('can:customers.import')->controller(CustomerImportController::class)->group(function () {
        Route::get('/customers/history', 'index')->name('customers.history');
        Route::post('/customers/history', 'store')->name('customers.history.store');
        Route::get('/customers/history/sample', 'sample')->name('customers.history.sample');
        Route::get('/customers/history/{import}', 'show')->whereNumber('import')->name('customers.history.show');
        Route::post('/customers/history/{import}/undo', 'undo')->whereNumber('import')->name('customers.history.undo');
        Route::post('/customers/history/{import}/rows/{index}', 'fixRow')->whereNumber(['import', 'index'])->name('customers.history.fix');
        Route::delete('/customers/history/{import}/rows/{index}', 'deleteRow')->whereNumber(['import', 'index'])->name('customers.history.drop');
        Route::post('/customers/history/{import}/rows/delete', 'deleteRows')->whereNumber('import')->name('customers.history.drop-many');
        Route::post('/customers/history/{import}/orders/{past}', 'editOrder')->whereNumber(['import', 'past'])->name('customers.history.order');
        Route::post('/customers/history/{import}/orders/delete', 'deleteOrders')->whereNumber('import')->name('customers.history.orders-delete');
    });
    Route::get('/customers/lookup', [CustomerController::class, 'lookup'])->middleware('can:customers.view')->name('customers.lookup');
    Route::get('/customers/steadfast', [CustomerController::class, 'steadfast'])->middleware('can:customers.view')->name('customers.steadfast');
    Route::post('/customers/{customer}/merge', [CustomerController::class, 'merge'])->middleware('can:orders.approve')->name('customers.merge');
    Route::post('/customers/{customer}/fraud-check', [CustomerController::class, 'fraudCheck'])->middleware('can:customers.view')->name('customers.fraud-check');
    Route::resource('customers', CustomerController::class)->except('destroy')
        ->middlewareFor(['index', 'show'], 'can:customers.view')
        ->middlewareFor(['create', 'store'], 'can:customers.create')
        ->middlewareFor(['edit', 'update'], 'can:customers.edit');

    Route::resource('users', UserController::class)->except(['show', 'destroy'])
        ->middlewareFor('index', 'can:staff.view')
        ->middlewareFor(['create', 'store'], 'can:staff.create')
        ->middlewareFor(['edit', 'update'], 'can:staff.edit');
    // Deactivate/activate is the "delete" action for staff (they are never deleted).
    Route::get('/users/{user}/work', [UserController::class, 'work'])->middleware('can:staff.delete')->name('users.work');
    Route::patch('/users/{user}/status', [UserController::class, 'toggleStatus'])
        ->middleware('can:staff.delete')->name('users.status');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/count', [NotificationController::class, 'count'])->name('notifications.count');
    Route::post('/viewport-log', ViewportLogController::class)->middleware('throttle:40,1')->name('viewport.log');
    Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('/notifications/{id}/open', [NotificationController::class, 'open'])->whereNumber('id')->name('notifications.open');

    Route::get('/settings', [SettingsController::class, 'edit'])->middleware('can:settings.view')->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->middleware('can:settings.edit')->name('settings.update');

    Route::get('/settings/verification', [VerificationRuleController::class, 'index'])->middleware('can:settings.view')->name('settings.verification');
    Route::post('/settings/verification/test', [VerificationRuleController::class, 'test'])->middleware('can:settings.view')->name('settings.verification.test');
    Route::middleware('can:settings.edit')->group(function () {
        Route::post('/settings/verification', [VerificationRuleController::class, 'store'])->name('settings.verification.store');
        Route::post('/settings/verification/{rule}/toggle', [VerificationRuleController::class, 'toggle'])->whereNumber('rule')->name('settings.verification.toggle');
        Route::put('/settings/verification/{rule}', [VerificationRuleController::class, 'update'])->whereNumber('rule')->name('settings.verification.update');
        Route::delete('/settings/verification/{rule}', [VerificationRuleController::class, 'destroy'])->whereNumber('rule')->name('settings.verification.destroy');
    });
    Route::post('/orders/{order}/verify', [VerificationRuleController::class, 'rerun'])->middleware('can:orders.edit')->name('orders.verify');

    Route::get('/settings/tracking', [TrackingSettingsController::class, 'index'])->middleware('can:settings.view')->name('settings.tracking');
    Route::put('/settings/tracking/{event}', [TrackingSettingsController::class, 'update'])->whereNumber('event')->middleware('can:settings.edit')->name('settings.tracking.update');

    Route::get('/settings/chat-channels', [ChatController::class, 'index'])->middleware('can:settings.view')->name('settings.chat-channels');
    Route::post('/settings/chat-channels/{channel}/people', [ChatController::class, 'people'])->whereNumber('channel')->middleware('can:staff.edit')->name('settings.chat-channels.people');
    Route::post('/settings/chat-channels/{channel?}', [ChatController::class, 'save'])->whereNumber('channel')->middleware('can:settings.edit')->name('settings.chat-channels.save');
    Route::get('/settings/charges', [OrderSettingsController::class, 'charges'])->middleware('can:settings.view')->name('settings.charges');
    Route::get('/settings/reasons', [OrderSettingsController::class, 'reasons'])->middleware('can:settings.view')->name('settings.reasons');
    Route::middleware('can:settings.edit')->group(function () {
        Route::post('/settings/charges/mode', [OrderSettingsController::class, 'chargeMode'])->name('settings.charges.mode');
        Route::post('/settings/charges/zones', [OrderSettingsController::class, 'storeZone'])->name('settings.charges.zones.store');
        Route::post('/settings/charges/rules', [OrderSettingsController::class, 'storeRule'])->name('settings.charges.rules.store');
        Route::put('/settings/charges/zones/{zone}', [OrderSettingsController::class, 'updateZone'])->whereNumber('zone')->name('settings.charges.zones.update');
        Route::put('/settings/charges/rules/{rule}', [OrderSettingsController::class, 'updateRule'])->whereNumber('rule')->name('settings.charges.rules.update');
        Route::delete('/settings/charges/rules/{rule}', [OrderSettingsController::class, 'destroyRule'])->whereNumber('rule')->name('settings.charges.rules.destroy');
        Route::put('/settings/reasons/{reason}', [OrderSettingsController::class, 'updateReason'])->whereNumber('reason')->name('settings.reasons.update');
        Route::post('/settings/charges/rules/{rule}/toggle', [OrderSettingsController::class, 'toggleRule'])->whereNumber('rule')->name('settings.charges.rules.toggle');
        Route::post('/settings/reasons', [OrderSettingsController::class, 'storeReason'])->name('settings.reasons.store');
        Route::post('/settings/reasons/{reason}/toggle', [OrderSettingsController::class, 'toggleReason'])->whereNumber('reason')->name('settings.reasons.toggle');
        Route::put('/settings/statuses/{status}', [OrderSettingsController::class, 'updateStatus'])->whereNumber('status')->name('settings.reasons.status');
    });

    Route::get('/settings/notifications', [NotificationRuleController::class, 'index'])->middleware('can:settings.view')->name('settings.notifications');
    Route::middleware('can:settings.edit')->group(function () {
        Route::put('/settings/notifications/types/{type}', [NotificationRuleController::class, 'updateType'])->whereNumber('type')->name('settings.notifications.types.update');
        Route::post('/settings/notifications/rules', [NotificationRuleController::class, 'store'])->name('settings.notifications.rules.store');
        Route::delete('/settings/notifications/rules/{rule}', [NotificationRuleController::class, 'destroy'])->whereNumber('rule')->name('settings.notifications.rules.destroy');
        Route::post('/settings/notifications/test', [NotificationRuleController::class, 'test'])->name('settings.notifications.test');
    });

    // Component library: local development only.
    if (app()->environment('local', 'testing')) {
        Route::view('/dev/components', 'dev.components')->name('dev.components');
        Route::get('/dev/search-demo', fn (Request $r) => User::query()
            ->where('name', 'like', $r->query('q', '').'%')->orderBy('name')->limit(20)
            ->get(['id', 'name', 'email'])->map(fn ($u) => ['value' => $u->id, 'label' => $u->name, 'sub' => $u->email]))
            ->name('dev.search-demo');
    }

    // Marketing: ad spend, ROAS and dollar lots.
    Route::get('/marketing', [MarketingController::class, 'index'])->middleware('can:marketing.view')->name('marketing.index');
    Route::get('/usd-lots', [UsdLotController::class, 'index'])->middleware('can:marketing.view')->name('usd-lots.index');
    Route::get('/campaigns', [CampaignController::class, 'index'])->middleware('can:marketing.view')->name('campaigns.index');
    Route::post('/campaigns/import', [CampaignController::class, 'import'])->middleware('can:marketing.create')->name('campaigns.import');
    Route::get('/usd-lots/vendors/{vendor}', [UsdLotController::class, 'vendor'])->whereNumber('vendor')->middleware('can:marketing.view')->name('usd-lots.vendor');
    Route::middleware('can:marketing.create')->group(function () {
        Route::post('/marketing/accounts', [MarketingController::class, 'storeAccount'])->name('marketing.accounts.store');
        Route::put('/marketing/accounts/{account}', [MarketingController::class, 'updateAccount'])->whereNumber('account')->name('marketing.accounts.update');
        Route::post('/marketing/accounts/{account}/toggle', [MarketingController::class, 'toggleAccount'])->whereNumber('account')->name('marketing.accounts.toggle');
        Route::post('/marketing/spend', [MarketingController::class, 'storeSpend'])->name('marketing.spend.store');
        Route::post('/marketing/import', [MarketingController::class, 'import'])->name('marketing.import');
        Route::post('/marketing/pull', [MarketingController::class, 'pull'])->name('marketing.pull');
        Route::post('/usd-lots', [UsdLotController::class, 'storeLot'])->name('usd-lots.store');
        Route::post('/usd-lots/vendors', [UsdLotController::class, 'storeVendor'])->name('usd-lots.vendors.store');
        Route::post('/usd-lots/payments', [UsdLotController::class, 'storePayment'])->name('usd-lots.payments.store');
        Route::post('/usd-lots/purposes', [UsdLotController::class, 'storePurpose'])->name('usd-lots.purposes.store');
        Route::put('/usd-lots/purposes/{purpose}', [UsdLotController::class, 'updatePurpose'])->whereNumber('purpose')->name('usd-lots.purposes.update');
        Route::put('/usd-lots/vendors/{vendor}', [UsdLotController::class, 'updateVendor'])->whereNumber('vendor')->name('usd-lots.vendors.update');
        Route::put('/usd-lots/{lot}', [UsdLotController::class, 'updateLot'])->whereNumber('lot')->name('usd-lots.update');
        Route::put('/usd-lots/payments/{payment}', [UsdLotController::class, 'updatePayment'])->whereNumber('payment')->name('usd-lots.payments.update');
        // Deleted entries: anyone who may enter puts one back; only the owner deletes for good (checked in the controller).
        Route::post('/usd-lots/deleted/{trash}/restore', [UsdLotController::class, 'restore'])->whereNumber('trash')->name('usd-lots.trash.restore');
        Route::delete('/usd-lots/deleted/{trash?}', [UsdLotController::class, 'purge'])->whereNumber('trash')->name('usd-lots.trash.purge');
        Route::delete('/usd-lots/{lot}', [UsdLotController::class, 'destroyLot'])->whereNumber('lot')->name('usd-lots.destroy');
        Route::delete('/usd-lots/payments/{payment}', [UsdLotController::class, 'destroyPayment'])->whereNumber('payment')->name('usd-lots.payments.destroy');
    });

    // Points: everyone sees their own; managing rules and reviews needs points.manage.
    Route::get('/points', [PointsController::class, 'mine'])->name('points.mine');
    Route::post('/points/{entry}/dispute', [PointsController::class, 'dispute'])->whereNumber('entry')->name('points.dispute');
    Route::middleware('can:points.manage')->group(function () {
        Route::get('/points/review', [PointsController::class, 'review'])->name('points.review');
        Route::post('/points/review/flags/{flag}', [PointsController::class, 'decideFlag'])->whereNumber('flag')->name('points.review.flag');
        Route::post('/points/review/disputes/{entry}', [PointsController::class, 'decideDispute'])->whereNumber('entry')->name('points.review.dispute');
        Route::post('/points/review/qa/{order}', [PointsController::class, 'storeQa'])->name('points.review.qa');
        Route::get('/settings/points', [PointsController::class, 'rules'])->name('settings.points');
        Route::post('/settings/points', [PointsController::class, 'storeRule'])->name('settings.points.store');
        Route::put('/settings/points/{rule}', [PointsController::class, 'updateRule'])->whereNumber('rule')->name('settings.points.update');
        Route::post('/settings/points/test', [PointsController::class, 'test'])->name('settings.points.test');
    });

    Route::get('/activity', [ActivityLogController::class, 'index'])->middleware('can:activity.view')->name('activity.index');

    Route::get('/roles', [RoleController::class, 'index'])->middleware('can:roles.view')->name('roles.index');
    // Roles of a person: the Owner, or someone allowed to give staff their roles (limits in UserAccessController).
    Route::middleware('can:staff.roles')->group(function () {
        Route::get('/users/{user}/access', [UserAccessController::class, 'edit'])->name('users.access');
        Route::post('/users/{user}/access/roles', [UserAccessController::class, 'storeRole'])->name('users.access.roles.store');
        Route::delete('/users/{user}/access/roles/{assignment}', [UserAccessController::class, 'destroyRole'])->name('users.access.roles.destroy');
    });
    Route::middleware('can:access.manage')->group(function () {
        Route::get('/health', HealthController::class)->name('health');
        Route::get('/settings/integrations', [IntegrationController::class, 'index'])->name('settings.integrations');
        Route::post('/settings/website-api', [WebsiteApiController::class, 'store'])->name('settings.website-api.store');
        Route::put('/settings/website-api/{account}', [WebsiteApiController::class, 'update'])->whereNumber('account')->name('settings.website-api.update');
        Route::post('/settings/website-api/{account}/check', [WebsiteApiController::class, 'check'])->whereNumber('account')->name('settings.website-api.check');
        Route::post('/settings/website-api/pull', [WebsiteApiController::class, 'pull'])->name('settings.website-api.pull');
        Route::get('/settings/google-drive', [GoogleDriveController::class, 'index'])->name('settings.google-drive');
        Route::post('/settings/google-drive', [GoogleDriveController::class, 'save'])->name('settings.google-drive.save');
        Route::post('/settings/google-drive/connect', [GoogleDriveController::class, 'connect'])->name('settings.google-drive.connect');
        Route::get('/settings/google-drive/callback', [GoogleDriveController::class, 'callback'])->name('settings.google-drive.callback');
        Route::post('/settings/google-drive/test', [GoogleDriveController::class, 'test'])->name('settings.google-drive.test');
        Route::post('/settings/google-drive/move', [GoogleDriveController::class, 'move'])->name('settings.google-drive.move');
        Route::post('/settings/google-drive/disconnect', [GoogleDriveController::class, 'disconnect'])->name('settings.google-drive.disconnect');
        Route::get('/settings/meta-ads', [MetaAdsController::class, 'index'])->name('settings.meta-ads');
        Route::post('/settings/meta-ads', [MetaAdsController::class, 'save'])->name('settings.meta-ads.save');
        Route::post('/settings/meta-ads/check', [MetaAdsController::class, 'check'])->name('settings.meta-ads.check');
        Route::delete('/settings/meta-ads', [MetaAdsController::class, 'forget'])->name('settings.meta-ads.forget');
        Route::get('/settings/couriers', [CourierAccountController::class, 'index'])->name('settings.couriers');
        Route::post('/settings/couriers', [CourierAccountController::class, 'store'])->name('settings.couriers.store');
        Route::put('/settings/couriers/{account}', [CourierAccountController::class, 'update'])->whereNumber('account')->name('settings.couriers.update');
        Route::post('/settings/couriers/{account}/check', [CourierAccountController::class, 'check'])->whereNumber('account')->name('settings.couriers.check');
        Route::post('/settings/couriers/{account}/test-webhook', [CourierAccountController::class, 'testWebhook'])->whereNumber('account')->name('settings.couriers.test-webhook');
        Route::post('/settings/integrations/inbox/{inbox}/retry', [IntegrationController::class, 'retry'])->whereNumber('inbox')->name('settings.integrations.retry');

        Route::resource('roles', RoleController::class)->except(['index', 'show']);

        Route::post('/roles/{role}/people', [RoleController::class, 'people'])->name('roles.people');
        Route::post('/users/{user}/access/overrides', [UserAccessController::class, 'storeOverride'])->name('users.access.overrides.store');
        Route::delete('/users/{user}/access/overrides/{override}', [UserAccessController::class, 'destroyOverride'])->name('users.access.overrides.destroy');
    });
});
