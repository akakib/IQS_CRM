<?php

/*
| Notification events. `php artisan notifications:sync` copies them into
| notification_types; who receives each one is edited in Settings >
| Notifications (the alert matrix). Code raises them only through
| App\Services\NotificationService::send('<key>', ...).
*/

return [
    'types' => [
        'new_order' => ['New order to take', 'normal'],
        'stock_changed' => ['Item out of stock or back in stock', 'normal'],
        'order_needs_repack' => ['Order edited after packaging (repack)', 'urgent'],
        'delivery_issue' => ['Delivery issue from rider or courier', 'urgent'],
        'stock_issue_reported' => ['Packer could not find an item', 'urgent'],
        'order_held_for_stock' => ['Order held: item out of stock or pre-order', 'normal'],
        'amendment_pending_approval' => ['Order change waiting for approval', 'normal'],
        'hold_date_reached' => ['Hold date reached, or an advance still missing', 'normal'],
        'payment_to_check' => ['Advance payment waiting for a check', 'normal'],
        'cod_update_needed' => ['COD changed after booking: update it at the courier', 'urgent'],
        'courier_cancel_needed' => ['Cancelled after booking: delete it at the courier', 'urgent'],
        'courier_return_needed' => ['Customer cancelled a parcel the courier has: ask the courier to return it', 'urgent'],
        'sync_failed' => ['Website sync failed', 'normal'],
        'vendor_payment_due' => ['Dollar vendor payment due', 'normal'],
        'order_assigned' => ['An order was given to you', 'normal'],
        'order_moved_away' => ['Your order went to someone else, or was taken back', 'normal'],
        'orders_unassigned' => ['Orders waiting and nobody is active', 'urgent'],
        'booking_failed' => ['Courier booking failed', 'urgent'],
        'hold_limit_request' => ['More holds asked for, or the answer', 'normal'],
        'after_sale' => ['Exchange or refund after delivery: asked, or the answer', 'normal'],
        'fake_order_report' => ['Order reported as fake, or the answer', 'urgent'],
        'scan_stopped' => ['A parcel was stopped at handover', 'urgent'],
        'return_problem' => ['Returned parcel: item damaged or missing, or not back in time', 'urgent'],
        'order_held_by_packer' => ['Packer put an order on hold', 'urgent'],
        'order_unpack_needed' => ['An order with the packers was cancelled or taken back: open the box', 'urgent'],
        'order_held_in_shop' => ['An order already with the packers was put on hold', 'urgent'],
        'break_not_closed' => ['Someone went on break and did not come back', 'normal'],
        'order_left_idle' => ['An order was left untouched and taken back', 'normal'],
        'call_overdue' => ['A call that is due was not made for hours', 'normal'],
        'points_review' => ['Points: flag or dispute to review', 'normal'],
        'packing_undo_request' => ['Packer asks to undo a Packed or Label on tick', 'normal'],
        'handover_left_open' => ['A handover was not finished by night', 'normal'],
        'system_test' => ['Test notification', 'info'],
    ],

    // Bell polls this often (seconds). No websockets on shared hosting.
    'poll_seconds' => 45,

    // Unread items with the same group key within this window merge into one.
    'group_window_hours' => 12,

    // Dropdown shows the last N days; the history page keeps everything.
    'dropdown_days' => 30,
];
