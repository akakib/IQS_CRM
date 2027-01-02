# T5 CRM: System Map

What the system does, where each part lives, and which piece is the one source of truth for each job.
Read this before building anything: if a page, service, component or number below already does the job,
use it or extend it. Keep this file up to date whenever a module changes.

IQS's order, customer, courier, stock, marketing-cost and team system. One business, Asia/Dhaka,
money in BDT. Laravel 12, Blade + Alpine.js + Tailwind. Database design: [DB_DESIGN.md](DB_DESIGN.md).

---

## 1. Rules of the team

### Before building anything
1. **Look for what already exists.** Search this map, the routes, services, components and tables for something
   that does the same or a similar job. If it exists, solve the problem with it (use it or extend it).
   Build new only when the existing piece truly cannot do it, and write down why.
2. **Never build the same thing twice in a different way.** One search, one customer page, one way to count a
   number. When two places already do the same job, merge them into one.
3. **Check the solution** solves the real problem, is optimized (count the queries, no N+1, paginate, load
   only what the screen shows) and secure (permissions, data scoping, validation on the server).
4. **Plan first, then build.** Explain the plan in plain words and get a yes from the product owner before
   implementing; report what was done, what is left and any blocker.

### Product and UI
- UI text is English only; no Bangla and no em-dash in labels, placeholders, notices or activity text.
- The business is called **IQS** everywhere (screens, prints, messages, docs); never "Iqbal Store". Print / PDF and
  Excel downloads carry no business name at all. Only the parcel label prints the sender name, from the
  setting "Sender name on parcel labels" (Iqbal Store).
- Confirmations use `<x-confirm-modal>`, never the browser's `confirm()`.
- Never a native `<select>`: use `<x-simple-select>` (or `<x-search-select>` for long lists).
- Lists are cards on phones and a table on desktop; real pagination with 10 / 25 / 50 / 100 a page.
- Controls side by side have one height: full size 40px, small 32px (buttons, inputs, dropdowns; set in the
  shared components, so hand-made buttons use the same `min-h-10` / `min-h-8`).
- Page width by kind: lists, tables, reports, dashboards and detail pages use the full width; forms and
  one-task screens (upload, new call list, the calling screen, scan screens) keep a reading width.
- Search runs on Enter (not while typing); filters, sort, dates and page size stay after a reload.
- Downloads are always the same two buttons: "Print / PDF" (one print page: the browser prints it or saves a PDF)
  and Excel (`<x-export-buttons>`).
- Check every changed screen at phone, tablet and desktop width before handing it over.
- A new Tailwind class needs `npm run build`, and the built assets are committed.

### Data, security and servers
- Staging is `iqs.top5way.com`; deploy there freely. Production needs a fresh yes every time.
- Writing to a live database needs explicit permission every time.
- Secrets (API keys, client secrets, passwords) are typed by the owner in Settings, stored encrypted, never
  written in code, chat, docs or logs.
- Customer phone numbers follow each role's masking (`customer_contact` field mask).
- History imported from files is shown to people but never used on its own to trust a customer (section 4).

---

## 2. Modules and pages

Menu groups are in `config/menu.php` (an item shows only with its permission).

| Area | Pages (route names) | Controller | Main services |
|---|---|---|---|
| Search | `orders.search` (top bar box on every page) | OrderSearchController | Customers/CustomerFinder |
| Orders | `orders.index`, `orders.show`, `orders.create`, amendments, advance waiver | OrderController | Orders/OrderService, OrderStateMachine, OrderEditor, OrderCalculator, DeliveryCharges, DuplicateCheck, OrderMerger, OrderPresence |
| Order desk | `desk.index` (Order management), `desk.control` (Control room) | DeskController, TeamController | Orders/DeskService, Work/DeskRules |
| Order activity | `orders.activity` | OrderActivityController | Orders/OrderTimeline |
| Verification | `orders.verify`, `settings.verification*` | VerificationRuleController | Orders/VerificationEngine, Customers/FraudCheckService |
| Courier | `shipping.*` (booking, labels, resync), webhooks `webhooks.steadfast` | ShippingController, SteadfastWebhookController | Courier/BookingService, CourierUpdateProcessor, SteadfastDriver, PayoutImporter |
| Packaging | `packaging.*` (batches, scan, pack, issues) | PackagingController | Packaging/BatchService, ScanService, StockIssueService |
| Handover | `handover.*` (scan to rider, manifest) | HandoverController | Packaging/ScanService |
| Returns | `returns.*`, `returns-report.*` | ReturnController, ReturnReportController | Packaging/ReturnService |
| Parcel status (was Hotline) / delivery issues | `hotline.*`, `issues.*`, rider calls | HotlineController, RiderCallController | Orders/DeliveryIssueService, Work/RiderCallService |
| Payments | `payments.*`, `cod.*`, `refunds.*` | PaymentController, CodPayoutController, RefundController | Orders/RefundService, Courier/PayoutImporter |
| Exchange and refund after delivery | Exchange or refund button on a delivered order, `after-sales.index` (Control room) | AfterSaleController | Orders/AfterSaleService |
| Customers | `customers.*` (list, one customer page with tabs, edit, merge, fraud check) | CustomerController | Customers/CustomerService, CustomerStats, CustomerJourney, FraudCheckService |
| Order history import | `customers.history*` (upload CSV/Excel, fix rows, undo) | CustomerImportController | Customers/HistoryImport, ImportedOrders |
| Call lists | `calls.lists*` (manager), `calls.mine`, `calls.work` (caller), `calls.proof` | CallListController | Calls/CallListService, CallProof |
| Customer calls | Communication popup (calls in), order page call box (calls out), `calls-report.index` | CustomerCallController | Calls/CallProof |
| Communication | chat mode, `chat-report.index`, `settings.chat-channels` | ChatController, ChatReportController | Work/ChatService |
| Catalog | `products.*`, `categories.*`, `products.import*`, `products.availability`, `products.stock*` | ProductController, CategoryController, ProductImportController, AvailabilityController, StockController | Catalog/ProductService, StockService, ChannelSync, WooApiImporter, WooCsvImporter |
| Website | `webhooks.woocommerce`, `orders.sync-website`, `settings.website-api*` | WooCommerceWebhookController, WebsiteApiController | Orders/WooOrderIntake, WooOrderSweep, Catalog/WooProductIntake |
| Marketing | `marketing.*`, `campaigns.*`, `usd-lots.*` | MarketingController, CampaignController, UsdLotController | Marketing/AdCostService, AdInsights, Reports/RoasReport |
| Reports | `dashboard`, `kpi.index`, `scorecard.*`, `work-time.index`, `packers-report.index`, `analysis.index` (Order P&L) | ReportController, ScorecardController, WorkTimeController, PackerReportController | Reports/KpiScorecard, MonthlyScorecard, WorkTime, PersonActivity, FreeTime, OutsideShift, OrderProfit |
| Points | `points.*`, `settings.points*` | PointsController | Points/PointsEngine, PointHooks |
| Team | `users.*`, `roles.*`, `attendance.*`, breaks | UserController, UserAccessController, RoleController, TeamController, BreakController | PermissionService, Work/BreakService, WorkCalendar, StaffHandover |
| Notifications | bell, `notifications.*`, `settings.notifications*`, Telegram | NotificationController, NotificationRuleController, TelegramController | NotificationService, Telegram/TelegramService |
| Settings | general, delivery charges, statuses and reasons, couriers, Google Drive, tracking, integrations | SettingsController, OrderSettingsController, CourierAccountController, GoogleDriveController, TrackingSettingsController, IntegrationController | SettingsService, Drive/GoogleDriveService, Tracking/TrackingService |
| Public | `legal.privacy`, `legal.terms` (no sign-in) | view routes | |

