<?php

/*
| Sidebar: groups => items [label, route, active pattern, permission, icon].
| An item shows only if its route exists (modules not built yet stay hidden)
| and the user has its permission. A group with no visible item is hidden.
| `active` is a route-name pattern. Icons are names from <x-icon>.
*/

return [
    'overview' => ['Overview', [
        ['Dashboard', 'dashboard', 'dashboard', null, 'home'],
        ['My points', 'points.mine', 'points.mine', null, 'star'],
    ]],
    'orders' => ['Orders', [
        ['Search', 'orders.search', 'orders.search', null, 'search'],
        ['Order activity', 'orders.activity', 'orders.activity', 'orders.reassign', 'board'],
        ['Order management', 'desk.index', 'desk.index', 'orders.edit', 'clipboard'],
        ['New order', 'orders.create', 'orders.create', 'orders.create', 'plus'],
        ['Courier booking', 'shipping.index', 'shipping.*', 'shipping.view', 'truck'],
        ['Packaging', 'packaging.index', ['packaging.index', 'packaging.preview', 'packaging.batch*', 'packaging.sheet', 'packaging.labels', 'packaging.issues*', 'packaging.report', 'packaging.scan', 'packaging.printer-test'], 'packaging.view', 'box'],
        ['Handover', 'handover.index', 'handover.*', 'packaging.view', 'swap'],
        ['Own delivery', 'own-delivery.index', 'own-delivery.*', 'orders.own_delivery', 'truck'],
        // Owner 2026-11-29: the print station, reached from More under Packaging and Handover (no button on the packer page).
        ['Reprint labels', 'packaging.print-station', 'packaging.print-station', 'packaging.view', 'printer'],
        ['Returns', 'returns.index', 'returns.*', 'packaging.view', 'refresh'],
        ['Undo pack history', 'packaging.undo-history', 'packaging.undo-history', 'packaging.view', 'refresh'],
        ['Parcel status', 'hotline.index', 'hotline.*', 'hotline.view', 'phone'],
        ['Delivery issues', 'issues.index', 'issues.*', 'orders.view', 'alert'],
        ['Payments to check', 'payments.index', 'payments.*', 'payments.verify', 'cash'],
        ['Control room', 'desk.control', 'desk.control', 'orders.reassign', 'monitor'],
    ]],
    // Everything about customers in one place: the list and customer page, call lists, and my calls.
    'customers' => ['Customers', [
        ['Customers', 'customers.index', 'customers.*', 'customers.view', 'users'],
        ['Call lists', 'calls.lists', 'calls.lists*', 'calls.manage', 'list'],
        ['My calls', 'calls.mine', ['calls.mine', 'calls.work'], 'calls.work', 'phone'],
    ]],
    'catalog' => ['Catalog', [
        ['Products', 'products.index', ['products.index', 'products.create', 'products.edit', 'products.import*', 'categories.*'], 'products.view', 'tag'],
    ]],
    'analysis' => ['Analysis', [
        ['KPI', 'kpi.index', 'kpi.*', null, 'chart'],
        ['Scorecard', 'scorecard.index', 'scorecard.*', 'orders.reassign', 'star'],
        ['Communication', 'chat-report.index', ['chat-report.*', 'calls-report.*', 'riders-report.*'], 'orders.reassign', 'chart'],
        ['Return report', 'returns-report.index', 'returns-report.*', 'orders.reassign', 'refresh'],
        ['Packers', 'packers-report.index', 'packers-report.*', 'packaging.manage', 'box'],
        ['Team Activity', 'work-time.index', 'work-time.*', 'orders.reassign', 'clock'],
        ['Sales report', 'sales-report.index', 'sales-report.*', 'analysis.view', 'chart'],
        ['Upsell', 'upsell.index', 'upsell.*', 'analysis.view', 'chart'],
        ['Order P&L', 'analysis.index', 'analysis.*', 'analysis.view', 'calculator'],
    ]],
    'marketing' => ['Marketing', [
        ['Ad spend & ROAS', 'marketing.index', 'marketing.*', 'marketing.view', 'megaphone'],
        ['Campaigns', 'campaigns.index', 'campaigns.*', 'marketing.view', 'megaphone'],
        ['Ad dollars', 'usd-lots.index', 'usd-lots.*', 'marketing.view', 'dollar'],
    ]],
    'stock' => ['Stock', [
        ['Stock count', 'products.stock', 'products.stock*', 'products.view', 'box'],
        ['Stock status', 'products.availability', 'products.availability*', 'products.availability', 'flag'],
        ['Locations', 'locations.index', 'locations.*', 'locations.view', 'pin'],
    ]],
    'team' => ['Team', [
        ['Staff', 'users.index', 'users.*', 'staff.view', 'users'],
        ['Roles', 'roles.index', 'roles.*', 'roles.view', 'shield'],
        ['Attendance & breaks', 'attendance.index', 'attendance.*', 'attendance.view', 'clock'],
        ['Points review', 'points.review', 'points.review*', 'points.manage', 'flag'],
        ['Points rules', 'settings.points', 'settings.points*', 'points.manage', 'star'],
    ]],
    'settings' => ['Settings', [
        ['General', 'settings.edit', 'settings.edit', 'settings.view', 'cog'],
        ['Notifications', 'settings.notifications', 'settings.notifications*', 'settings.view', 'bell'],
        ['Verification rules', 'settings.verification', 'settings.verification*', 'settings.view', 'check'],
        ['Communication channels', 'settings.chat-channels', 'settings.chat-channels*', 'settings.view', 'phone'],
        ['Delivery charges', 'settings.charges', 'settings.charges*', 'settings.view', 'cash'],
        // Ad tracking (settings.tracking) hidden from the menu for now (2026-10-17, client demo); the page and the events still work.
        ['Statuses & reasons', 'settings.reasons', 'settings.reasons*', 'settings.view', 'tag'],
        ['Activity log', 'activity.index', 'activity.*', 'activity.view', 'document'],
        // Website, courier and Google Drive: one page with a tab each (x-connections-tabs).
        ['Connections', 'settings.integrations', ['settings.integrations*', 'settings.couriers*', 'settings.google-drive*'], 'access.manage', 'globe'],
        ['System health', 'health', 'health', 'access.manage', 'heart'],
        ['Components (dev)', 'dev.components', 'dev.*', 'access.manage', 'code'],
    ]],
];
