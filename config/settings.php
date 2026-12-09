<?php

/*
| Every global setting: key => [type, default, label, group, rules].
| Values live in the `settings` table; a key missing there uses the default.
| Read anywhere with settings('orders.packaging_cost').
*/

return [
    'store.name' => ['string', 'IQS', 'Store name', 'Store', ['required', 'string', 'max:100']],
    // Printed on the parcel label as the sender (the only place the shop's own name is shown).
    'store.label_name' => ['string', 'IQS', 'Sender name on parcel labels', 'Store', ['required', 'string', 'max:100']],
    'store.hotline' => ['string', '', 'Rider hotline number', 'Store', ['nullable', 'regex:/^01[3-9]\d{8}$/']],
    // Shown on the public Privacy and Terms pages as the address customers write to.
    // One line per group of words that mean the same; any of them finds the others (names and descriptions).
    'search.words' => ['string', "খেজুর, dates, khejur\nআজওয়া, ajwa\nমরিয়ম, maryam, mariam\nমেডজুল, medjool\nসুক্কারি, sukkari\nআম্বার, amber\nকালমি, kalmi\nমাবরুম, mabroom\nবাদাম, nuts, nut, badam\nকাঠবাদাম, almond, almonds\nকাজু, cashew, kaju\nপেস্তা, pistachio, pesta\nআখরোট, walnut, akhrot\nকিসমিস, raisin, raisins, kismis\nডুমুর, fig, figs, dumur\nখুবানি, এপ্রিকট, apricot\nমধু, honey, modhu\nকালোজিরা, black seed, kalojira\nচিয়া, chia\nকফি, coffee\nচা, tea\nতেল, oil\nঘি, ghee\nওটস, oats\nদুধ, milk\nচিনি, sugar\nমশলা, spice, masala\nচকলেট, chocolate\nবিস্কুট, biscuit, cookies\nজুস, juice\nসস, sauce\nমেয়োনিজ, mayonnaise, mayo\nনুডলস, noodles\nজাফরান, saffron\nজলপাই, olive\nসরিষা, mustard", 'Search words: one line per group of words that mean the same, separated by commas (খেজুর, dates, khejur)', 'Search', ['nullable', 'string', 'max:10000']],
    'website.orders_from' => ['string', '', 'Take website orders placed from this date and time on (e.g. 2026-11-17 18:58). Older orders stay on the website. Empty: all', 'Store', ['nullable', 'date']],
    'store.contact_email' => ['string', 'official.iqbalstore@gmail.com', 'Contact email on the Privacy and Terms pages', 'Store', ['required', 'email', 'max:120']],
    'appearance.primary_color' => ['string', '#0d542b', 'Main colour (buttons, links, the current page in the menu)', 'Appearance', ['required', 'regex:/^#[0-9a-fA-F]{6}$/']],
    'appearance.font' => ['string', 'Figtree', 'Font', 'Appearance', ['required', 'string', 'max:40']],
    'store.logo' => ['string', '', 'Logo', 'Store', ['nullable', 'image', 'max:1024']],

    'courier.name_prefix' => ['string', 'crm_', 'Written before the customer name on every parcel booked from here (crm_Rahim; a mark not ending in _ gets a space: T_CRM Rahim). Empty: the name only', 'Orders', ['nullable', 'string', 'max:20']],
    'courier.test_address' => ['string', '', 'Sent as the address on every parcel booked from here, instead of the customer address. Empty: the real address', 'Orders', ['nullable', 'string', 'max:100']],
    'courier.book_website_called' => ['bool', false, 'Book the courier for orders already called and verified on the website. Off while the website books them itself', 'Orders', ['boolean']],
    'orders.pickup_cutoffs' => ['json', ['15:00'], 'Courier pickup cut-off times', 'Orders', ['array', 'min:1', 'max:6']],
    'packaging.batch_lines' => ['int', 45, 'Batch size by paper: lines on the batch list (each order = 1 line + 1 per item). Orders are never split', 'Packaging', ['required', 'integer', 'min:5', 'max:500']],
    'packaging.label_size' => ['string', '2x3', 'Sticker size: 2x3 (51 x 76 mm, the 58 mm label printer) or 4x3 (a 4 inch label printer)', 'Packaging', ['required', 'in:2x3,4x3']],
    'packaging.batch_orders' => ['int', 15, 'Most orders in one batch', 'Packaging', ['required', 'integer', 'min:1', 'max:100']],
    'orders.packaging_cost' => ['decimal', 0, 'Packaging cost per order (৳)', 'Orders', ['required', 'numeric', 'min:0', 'max:100000']],
    'returns.alert_days' => ['int', 7, 'A returned parcel not back at the shop after this many days shows red (days)', 'Returns', ['required', 'integer', 'min:1', 'max:60']],
    'returns.courier_charge' => ['decimal', 0, 'What the courier charges for a returned parcel (৳). Counted as a loss on each return', 'Returns', ['required', 'numeric', 'min:0', 'max:10000']],
    'orders.duplicate_window_hours' => ['int', 24, 'Same phone counts as duplicate within (hours)', 'Orders', ['required', 'integer', 'min:0', 'max:720']],
    'orders.freeze_minutes_before_pickup' => ['int', 30, 'Freeze content edits before pickup (minutes)', 'Orders', ['required', 'integer', 'min:0', 'max:600']],
    'orders.issue_sla_minutes' => ['int', 60, 'Minutes the assigned moderator has to handle a delivery issue', 'Orders', ['required', 'integer', 'min:5', 'max:1440']],
    'data.raw_payload_days' => ['int', 365, 'Days to keep the raw text of website and courier webhooks. After that only the raw text is cleared; every order, note, payment and status stays', 'Data', ['required', 'integer', 'min:30', 'max:3650']],
    // A moderator may let a small order go without the advance on their own word (with a reason, on record); bigger ones need an admin.
    'advance.self_waive_up_to' => ['int', 1000, 'A moderator may go without the advance on orders up to this COD (৳), giving a reason (0 = always ask an admin)', 'Payments', ['required', 'integer', 'min:0', 'max:100000']],
    'advance.wait_days' => ['int', 2, 'Days an order waits for its advance. Halfway the moderator is reminded; after this many days it is cancelled (No advance payment)', 'Payments', ['required', 'integer', 'min:1', 'max:30']],
    'payments.online_gateways' => ['string', 'bkash,nagad,sslcommerz,aamarpay,shurjopay', 'Website payment methods that confirm the money themselves (comma separated, matched against the method name). Paid through these = verified; anything else goes to Payments to check', 'Payments', ['required', 'string', 'max:300']],
    'payments.trust_up_to' => ['int', 500, 'An advance up to this amount (৳) lowers the COD at once and is checked later on the Payments page. A bigger one waits for the check before the order can be confirmed', 'Payments', ['required', 'integer', 'min:0', 'max:100000']],
    'delivery.mode' => ['string', 'area', 'How delivery is charged: area = by delivery area rules, flat = one charge for the whole country', 'Delivery', ['required', 'in:area,flat']],
    'delivery.flat_charge' => ['decimal', 0, 'One delivery charge for the whole country (৳)', 'Delivery', ['required', 'numeric', 'min:0', 'max:100000']],
    'orders.discount_limit' => ['decimal', 200, 'Largest discount (৳) without manager approval', 'Orders', ['required', 'numeric', 'min:0', 'max:1000000']],
    'tracking.web_event_id' => ['string', 'wc_purchase_{external_ref}', 'Purchase event ID used by the website pixel ({external_ref} = website order id)', 'Tracking', ['required', 'string', 'max:100']],
    'verification.rerun_on_edit' => ['bool', true, 'Re-run verification when phone or amount changes', 'Orders', ['boolean']],
    'points.trial_mode' => ['bool', true, 'Trial month: points are recorded and shown, but not used for bonus yet', 'Points', ['boolean']],
    'points.min_confirm_minutes' => ['decimal', 1, 'Flag a web order confirmed faster than this after taking it (minutes)', 'Points', ['required', 'numeric', 'min:0', 'max:60']],
    'points.monthly_negative_cap' => ['int', 50, 'Most minus points one person can lose in a month (0 = no limit)', 'Points', ['required', 'integer', 'min:0', 'max:100000']],
    'points.unreachable_proof_calls' => ['int', 6, 'An order cancelled as Could not reach customer cuts no point once this many No response tries have their call proof (0 = always cut)', 'Points', ['required', 'integer', 'min:0', 'max:20']],
    'points.dispute_days' => ['int', 3, 'Days a person has to dispute a point', 'Points', ['required', 'integer', 'min:0', 'max:60']],
    'desk.active_limit' => ['int', 1, 'Website orders one moderator gets at a time (a batch). The next batch comes only when all of them are done. Each person can have their own number on the Staff page', 'Order desk', ['required', 'integer', 'min:1', 'max:50']],
    'desk.timer_enabled' => ['bool', false, 'Countdown on each order. Off: time is still measured (Work time report) without a countdown', 'Order desk', ['boolean']],
    'desk.action_timer_minutes' => ['int', 10, 'Time limit per order (minutes). Going over is logged and scored in Points; the order stays with the person', 'Order desk', ['required', 'integer', 'min:1', 'max:240']],
    'desk.idle_return_minutes' => ['int', 60, 'An order held by a person with nothing done for this many minutes goes back to New', 'Order desk', ['required', 'integer', 'min:10', 'max:1440']],
    'desk.untouched_start_minutes' => ['int', 15, 'An order its moderator never opens starts its timer by itself after (minutes)', 'Order desk', ['required', 'integer', 'min:1', 'max:240']],
    'desk.extend_minutes' => ['int', 5, 'Extra minutes a moderator can add to the timer, once per order', 'Order desk', ['required', 'integer', 'min:1', 'max:60']],
    'desk.extend_daily_limit' => ['int', 5, 'Times a day one moderator can add extra time (0 = not allowed)', 'Order desk', ['required', 'integer', 'min:0', 'max:100']],
    // Ready lines to tap when holding an order (one per line); a tap fills the note, which can still be changed.
    'hold.quick_notes' => ['string', "Salary pele nibe\nLocation er baire ache, fire nibe\nPore call dite boleche\nAjke busy, kal call dite boleche\nbKash e pathabe boleche\nNagad e pathabe boleche\nFamily er sathe kotha bole janabe\nFamily r onno member order koreche, confirm hoye janabe", 'Hold: ready notes to tap (one per line)', 'Order desk', ['nullable', 'string', 'max:3000']],
    'desk.hold_limit' => ['int', 5, 'Orders one moderator may keep on hold at once (holds for an advance and by packers not counted; 0 = no limit). Every hold needs a reason and a follow-up date', 'Order desk', ['required', 'integer', 'min:0', 'max:100']],
    'desk.assign_on_arrival' => ['bool', true, 'Give website orders as soon as they come in, to a free person (empty hands, not on a break; the one free the longest first)', 'Order desk', ['boolean']],
    'desk.assign_to_chat' => ['bool', true, 'People in Communication get website orders too', 'Order desk', ['boolean']],
    'desk.chat_fallback_minutes' => ['int', 5, 'When people in Chat mode do not get orders: if nobody else is free, someone in chat gets it after (minutes)', 'Order desk', ['required', 'integer', 'min:0', 'max:120']],
    'desk.respect_shifts' => ['bool', true, 'Give orders only inside working hours (and not in the last 10 minutes). Off: anyone online gets them, for overtime', 'Order desk', ['boolean']],
    'desk.auto_assign_minutes' => ['int', 15, 'Give an order nobody took to the least busy active moderator after (minutes). Also when managers hear that orders wait with nobody free', 'Order desk', ['required', 'integer', 'min:1', 'max:1440']],
    'desk.active_window_minutes' => ['int', 10, 'A moderator counts as active when they used the system in the last (minutes)', 'Order desk', ['required', 'integer', 'min:1', 'max:120']],
    'desk.no_response_returns' => ['string', '60,180,1080,240,1080,1440,1440,1440,1440', 'No response: minutes until the order comes back, one per try (after the last one it is cancelled). As set: three calls the first day, two the next, then one a day', 'Order desk', ['required', 'regex:/^\d+(,\d+){0,11}$/']],
    'desk.no_response_proof' => ['bool', true, 'No response needs the proof of the call: the recording or a screenshot of the call log, a new one for each try', 'Order desk', ['boolean']],
    'desk.cover_after_minutes' => ['int', 120, 'A call that is due goes to a colleague only when its person is off shift, or has been on a break or away from the system for (minutes). A short break keeps the order', 'Order desk', ['required', 'integer', 'min:5', 'max:600']],
    'desk.overdue_call_minutes' => ['int', 120, 'Tell the managers when a call that is due has not been made for (minutes) while somebody else at work has empty hands (0 = off). Counted inside working hours', 'Order desk', ['required', 'integer', 'min:0', 'max:1440']],
    'desk.overdue_call_hard_minutes' => ['int', 240, 'Tell the managers when a call that is due has not been made for (minutes), even when everybody is busy (0 = off)', 'Order desk', ['required', 'integer', 'min:0', 'max:2880']],
    'desk.voice_alerts' => ['bool', false, 'Spoken alerts for moderators: new order, timer started, call again, two minutes left (each person can mute)', 'Order desk', ['boolean']],
    'desk.sms_after_no_response' => ['bool', false, 'After the first No response, message the customer to call back (needs an SMS gateway)', 'Order desk', ['boolean']],
    'work.start' => ['string', '09:00', 'Office opens (HH:MM)', 'Working hours', ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/']],
    'work.end' => ['string', '22:00', 'Office closes (HH:MM)', 'Working hours', ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/']],
    'work.days' => ['string', '0,1,2,3,4,6', 'Office days (0 = Sunday ... 6 = Saturday). Each person can have their own days on their staff page', 'Working hours', ['required', 'regex:/^[0-6](,[0-6]){0,6}$/']],
    'work.break_limit_minutes' => ['int', 60, 'Break minutes allowed per day (more shows in red)', 'Working hours', ['required', 'integer', 'min:0', 'max:600']],
    'telegram.digest_minutes' => ['int', 30, 'Packaging digest to the shop Telegram group every (minutes)', 'Reports', ['required', 'integer', 'min:5', 'max:720']],
    'kpi.show_delivered_amount' => ['bool', false, 'Show delivered money amounts on the KPI page', 'KPI', ['boolean']],
    'analysis.cod_fee_percent' => ['decimal', 1, 'Courier COD fee on cash collected (%)', 'Reports', ['required', 'numeric', 'min:0', 'max:10']],
    'marketing.fallback_rate' => ['decimal', 125, 'BDT per USD for ad spend not covered by any dollar lot', 'Reports', ['required', 'numeric', 'min:1', 'max:1000']],
    'reports.owner_summary_time' => ['string', '22:00', 'Time of the nightly owner summary on Telegram (HH:MM)', 'Reports', ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/']],
];