---

## 3. One source of truth for each job

Use these; never write a second version.

| Job | The one place |
|---|---|
| Change an order's status | `Orders/OrderStateMachine::transition()` (checks transitions, writes the note, runs listeners) |
| Where a desk action goes back to | `DeskController::act()`: Order management by default. An order opened from an Order activity card (the link carries `back=activity`, both action forms repeat it) goes back to that board with its dates and staff filter (session `orders.activity.url`, only our own address is followed) after Cancel, Hold, Confirm, No response, Send and the like; Verify and Resume stay on the order and keep the way back. Only for people with `orders.reassign` (owner 2026-12-25) |
| View-only account (2026-12-27) | `users.view_only`; `TrackPresence` (the lock), `PermissionService` (`NEVER_VIEW_ONLY`, all masks), `DeskService::managerIds()`, `NotificationService::recipients()`, `PasswordResetController` | Someone outside the team looks at the system with the roles given (a manager's, for the chat builders) and changes nothing: every request that is not a GET is refused on the server except sign out and the authenticator code; Settings, Excel, print, labels and the courier lookup do not open; phone, address, cost, profit and salary are hidden; it holds no `orders.take`, `calls.work`, `orders.export`, `settings.*`; it is in no manager list, gets no notice, no order, no presence or work day, and no password reset mail. Set in the database only (no switch on a page yet); switched off by deactivating the account |
| SSLCommerz money apart (2026-12-29) | `payment_methods.system_key = sslcommerz`; `WooOrderIntake::payment()` (picks it first); `WooWebhookTest` | Money paid on the website through SSLCommerz is saved under its own method, not Bank transfer or Card (the website title names card and bank too), so it is counted apart: Payments page, method filter. The method is inactive on purpose: only the website import uses it, staff pickers do not offer it |
| Cancel my stock out request (2026-12-29) | `StockIssueService::withdraw()`; `StockController::cancelRequest()` (`products.stock.cancel-request`); `products/stock-simple.blade.php`; `stock_issue_reports.status = withdrawn` | The person who asked to mark an item out of stock cancels that ask on the packer's Stock page while the managers have not decided (the item came in again, or a mistake): the row says Stock out request sent, its popup offers Cancel stock out request in place of asking again. Only their own plain asks (no order). The item was selling all along, so nothing else changes; a manager who already said yes is told, unless someone else's ask is still open, which keeps that yes |
| Stock out requests: name and daily reminder (2026-12-29) | `StockIssueService::remind()`, `settleReminder()`; `stock-out:remind` (`routes/console.php`, daily 10:00); `packaging/issues.blade.php`, `packaging/index.blade.php`, `ReportController` (dashboard tile) | The page managers decide on is called Stock out requests everywhere (it was Missing items / Items not found): Packaging strip, the page, the dashboard tile. Once a day everyone who can approve Out of stock gets one urgent notice naming the items still waiting for their yes (not the items their yes is already on); yesterday's is closed first, and it stops being highlighted as soon as nothing is open |
| New website product finishes coming in (2026-12-31) | `WooApiImporter::finishArrival()`, called from `WooNamePictureSweep::apply()` (webhook and `website:names-pictures`) | The website saves a new product as a draft with no category seconds before it is published; that first save made the product here and later saves brought only name and pictures, so it stayed a draft with no category (missing from category lists and the Stock status page). Now a product still a draft with no category here gets the website's first category and becomes Active when the website shows it as published. A category or status set here by hand is never changed. `--dry` counts them (`finished N`). |
| Every website category of a product (2027-01-01) | `product_categories` (product, category); `WooApiImporter::keepCategories()`, called from the full pull (`step`), a new product (`applyProduct`) and `WooNamePictureSweep::apply()` (the product webhook and `website:names-pictures`, which counts them as `categories N`); `StockController::index` (`$inCategory`) | A product is in several categories on the website and one here (`products.category_id`), so a category's list on the packer's Stock page missed what the website's has (389 of 842 products were in two or more). The website's whole list is kept beside the main category and replaced whenever the website sends the product again; a save with no category listed empties nothing. The Stock page's category filter takes the main category or any of these. Reports, the product form and everything else still use the one main category, so nothing is counted twice. No category is made for this list: a website category that is not here counts as its nearest parent that is (`Oil > Olive Oil` as `Oil`) and one with no parent here is left out (on 2027-01-01 the website had 14 such, among them Performance, Saffron and Dessert); add the category here and the next save or catch-up links its products. The website's category tree is read once and kept 12 hours (`woo:category-paths`), so product webhooks ask the website nothing. Nothing is sent to the website |
| Website order not paid at the gateway (2027-01-02) | `orders.website_unpaid_at`; `WooOrderIntake` (`UNPAID_WAIT_MINUTES`, `waitedForPayment()`, `create()`, `update()`, `closeOtherTries()`, `reopenPaid()`), `WooOrderSweep::handle()`, `OrderService::create()` + `closeCoveredTries()`, `VerificationEngine::run()`, `x-order-status` (badge Not paid on website) | A website order left at Pending payment (bKash, SSLCommerz) used to be set aside and never seen here; about 1 in 3 of those customers never came back and nobody could call them. Now it comes in as New after 15 minutes without its money (everyone who paid in the 14 days before did so within 11): the webhook sets a young one aside and the 10-minute sweep brings it once, under its own inbox name `order:ID:unpaid`. It carries `website_unpaid_at` and the badge; the checks are kept but no rule moves it (no auto Record verified or Confirm), a person calls first. One order, never two: the money for that same website order lands on the same order here with its TrxID (mark cleared, rules run). `OrderService::closeCoveredTries()`: an unpaid try nobody confirmed or sent, whose every item is in another order of the same customer in the same or a bigger amount, is closed as Duplicate and that order takes its place with no duplicate mark. This runs when any order is made (website or by a person) and when a website order is paid (`closeOtherTries()`). Between two unpaid tries the later one wins only when it has more; with the very same items the first stays and the later one is closed at once, so ten tries for one cart leave one order. Less or different items keep both with the usual Possible duplicate mark, and a try someone already confirmed is a real order and is only marked. Not lost: the website closing its own unpaid order only leaves a note; money for an order already cancelled here opens it again (reason Customer called back) and tells its moderator or the managers, naming the customer's other open order if there is one. A real status given on the website without a gateway payment clears the mark too. Nothing is sent to the website |
| Decide Record verified / skip the call | `Orders/VerificationEngine` (rules are rows in `verification_rules`) |
| Rule: all conditions or any one; advance amount | `verification_rules.match_mode` (all / any), `advance_type` (delivery / fixed / percent) + `advance_value`, `VerificationEngine::advanceFor` |
| Website order set to Record verified on the website | `Orders/WebsiteStatusPush` (status slug `record-verified`, after the response on record_verified; `website_push_error` + Send to website on the desk, `orders.website-status`). The website then fires its own Meta Purchase, so untick Website in Settings > Tracking to avoid counting it twice |
| Stock status and pre-order days on the website | `Catalog/ChannelSync` (queued per change, sent when the request ends, `channel-sync:run` every minute as the safety net) + `Store/WooCommerceDriver::pushVariant`. In stock = instock, Out of stock or inactive = outofstock, Pre-order = onbackorder with meta `_t5_pre_days` on the size (variation, or the product when simple) = `product_variants.preorder_days` ("15" or "7-10", 1 to 90, empty = the website's 7-10; set on Stock status with Pre-order). Anything but Pre-order sends the meta empty. Staging sends to webiqs only with `STORE_CATALOG_LIVE=true` (2026-12-21) |
| Stock arrived for a pre-order item | `Orders/StockArrival` (Order management > Pre-order > pick the item > Stock arrived, managers): 1) tick the sizes that came + how much of each, 2) only orders of those sizes listed (an order also missing a size or another item keeps what came, `order_items.stock_arrived_at`, and waits), 3) In stock per arrived size only by a tick and only when what came covers everyone waiting for it (its other waiting orders then go too). What came goes on the size's stock count (a count starts if none; a shared shelf only when counted), so packing takes it down and below one it goes Out of stock (2026-12-21) |
| A pre-order order in Call (2026-12-22) | Every order comes to Verify/Call first. List label Pre-order item (`OrderService::stockOutSql` tells it from Stock out); the orange box (`components/stock-issue`) says what to tell the customer, with the size's days (`ProductVariant::DEFAULT_PREORDER_DAYS` 8-10 when none typed). A person may Confirm an order whose short items are only pre-order (`OrderStateMachine`, source user): `ConfirmationEffects` then holds it in Pre-order. A rule or the website never confirms it; an out of stock item still stops a moderator. Pre-order tab: Not told yet per order and N customers not told yet per card (`OrderService::notToldSql`: no call that reached the customer since the item became pre-order). |
| Not told yet (2026-12-22) | `OrderService::notToldSql`: red mark on the Pre-order card and rows. An order is told when someone talked to the customer (a call note that reached them) since its item last became pre-order or out of stock, or when a person made the order after that: the rest of a split (`split_of_id`) or an order taken in a chat or call (`created_by` set). A website order with no such call is not told. A talk from before the item changed does not count. |
| Pre-order counts as Confirmed (2026-12-22) | `SalesReport::onHoldSql` / `waitsForStockSql`: an order confirmed and now on hold only for stock (pre-order, stock out) stays in Confirmed on its confirm day: Dashboard tile, Sales report, ad cost per order (`AdCostService::refreshCostDays`), ROAS confirmed money. Any other hold is still left out Dashboard Confirmed tile writes "Pre-order: N" under it (`HomeMoney` confirmed.preorder, 2026-12-23): how many of the confirmed wait for stock now. |
| Own delivery: our own rider takes the order, not Steadfast (2026-12-23) | `orders.delivery_by` = own (New order form, or `x-delivery-by` on the order page before it has a parcel; permission `orders.own_delivery`: managers every order, moderators only the orders they hold, `OwnDelivery::mayTouch`, owner 2026-12-23). On Confirmed `BookingService` gives it a parcel without calling the courier (`shipments.courier` = own, number OWN-<order no>), so label, packaging, stock, Returns, Sales report and profit read it as any parcel. `Courier/OwnDelivery` + `OwnDeliveryController` (/own-delivery: Not packed yet, To give, With the rider, Finished): give() = a finished handover of its own (courier own) to a named rider; finish() = Delivered / Partly delivered with the cash typed, or Returned with its reason; undo() for a wrong press. Kept out of: the courier's rider handover (list and scan), `courier:resync`, Steadfast will pay (`HomeMoney`), Payments > COD, the COD fee (`OrderProfit`; delivery cost = what the rider was paid, typed). Cancel, take back and a COD edit never wait for a step in the courier panel (`dropIfOwn`). Covered by `OwnDeliveryTest`. **Changed after booking (owner 2026-12-23):** the same button on the order (`x-delivery-by`, `OwnDelivery::choose`) also works on a booked order while the parcel is still with us, both ways, and it is written in the order's history with who did it. Courier to Own delivery: Ready for packaging, Packed, Ready for pickup or Handed over (not once the courier moves it); `BookingService::book(..., swap: true)` gives the OWN parcel and a new label, the order stays at its step (Handed over = with our rider at once), the courier parcel is left inactive with `shipments.delete_asked_at` and waits in the red `x-courier-cancel` box for "Deleted" (`OrderService::replacedCourierParcel`, or the courier's own "cancelled"). Own delivery to courier: until it is given to our rider; booked at the courier at once (refused = nothing changes), not while an old courier parcel still waits to be deleted. Who: a manager (`orders.approve`) at any of those steps, the moderator holding the order only before a packer started it (`OwnDelivery::mayChange`, the rule of Booked by mistake). Packers get `order_needs_repack` (replace / print the new label). The ways to deliver are one list, `OwnDelivery::choices()` (New order and the button read it): another courier later is one more line there plus its driver. |
| Own delivery given from the Handover page (2027-01-02) | `handover.simple` lists packed Own delivery parcels in their own block on Ready (`HandoverController::manifestData()['own']`); Give to our rider opens the rider sheet and posts to `handover.own` (`HandoverController::own`, permission `packaging.create`), which calls `OwnDelivery::give(..., atHandover: true)`: the same checks as the Own delivery page, but whoever holds the parcel may give it. The courier rider's scan still refuses an own parcel and points here. The rider's cash and result stay on the Own delivery page. Ready count = courier parcels + own parcels, the same number as the Handover tab and the dashboard Waiting for the rider tile. Test: `OwnDeliveryTest::test_the_packer_gives_a_packed_own_delivery_to_our_rider_from_the_handover_page` |
| How much waits for stock, in kg | `Support/Units::lineGramsSql` / `pieceGrams`: a line's `weight_g`, else its size when in grams (a 250 g pack with no weight typed). Used by the Pre-order cards and rows (`DeskService::preorderCards`, `DeskController` waiting_g) and Stock arrived (`StockArrival::waiting`, `addToShelf`). Delivery charge keeps `weight_g` only. |
| Pre-order count | `Catalog/PreorderLimit::take` puts an order's pre-order lines on the count, once per line: on confirm (`ConfirmationEffects`) and when an item becomes Pre-order with confirmed orders open (`AvailabilityEffects::changed`). `giveBack` on cancel or edit. |
| Order management tab counts | One query in `DeskController::index`. The ended stages count only their days, so the WHERE reads the open statuses plus the ended ones of those days through the `orders (status_id, updated_at)` index, never every old order. |
| Send part now from a pre-order (2026-12-22) | `Orders/SplitDelivery`: Send available items now (orange box) or Send part later (everything here). A booked order held for stock: Take back booking first (`DeskService::heldWithBooking` / `canTakeBack` / `takeBack`, own moderator or a manager), Deleted at the courier, then split or cancel. A later part with a day goes by itself on that day (`releaseDue`, desk:tick). |
| Customer counts (orders, delivered, returned) | `Customers/CustomerStats::refresh()` (section 4) |
| A customer's whole story (sales, timeline, channels) | `Customers/CustomerJourney::build()` |
| Find the customer a search is about | `Customers/CustomerFinder::find()` (its phone part is `findByPhone`; an order's typed number only for showing) |
| Find a customer by phone (order create, lookup, imports) | `Customers/CustomerService::findByPhone()`: numbers, then a primary number, a merged customer leads to the one kept |
| Repeat customer (Source, order form, Sales report returning, points) | `CustomerStats::isRepeat()` / `repeatBeforeSql()`: a delivered order before, with IQS or in an imported file. Verification's "new customer" stays separate (trust) |
| Who may list and open a customer | `Customer::visibleTo()` / `Customer::canOpen()` (customers.view scope). Moderators are "Own only": customers of orders they may see or confirmed, ones they created, their call-list rows; a full number typed (list, search, order form) opens that one customer for the session |
| Credit for a delivery (dashboard, Telegram, KPI, Scorecard, Return report) | Whoever confirmed it, else the moderator (`COALESCE(confirmed_by, moderator_id)`) |
| Return counts | Returned = the customer kept nothing. A partial delivery is a delivered parcel; only its returned pieces count (Return report By product, tile "Partly returned"). Rate = returned / (returned + delivered), same as KPI |
| Another open order of the same customer (duplicate) | `OrderService::openDuplicateOf()`: open (not final, not cancelled) and inside Settings > Orders duplicate window; create, booking and the desk all use it |
| How the customer found us (source: which ad, Google search, direct) | `Order::sourceFromUtm()` for a website order (from the whole WooCommerce attribution kept in `orders.utm`), the order form for the rest; names from `Order::adSourceLabel()`. A new ad platform gets its own key by itself (`tiktok_ad`). Channel is a different thing: where the order was placed. One key holds both parts (`fb_ad` = Facebook + Ads, `facebook` = Facebook + Organic); `Order::platformKeys()` and `Order::IS_AD_SQL` split it for the two Order management filters, Source (platform) and Type (Ads / Organic). Also Analysis > By source |
| The courier takes back Delivered / Partial delivered (pending again, another outcome or another amount) | `CourierUpdateProcessor::apply()`: the order goes back to In transit (`reopen()`, system-only transitions) and the new outcome is applied as usual; only the parcel's latest saved status message may do it (`isLatestWord()`). Points already revoke a reversed delivery (`PointEngine::settle`) |
| Normalize or find phone numbers | `App\Support\Phone::normalize()` / `Phone::extract()` |
| Call recording or screenshot: check, keep, open | `Calls/CallProof` (`check`, `take`, `find`, `response`) |
| Move call files to Google Drive | `calls:proofs-to-drive` command (after each saved call, Move now, and the scheduler) |
| Phone app (install) | `public/manifest.webmanifest` (T5 CRM, standalone, start /dashboard), `public/icons/*` (IQS logo), `public/sw.js` (keeps nothing; only `offline.html` when a page cannot load); tags in `components/theme-head` |
| Google Drive access | `Drive/GoogleDriveService` (scope `drive.file`: only files IQS made) |
| Database backup | `backup:database` nightly 03:00 (scheduled with `-d disable_functions=`), keeps 14 on the server; when Drive is connected a copy goes to "DB Backup" and the newest 30 (`backup.drive_keep`) stay there. A failed Drive copy never fails the backup: System health shows it. Drive root is "IQS CRM by T5" on production, "IQS CRM by T5 (staging)" elsewhere (one Google app for both; a later folder goes inside the stored root) |
| Raise a notification | `NotificationService` |
| What a user may do | `PermissionService` (roles, overrides, field masks) |
| Settings values | `SettingsService` / `settings('key')` |
| Excel files | `App\Support\Xlsx::write()` |
| Order stages as the admin sees them | `Orders/OrderStages` |
| Delivery charge | `Orders/DeliveryCharges` (never typed by agents) |
| Stock changes | `Catalog/StockService` (a line in `stock_movements` for every change) |
| Product writes | `Catalog/ProductService` |
| Activity log | `ActivityLogger::log()` (`activity_log` table) |
| Exchange or refund after delivery | `Orders/AfterSaleService` (`after_sales`, `after_sale_items`): asked on a delivered order (which pieces, why, who pays delivery, do the old pieces come back), a manager approves (their own request at once). Exchange = a new order `orders.exchange_of_id`, paid by an "Exchange" payment worth the pieces; once approved it is confirmed by itself (no verification, no call: the customer asked for it) and goes to booking and packaging, and only with `after_sales.change_items` (a different item or size wanted) does it wait at Record verified for the person who asked; no points, no ad tracking, the courier note asks the rider to take the old item. Refund = owed in `refund_due` (`OrderCalculator::applyPayments`), paid on Payments > Refunds. Pieces back: Good goes on the shelf. OrderProfit: the exchange credit is not revenue, good pieces back come off cogs **Money never goes back twice (2026-12-06):** a piece counts at what the customer paid for it (its line price less its share of the order's own discount; `openQty` unit); a refund is at most the chosen pieces' worth plus the delivery charge (given back once per order); the worth of exchanged pieces leaves the first order's `refundable()` and sits on the exchange order as its credit (refundable there, never on both); an exchange whose new order was cancelled or returned while the old pieces are still with the customer did not happen (`undone()`): its pieces and money are open again on the first order, nothing is owed on the new one (`OrderCalculator::applyPayments`), both orders get a note, and it leaves the waiting-back list; once the old pieces were received the exchange stands and the credit is owed. A parcel delivered in part must have its returned pieces received on Returns first (only kept pieces can be asked for). An exchange sent free stays free when its item or size is changed (`OrderEditor`). Covered by `AfterSaleCornerTest`. |
| Exchange parcel in the numbers (2026-12-06) | An order with `orders.exchange_of_id` sends again what was already sold: it is no new order and no new sale. Left out of Orders arrived / Orders today, the Sales report's Confirmed and Delivered (`SalesReport::stage()`; the tile says how many were left out and their new money), KPI (`KpiScorecard`), chat and staff reports, cost per order and ROAS (`AdCostService::refreshCostDays`, `RoasReport`), Analysis order counts (`OrderProfit` `counted`; product revenue takes the credit off by `new_share`), the customer's order counts (`CustomerStats`) and the duplicate check. Still counted as a parcel in Packed, Handed over, the packers' report and the Daily packaging sheet. |
| Exchange corner rules (2026-12-06) | Order from before T5 CRM (one stand-in line): pieces are said in taka (`worth` for an exchange, the amount for a refund), the rest of the parcel stays open, counted in money. Old pieces that still come back after the new parcel was cancelled or returned (`receive()` on such a case, All tab): the exchange stands, the credit is owed on the exchange order; refused when the pieces were asked again. A cancelled exchange order is opened again only while its pieces are still free (`AfterSaleService::reopenRefusal`), and both orders get a note. A free exchange keeps delivery 0 on the Edit screen (`isFreeExchange`). |
| Exchange for a different item in one step (2026-12-22) | Exchange popup: tick Customer wants a different item, pick what they take instead (`instead[]`, kept on `after_sales.instead_items` with the price of that day). `AfterSaleService::makeExchangeOrder` puts those items on the new order, the pieces' worth is the credit, confirmed at once; dearer: the difference is COD; cheaper: `refund_due`. Nothing picked: waits at Record verified to be edited, as before. Extra items keep their asked price too. Money back on an exchange order waits until it is delivered: `RefundService::waitsForDelivery` / `whereReady` (Refunds shows a note, not counted, server refuses). |
| No response and cover rules (2026-12-06) | DeskService `requireCallProof`, `proofTries`, `awayForCover`, `coverAway`; PointHooks `reachedOutEnough` | No response on the desk needs the call's recording or screenshot (a No answer or Busy call of that person to that order, a new one per try; the button opens the call panel; Settings `desk.no_response_proof`). A due call (No response time, hold date, advance wait) stays with its person: it goes to a colleague only when they are off shift, or on a break or gone from the system for `desk.cover_after_minutes` (120: 2 hours, it was 30 minutes until the owner changed it the same day), and comes home when its person is at work again. New orders first: orders are given out New and Record verified before a No response order that lost its person (`newFirst`), and a moderator's Call tab lists the orders not called yet above returned No response calls and advance calls. An order waiting for its advance is given to a free hand after `desk.advance_assign_minutes` (10, it was a fixed hour), always after the new orders. Cancelled as Could not reach customer with `points.unreachable_proof_calls` (4) proven tries: no point cut, a note says so Schedule (`desk.no_response_returns`): three calls the first day, two the next, then one a day; six tries with their proof (`points.unreachable_proof_calls`) let the moderator cancel as Could not reach customer with no point cut, and the open order shows the count. `overdueCalls` (desk:tick, notice `call_overdue`): a due call not made for 2 hours while somebody else is free, or 4 hours anyway, is told to the managers; working hours only. |
| Advance that the COD takes off | `orders.advance_verified`, set by `Orders/OrderCalculator::applyPayments()` (verified + trusted pending); the edit page reads it, never its own sum |
| Block / unblock a customer (risk level), merge two customers | Managers only (`orders.approve`); `customers.edit` alone keeps the risk as it is |

---

## 4. Customer counts: what people see and what decides

Each customer row keeps two kinds of counts, both written only by `CustomerStats::refresh()`:

| Columns | Counts | Used by |
|---|---|---|
| `orders_count`, `delivered_count`, `returned_count` | IQS orders **and** orders imported from files | People: customer page, search card, order page, desk, customer list |
| `iqs_orders_count`, `iqs_delivered_count`, `iqs_returned_count` | Only what IQS saw itself (courier confirmed) | Decisions: verification rules, the internal fraud check, "new customer" |

`refresh()` runs after every status change (in the state machine), a new order, a merge, an import, an import fix,
an imported order edit or delete, and an Undo. Imported counts are also offered to the verification rules as
separate conditions ("Delivered / Returned orders in imported files") that an admin may choose to add.
**Why:** rows typed into a file must never make a customer look trusted.

**"New customer" in the verification rules** (`is_new_customer`): `false` when any provider or IQS itself has history;
`true` only when every active provider answered with 0 parcels and IQS has none; `null` (unknown, never passes a
rule, so the order waits in manual review) when a provider failed and nothing else proves history.
`FraudCheckService::failures()` names the failed provider ("Steadfast check failed (HTTP 429)"); it goes in the
verification note and on the order page, and a failure is never saved as a check, so the next run asks again.
A Steadfast 200 with no score in it counts as a failure.

---

## 5. Shared components

Blade components in `resources/views/components` (behaviour in Alpine). Use them; do not write one-off versions.

| Component | For |
|---|---|
| `x-layouts.app` | Page frame: sidebar, top bar with the one search box, toaster, call player |
| `x-list.filter-bar`, `x-list.table`, `x-list.cards`, `x-list.sort`, `x-list.pager` | Index pages (search on Enter, filters, sort, cards on phones) |
| `x-simple-select`, `x-search-select`, `x-dropdown` | Every dropdown (`x-simple-select` can show a channel icon per option and filter options with `only`) |
| `x-date-input`, `x-date-range` | Dates and date ranges with presets |
| `x-modal`, `x-confirm-modal`, `x-slide-over` | Popups and confirmations |
| `x-tabs` (with `tabs('key')`) | Underlined tabs; in-page tabs keep `#key` in the address |
| `x-card`, `x-stat-tile`, `x-badge`, `x-status-badge`, `x-order-status`, `x-empty-state`, `x-skeleton`, `x-record-card` | Building blocks |
| `x-export-buttons` + `x-print-page` | "Print / PDF" and Excel for any list (one clean print page, no browser header or footer) |
| `x-call-proof` | The one upload box for a call's recording or screenshot (all four call screens) |
| `x-play-call` + `x-call-player` | "Play call": recording or screenshot in a popup on the same page |
| `x-phone-dial` | Call a customer from an order (tap, copy, QR) and log the call |
| `x-call-live-bar` | The yellow bar of a started, unsaved call, on every page (in the layout) |
| `x-parcel-track` | A booked parcel: steps (Booked, With courier, Delivered / Returned), stuck states, Copy tracking link, Open (Parcel status, order page) |
| `x-courier-word` | What the courier last said ("Steadfast: Unknown") beside the IQS status: All orders, Order activity, Order management |
| `x-courier-resync` | Ask the courier now about every parcel on its way, with when it was last asked (once a minute) |
| `x-chat-control` | Communication popup: chats, customer calls in, rider calls |
| `x-channel-icon` | A chat channel's icon (WhatsApp, Messenger, Instagram...), `size="xs"` inside dropdowns |
| `x-new-order-popup` | The popup for New order and for looking at an order (`orders.show?embed=1`, Open in new tab) |
| `x-timeline` | An order's history notes |
| `x-scan-input` | Barcode scanning on packaging and handover screens |

---

## 6. Main tables

Full design in [DB_DESIGN.md](DB_DESIGN.md). Groups:

- **Orders:** `orders`, `order_items`, `order_versions`, `order_amendments`, `order_notes`, `order_events`, `order_assignments`, `order_payments`, `order_work_logs`
- **Configuration:** `order_statuses`, `order_status_transitions`, `status_reasons`, `delivery_zones`, `delivery_charge_rules`, `payment_methods`, `settings`
- **Verification:** `verification_rules`, `verification_rule_conditions`, `verification_runs`, `fraud_check_providers`, `customer_fraud_checks`
- **Customers:** `customers`, `customer_phones`, `customer_addresses`, `customer_credits`, `customer_imports`, `customer_past_orders`, `import_templates`
- **Calls:** `call_lists`, `call_list_user`, `call_list_items`, `customer_calls`, `rider_calls`, `google_drive`
- **Courier and delivery:** `shipments`, `shipment_labels`, `courier_events`, `courier_accounts`, `courier_payouts`, `delivery_issues`, `riders`, `handover_sessions`, `scan_logs`, `return_items`
- **Packaging:** `batches`, `stock_issue_reports`, `restock_releases`, `packer_shifts`
- **Catalog and stock:** `products`, `product_variants`, `variant_prices`, `price_lists`, `price_history`, `categories`, `product_categories`, `availability_events`, `stock_movements`, `locations`, `product_imports`, `channel_product_links`, `channel_sync_jobs`, `website_accounts`, `integration_inbox`
  - Website link guard (2026-12-06, `WebsiteLinkGuard`): a variant linked to the website (channel_product_links) cannot be removed on the product form, nor its product deleted, while the website still has that product or variation (asked live, one call per linked variant, only on delete). Gone from the website (404): may go. No keys or no answer: kept, reason shown. The product form shows an "On website · variation #id" badge per linked variant.
  - Sizes made on the website (2026-12-06, `WooApiImporter::fillKnownSize` / `hideGoneSizes`, called from `WooProductIntake`): the website makes a new size empty and fills its weight and price a moment later, so a size webhook for a size already here now renames it to the website's size words ("500g") and takes the website price only while none is set here (a price set here stays; stock never taken). A parent product webhook lists its sizes (`variations`): a linked size here the website no longer has is turned off (is_active = 0, never deleted); only a variable product with its sizes listed counts (while a size is being made the website still sends the product as simple, or variable with no sizes: nothing changes then; found by replaying the 2026-12-06 live webhooks).
  - Packaging On hold card (2026-12-06): the whole order (customer, every item, total and COD, order link) and, for a manager (orders.approve), Back to packing on any held parcel (`PackagingController::resumeHeld`, closes its open missing-item reports, tells the moderator).
  - Advance hold, 3 missed calls (2026-12-06, `DeskService::ADVANCE_TRIES`): the order goes to No response (system transition hold to no_answer), so the website shows No Response; the advance stays owed (`OrderStateMachine::advanceOwed`): Confirm puts it back on the advance hold.
- **Marketing:** `ad_accounts`, `ad_spend_daily`, `ad_insights`, `ad_vendors`, `usd_lots`, `usd_lot_allocations`, `vendor_payments`, `ad_cost_days`, `tracking_event_settings`, `tracking_event_logs`
  Ad spend comes from Meta (`ads:pull-spend` every 30 minutes, last 3 days each time; only with a token and the account id. The token is pasted on Settings > Connections > Meta ads, `MetaAdsController`, kept encrypted in `settings` key `meta.ads_token` by `MetaToken`, falling back to `META_ADS_TOKEN`; a token Meta refuses for every account is not kept), a CSV import or hand entry. Without a connection nothing is pulled on the live server (2026-12-06): made-up spend (`FakeAdsDriver`) runs on test, local and staging only, and a pull never writes over a typed or imported day. No spend for the dates shows "-" and "Not entered", never ৳0.
- **Team:** `users`, `roles`, `permissions`, `role_permissions`, `role_field_masks`, `user_roles`, `user_permissions`, `work_schedules`, `office_schedules`, `work_days`, `staff_breaks`, `staff_salaries`, `staff_bonuses`, `kpi_targets`, `scorecard_closes`, `chat_channels`, `chat_channel_user`, `chat_sessions`, `chat_events`
- **Points and quality:** `point_rules`, `point_rule_conditions`, `point_ledger`, `integrity_flags`, `qa_reviews`
- **Notifications and audit:** `notification_types`, `notification_rules`, `app_notifications`, `notification_deliveries`, `user_notification_prefs`, `activity_log`

---

## 7. Main flows

**An order.** Website webhook (`WooOrderIntake`, with `WooOrderSweep` as the safety net) or a person
(`OrderService::create`) makes it New (a website order not paid at the gateway comes in 15 minutes later, marked, and waits for a call). `VerificationEngine` runs the rules: Record verified, Hold (advance),
or manual. The moderator calls (desk), then Confirmed. Courier booking (`BookingService`) gives the CN;
Packaging (batches, scan, pack); Handover scans it to the rider; the Steadfast webhook
(`CourierUpdateProcessor`) moves it to In transit, Delivered, Partial or Returned. Every status change goes
through `OrderStateMachine`, writes a note, fires listeners (points, notifications, tracking) and recounts
the customer.

**A customer.** Found by the one search (any phone form, CN, name). One page with tabs: Overview, Journey
(IQS orders, imported orders and calls in time order), Orders, Calls. Duplicates are merged on that page.
Past orders come in from files (Customers > Import order history) with fix, delete and Undo.

**A call list.** A manager makes a list from an imported file (filters: status, dates) and gives it to
callers with a daily target. Callers share the pool: Start calling gives the next number (held 30 minutes),
they record what happened, satisfaction and topics, and upload the recording or screenshot (`x-call-proof`,
checked by `CallProof`). The file goes to Google Drive right after saving. Managers follow the list in tabs
(Overview by dates, Numbers with filters, Settings) and download Print / PDF or Excel. Callers see today and
their call-backs under My calls; their history is its own page (My call history).

**One way to log a call, everywhere.** The call list, the order page (`x-phone-dial`, a panel over the page) and
Communication > Customer calls (a customer called or I will call; the number from the dial pad, Paste or a recent customer; a new caller can be saved as a customer) ask the same things: what happened
(or why they called), how happy, the recording or screenshot (any file, any result), a note. Nobody types a
duration: it is the recording's own length, else the clock since the call started. A started, unsaved call
follows the caller to every page (`x-call-live-bar`, kept in the browser) until it is saved.

**Sales report** (`SalesReport`, Analysis): Confirmed, Packed and Delivered side by side for the dates (each on its
own day), orders, money and kg / litres, up or down against the same number of days before, and what became of
them since (now cancelled, on hold, returned; an order held and confirmed again counts once). Below, for the chosen
step: where the orders came from (`channels()`: per channel, returning = an earlier order of the customer was
delivered, else new), bars by day (by month past 62 days), top items (out-of-stock flagged), categories. Every bar
and row opens its orders in one popup (`sales-report.orders` → `orders()`), an order opens inside it (desk embed);
All items opens there too. Since 2026-12-06 the portions are tabs (`?tab=` all = Summary (was All sales), team, time, items, categories;
`SalesReport::TABS`; the controller reads only the open tab's data). Only Summary shows the three steps as big cards
(tap: orders popup); the other tabs show them as one small row that only picks the step (owner 2026-12-06, so a tab's
own list is on the first screen); Packaging sheet sits under More. Print / PDF and Excel give the open tab for all
three steps (a part, or a sheet named "Confirmed Team", per step) from one table, `SalesReportController::portion()`: rows, then totals that are the step's tile to the
paisa (Items and By category close with `SalesReport::closing()`: items + delivery charge - discount + other lines =
the orders' `grand_total`). Excel from Summary has every tab of every step as a sheet. Money shows paisa when there are any
(`SalesReport::taka`). `SalesReportTest` checks every step x tab. The **My list** tab (watched products) was taken away 2026-12-06 (owner: managers do not need it, moderators
cannot open the report); its table `sales_watch_items` stays, empty and unused. How much
an item holds is `product_variants.size_qty / size_unit` (grams or ml), read from the names (`Units::sizeFromName`).

**Daily packaging sheet** (`SalesReportController::dailySheet`, the Packaging sheet button on the Sales report; it was the Daily sales sheet): every parcel
packed on the day (`orders.packed_at`), whenever its order came in, each with the day its order was placed; cancelled or held since:
struck out, not counted. An exchange parcel is listed, but the pieces paid by the exchange credit are not in the money
(only its delivery charge or a difference). Who took the parcels is the Handover's job and is not on the sheet (owner 2026-12-06). Below:
Confirmed, waiting to be packed now, and the orders on hold because of an item only (`STOCK_HOLDS`: stock, pre-order), each naming the item (the
packer's `stock_issue_reports` of this hold: Stock out, In godown and, since 2026-12-06, Damaged or wrong item all ask
which item, status `damaged` for the last; else the order's items out of stock or pre-order now, else the hold note); advance,
fake and customer holds are not on it. **Shop day:** the day runs to 6 the next morning
(`SalesReport::HANDOVER_DAY_ENDS`, `shopDay()`) for this sheet, the dashboard's Handed over card
(`SalesReport::stage('handed_over')`) and the Handover screen (open handover, `pickup_date`), so a rider who comes
after midnight still closes the day before.

**Out of stock needs two people** (owner 2026-12-06; `StockIssueService::askOut`, permission `products.stock_out`, given
to Manager; the Owner alone is enough, one tap marks it out): anyone else (packers, moderators) who taps Out of stock on Stock, Stock status, the Products
quick edit or the product form only asks: an open `stock_issue_reports` row with no order, shown on Missing-item reports
as Stock out request; the item stays in stock and keeps selling, nothing goes to the website. An approver's tap (or the
Missing-item decision) is one yes, kept on the item's open rows (`approved_by`, `approved_at`, `approved_restock_date`);
a second yes from a different approver marks it out (`setAvailability`, note "Approved by A and B"), here and on the
website. Same person twice is refused. In stock on the report (or the item set In stock) closes the plain asks and any
first yes; the askers are told. A typed stock count under one is an ask too; packing down to nothing stays automatic, as do
the Pre-order limit and the website product import. In stock and Pre-order stay one tap.

**Pause packaging** (`Packaging/PackagingPause`, `packaging_pauses`): a manager stops new orders reaching the packers'
list; calls, confirming and booking go on. Orders booked while paused stay Ready for packaging but are hidden from the
packers' list and To pack count (the packers are not told). Resume sets their packaging_sent_at to now.

**One definition per number** (audit of 19 Oct, `docs/AUDIT_2026-10-19.md`): confirmed / packed / delivered counts come
from `SalesReport::count` (first event per order; packed by packed_at), per-person delivered and return rates from
`KpiScorecard` (credited to who confirmed; partial counts as delivered), "waiting to be taken" from
`DeskService::whereWaiting`, the packers' list from `Packaging/PackingQueue`, status lists from `OrderStatus::group`,
phone search from `Phone::searchPrefix`, "at work" from `DeskService::atWork`, product search from
`App\Support\ProductSearch` (name/size/SKU, then short and long description, plus Settings > Search words groups such
as "খেজুর, dates, khejur"). Do not write a second copy of any of these.

**Packing sheet + label on** (`/packaging/sheet`, `shipment_labels.print_run/applied_at`): each label print gets a
print_run; the A4 sheet lists those orders in sticker order (label ID, items, COD, Packed and Label on boxes). The first
scan of a label marks it applied. Edits while packing need no manager (edit_policy free for ready_for_packaging, packed,
ready_for_pickup); OrderEditor sends an urgent order_needs_repack telling the packer: repack / replace the label /
print the new label, with the old and new label IDs. Scanning an old label names the new one.
Until the box is repacked (`packed_version < current_version`, the Repack tab), a red banner on top of /packaging
says how many orders were edited after packing. **For packer notes**: the order's note box (order page and Order
management) has Note / Chat / For packer; a For packer note goes to the history (note_type `packing`) and is gathered
on `orders.packer_note`, shown (phone numbers hidden) on the packing preview, the scan checklist and the A4 sheet.
Other notes never reach the packers. **Live list**: /packaging asks `packaging.pulse` every 30 s (the PackingQueue
counts plus boxes to open) and reloads when that changed, never while a checklist or card is open, rows are ticked or
someone is typing. Dashboard: "Waiting to be taken (nobody has it)" is the shared queue; a moderator's own parked
orders (advance to check, admin's yes) are the tile right after it.
Printing from the packaging list: Print on a row (one order, again if needed), tick rows + Print selected (several,
one print_run so the A4 sheet matches), or Print new labels (every label not printed yet). Every print, including
Courier booking's shipping.labels, goes through `Packaging/LabelPrinter` (current label first, one print_run).
The pause hides paused orders everywhere the packers look: list, JSON preview, A4 sheet, batch pick list, shop
Telegram digest and end-of-day summary. A packer may hold only the order they scanned (packaging group only);
hold-limit and advance-waiver requests are never decided by the person who asked.

**Upsell** (`Reports/UpsellReport`, `/upsell`): on a website order, while it is verified by call (New, Record verified,
No answer at the time of the edit), items added or more of one and the total went up; it counts for whoever made the
edit (order_amendments.requested_by). Entry and price fixes are not upsells. Earned = delivered; cancelled or returned
= lost. Managers (analysis.view) see everyone; staff see their own (also on My points).

**Delivery issues, who has them** (`DeliveryIssueService::whoHandles`, `reroute`): the order's person at work, else the
colleague at work with the fewest open issues, else managers; on a break or off shift they move on. Anyone working orders
may solve any open issue; solving a colleague's order's issue earns +4 (`issue_solved`).

**More holds** (`HoldLimitController`, `users.desk_hold_limit`): at the hold limit a person asks with a reason, a manager
sets their own number (More holds page, or Staff page).

**Ending a hold, one rule** (`OrderService::resumeTarget`): advance paid or allowed, stock back, or the button in Order
management. Confirmed when the order was confirmed before the hold, or was taken in a chat or call (confirmed in that
talk) with no rule asking for a person and no other open order of the customer; else Call (a website order nobody
has confirmed with the customer is never booked before a call).

**Communication stops by itself** after 15 minutes with no chat tap, call or order action (`ChatService::IDLE_MINUTES`),
counted to the last action + 5 minutes. It is checked when the person's page opens and before a tap, so it
works without cron; the cron (`desk:tick`) checks everyone too.

**`desk:tick` runs each step on its own** (`DeskTick::step`): a step that throws is logged as
"desk:tick step X failed" and the other steps (bookings, breaks, chat, digest) still run that minute.

**Customer merge** moves phones, addresses, fraud checks, orders, imported history and store credit
(`customer_credits` rows + `credit_balance`). **COD payout statements** are refused when the same file
(`courier_payouts.file_hash`) or the same reference was uploaded before.
**Steadfast payments are pulled, not only uploaded** (2026-12-07): `courier:pull-payouts` (hourly at :17, production
only, the real SteadfastDriver) reads Steadfast `payments` (10 a page, oldest first; last page in cache
`steadfast-payments-page`) and records each `paid` one newer than the newest `SFC-` payout through
`PayoutImporter::record` (reference = SFC id, file name "Steadfast (automatic)", totals = the payment's amount and
amount less total, so the statement shows what reached the bank). Processing ones wait. The dashboard's
"Paid by Steadfast" leaves out `PRE-CRM` (the old orders brought in on 1 Dec).

**Courier messages are never lost:** a Steadfast message is saved first, then applied after the response
(`CourierUpdateProcessor::applyEvent`, errors kept on the event). `desk:tick` retries open ones older than
2 minutes (`retryPending`, up to 5 tries, then closed with "Gave up after 5 tries"); the same message sent again
while its first copy is still open is applied, not refused. Ad events left "queued" for 10 minutes are sent by
`TrackingSender::retryStuck` (same tick).

---

## 8. Known overlaps to review

Places that may do the same job twice; to be checked and merged where they are real duplicates:
Order activity / Order management / Control room / All orders; Parcel status (was Hotline) / Delivery issues / rider calls;
Returns / Return report; KPI / Scorecard / Team Activity / Packers / My points; Stock count / Stock status;
the call screens now share one way of logging a call (see section 7). Rider calls: Parcel status and Communication > Rider calls save through the same RiderCallService (one parcel lookup, one rider_calls table).

---

## Credits

Built by the **Top5Way** team.

| Role | Name |
|---|---|
| Idea and product owner | Abdul Kadher Akib |
| Lead developer | Hijbullah |
| Developer | Enan |
| Junior developers | Mitun, Tonmoy |

- 2026-12-07: Packers get a popup (Bangla, beep, 30s pulse) on /packaging when an order they hold is cancelled or taken back (notification order_unpack_needed). Customer cancelled after handover: x-return-ask on the order page (orders.return-ask, orders.courier-told; orders.return_asked_* and courier_told_* columns; notification courier_return_needed to managers; a delivery after the ask alerts them too).
- 2026-12-12: Returns To receive goes by the return day (last order_events move to returned/partial_delivered), newest first, a heading per day with its count; Receive button per row (return-open event opens the scan form); Returned on filter (from/to). Ad dollars has a Summary tab (s_from/s_to, this month by default): bought, taka, average rate, by vendor, ads spent from ad_spend_daily.bdt_cost.
