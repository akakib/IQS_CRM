<?php

/*
| Permission catalogue: module => actions. `php artisan permissions:sync`
| copies it into the permissions table. A module added here appears in every
| role as NOT allowed until an admin ticks it. Owner always has everything.
*/

return [
    'modules' => [
        'staff' => ['view', 'create', 'edit', 'delete', 'roles'],
        'locations' => ['view', 'create', 'edit', 'delete'],
        'products' => ['view', 'create', 'edit', 'delete', 'availability', 'stock_out'],
        'customers' => ['view', 'create', 'edit', 'import'],
        'orders' => ['view', 'create', 'edit', 'approve', 'export', 'reassign', 'take', 'own_delivery'],
        'payments' => ['verify'],
        'shipping' => ['view', 'create'],
        'hotline' => ['view', 'create'],
        'calls' => ['work', 'manage'],
        'packaging' => ['view', 'create', 'manage'],
        'attendance' => ['view', 'edit'],
        // Creating/editing roles and giving access is Owner-only (no permission
        // can grant it, so nobody can raise their own access).
        'roles' => ['view'],
        // Everyone sees their own points; "manage" = rules, reviews, disputes, QA.
        'points' => ['manage'],
        'kpi' => ['view'],
        'analysis' => ['view'],
        'marketing' => ['view', 'create'],
        'activity' => ['view'],
        'settings' => ['view', 'edit'],
    ],

    // Display names where the plain action word would mislead.
    'action_labels' => [
        'payments.verify' => 'Check advance payments (TrxID and amount)',
        'staff.delete' => 'Deactivate',
        'staff.roles' => 'Give staff their roles (not Owner or Manager)',
        'customers.import' => 'Import order history (CSV/Excel)',
        'calls.work' => 'Make calls from the lists given to them',
        'calls.manage' => 'Make call lists and give them to staff',
        'products.availability' => 'Stock status',
        'products.stock_out' => 'Approve stock out (two people needed)',
        'points.manage' => 'Manage rules and reviews',
        'packaging.manage' => 'Set on-duty packers',
        'attendance.view' => 'See breaks and working days',
        'attendance.edit' => 'Correct breaks, approve extra days',
        'orders.reassign' => 'Reassign and control room',
        'orders.take' => 'Take orders from the queue (moderator)',
        'marketing.create' => 'Add spend and USD lots',
    ],

    // Fields a role can have hidden (masked).
    'field_masks' => ['customer_contact', 'cost_price', 'profit', 'salary'],

    // Hard cap on how long a computed permission map is cached (seconds).
    'cache_ttl' => 3600,
];
