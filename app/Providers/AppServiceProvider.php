<?php

namespace App\Providers;

use App\Models\Order;
use App\Models\User;
use App\Models\WebsiteAccount;
use App\Services\ActivityLogger;
use App\Services\Catalog\Store\FakeStoreDriver;
use App\Services\Catalog\Store\SplitStoreDriver;
use App\Services\Catalog\Store\StoreDriver;
use App\Services\Catalog\Store\WooCommerceDriver;
use App\Services\Courier\CourierDriver;
use App\Services\Courier\CourierManager;
use App\Services\NotificationService;
use App\Services\Orders\ConfirmationEffects;
use App\Services\Orders\DeskService;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\RefundService;
use App\Services\Orders\WebsiteStatusPush;
use App\Services\Packaging\PackagingPause;
use App\Services\PermissionService;
use App\Services\Points\PointHooks;
use App\Services\SettingsService;
use App\Services\Tracking\TrackingService;
use App\Services\Work\DeskRules;
use App\Services\Work\WorkCalendar;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PermissionService::class);
        $this->app->singleton(CourierManager::class);
        $this->app->singleton(SettingsService::class);
        $this->app->scoped(WorkCalendar::class);
        $this->app->scoped(DeskRules::class);
        $this->app->scoped(PackagingPause::class);

        // Website receiver: fake everywhere except production with STORE_DRIVER=woocommerce. A staging server connected
        // to a test website (STORE_ORDER_STATUS_LIVE=true) sends order statuses for real and keeps catalog pushes fake.
        $this->app->singleton(StoreDriver::class, function ($app) {
            $woo = function () {
                $account = WebsiteAccount::current(); // read only when the real website is used

                return new WooCommerceDriver(array_merge(config('store.woocommerce'), array_filter([
                    'url' => $account?->url, 'key' => $account?->consumer_key, 'secret' => $account?->consumer_secret,
                ])));
            };
            if ($app->environment('staging') && config('store.order_status_live')) {
                return config('store.catalog_live') ? $woo() : new SplitStoreDriver(new FakeStoreDriver, $woo());
            }

            return $app->environment(['testing', 'staging', 'local']) || config('store.driver') !== 'woocommerce' ? new FakeStoreDriver : $woo();
        });
        $this->app->bind(CourierDriver::class, fn ($app) => $app->make(CourierManager::class)->driver());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // N+1 queries fail loudly everywhere except production.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Slow-query log where real data lives (local uses the query budget tests instead).
        if (! $this->app->environment(['local', 'testing'])) {
            DB::listen(function (QueryExecuted $query) {
                if ($query->time > config('database.slow_query_ms', 200)) {
                    Log::warning('Slow query', [
                        'ms' => $query->time,
                        'sql' => $query->sql,
                        'url' => app()->runningInConsole() ? 'console' : request()->path(),
                    ]);
                }
            });
        }

        // Every 'module.action' from config/permissions.php is answered by
        // PermissionService, so @can, can: middleware and $user->can() agree.
        $known = [];
        foreach (config('permissions.modules', []) as $module => $actions) {
            foreach ($actions as $action) {
                $known["{$module}.{$action}"] = true;
            }
        }

        Gate::before(function (User $user, string $ability) use ($known) {
            if (! isset($known[$ability])) {
                return null;
            }

            return $user->hasPermission($ability);
        });

        Event::listen(Login::class, fn (Login $e) => app(ActivityLogger::class)->log('auth.login', $e->user));

        // Side effects of status changes (each module subscribes here).
        OrderStateMachine::resetListeners();
        OrderStateMachine::listen(fn ($order, $from, $to) => app(ConfirmationEffects::class)->handle($order, $from, $to));
        // Cancelled: what its pre-order lines took from the item's limit is free for another customer.
        OrderStateMachine::listen(function ($order, $from, $to) {
            if ($to['key'] === 'cancelled') {
                app(\App\Services\Catalog\PreorderLimit::class)->giveBack($order);
            }
        });
        OrderStateMachine::listen(function ($order, $from, $to) {
            if (in_array($to['key'], ['record_verified', 'confirmed', 'delivered'], true)) {
                app(TrackingService::class)->handle($order, $to['key']);
            }
        });

        // An order already in the packers' list put on hold (by the desk or a manager): the packers set the parcel aside.
        OrderStateMachine::listen(function ($order, $from, $to, $user = null) {
            // (Held by its own packer, who knows: no notice.)
            if ($from['key'] === 'ready_for_packaging' && $to['key'] === 'hold' && ! ($user && (int) $order->packer_id === (int) $user->id)) {
                $reason = $order->hold_reason_id ? DB::table('status_reasons')->where('id', $order->hold_reason_id)->value('label_en') : null;
                $label = DB::table('shipment_labels')->where('order_id', $order->id)->whereNull('voided_at')->value('barcode');
                app(NotificationService::class)->send('order_held_in_shop', __(':no on hold: set the parcel aside, do not send', ['no' => $order->order_no]),
                    trim(($label ? __('Label :l', ['l' => $label]).'. ' : '').($reason ? __($reason) : '')), [
                        'link' => route('packaging.index', ['show' => 'hold']), 'subject' => ['order', $order->id], 'priority' => 'urgent',
                    ] + ($order->packer_id ? ['user_ids' => [(int) $order->packer_id], 'only' => true] : []));
            }
        });
        // A website order follows its status here on the website too, after the response, for the statuses switched on
        // (WebsiteStatusPush::plan; Record verified only unless more are set). Once set, applies() is false.
        OrderStateMachine::listen(function ($order, $from, $to) {
            if (app(WebsiteStatusPush::class)->applies($order)) {
                $id = $order->id;
                app()->terminating(fn () => app(WebsiteStatusPush::class)->push(Order::find($id)));
            }
        });

        OrderStateMachine::listen(fn ($order, $from, $to, $user = null) => app(PointHooks::class)->transition($order, $from, $to, $user));

        OrderStateMachine::listen(fn ($order, $from, $to, $user = null) => app(DeskService::class)->onTransition($order, $from, $to, $user));

        // Cancelled or returned with money paid: it is owed back (Payments, Refunds).
        OrderStateMachine::listen(function ($order, $from, $to) {
            if (in_array($to['key'], RefundService::CLOSED, true) && (float) $order->advance_verified > 0) {
                app(RefundService::class)->closed($order);
            }
        });

        // A cancelled exchange parcel opened again: the exchange counts again, and both orders say so.
        OrderStateMachine::listen(function ($order, $from, $to) {
            if ($order->exchange_of_id && in_array($from['key'], RefundService::CLOSED, true) && ! in_array($to['key'], RefundService::CLOSED, true)) {
                $orders = app(OrderService::class);
                $first = Order::find($order->exchange_of_id);
                $orders->note($order, 'system', __('This exchange parcel is open again: its pieces count as exchanged on :no once more.', ['no' => $first?->order_no]), null);
                $first && $orders->note($first, 'system', __('Exchange order :x is open again: its pieces count as exchanged once more and cannot be asked again here.', ['x' => $order->order_no]), null);
            }
        });

        // Rider calls: the hotline permission or the Rider line channel.
        Gate::define('rider-calls', fn (User $user) => $user->handlesRiders());

        // Roles and access assignments: Owner only.
        Gate::define('access.manage', fn (User $user) => $user->isOwner());

        // @canseefield('cost_price') ... @endcanseefield
        Blade::if('canseefield', fn (string $field) => (bool) auth()->user()?->canSeeField($field));
    }
}
