<?php
declare(strict_types=1);

use App\Controllers\Admin\AuditController;
use App\Controllers\ManualPaymentController;
use App\Controllers\Admin\BackupsController;
use App\Controllers\Admin\DashboardController;
use App\Controllers\Admin\MenuController as AdminMenuController;
use App\Controllers\Admin\MessagesController;
use App\Controllers\Admin\NotificationsController;
use App\Controllers\Admin\OrdersController as AdminOrdersController;
use App\Controllers\Admin\PaymentsController as AdminPaymentsController;
use App\Controllers\Admin\SettingsController;
use App\Controllers\Admin\TablesController as AdminTablesController;
use App\Controllers\Admin\ApprovalsController;
use App\Controllers\Admin\FeedbackController as AdminFeedbackController;
use App\Controllers\Admin\FinanceController;
use App\Controllers\Admin\InsightsController;
use App\Controllers\Admin\PromotionsController;
use App\Controllers\Admin\PurchasingController;
use App\Controllers\Admin\ReportsController;
use App\Controllers\Admin\StockController;
use App\Controllers\Admin\UsersController;
use App\Controllers\AuthController;
use App\Controllers\CartController;
use App\Controllers\CheckoutController;
use App\Controllers\CounterController;
use App\Controllers\CustomerAccountController;
use App\Controllers\HomeController;
use App\Controllers\KitchenController;
use App\Controllers\LiveController;
use App\Controllers\MenuController;
use App\Controllers\OrdersController;
use App\Controllers\ProfileController;
use App\Controllers\TableBoardController;
use App\Controllers\TableLinkController;

/**
 * Every route of the application with the roles allowed on it.
 *
 * A route is [METHOD, path, [Controller, action], options].
 *   roles            who may open it; a signed-in user with another role gets 403
 *   guest            only for visitors who are not signed in
 *   csrf => false    for server-to-server calls that carry their own signature
 *   password_change  reachable while a first password change is pending
 */

$group = static function (string $prefix, array $options, array $routes): array {
    return array_map(
        static fn (array $route): array => [$route[0], $prefix . $route[1], $route[2], ($route[3] ?? []) + $options],
        $routes
    );
};

return [
    ['GET', '/', [HomeController::class, 'index']],
    ['GET', '/health', [HomeController::class, 'health']],
    ['GET', '/sw.js', [\App\Controllers\PwaController::class, 'worker']],
    ['GET', '/offline-shell', [\App\Controllers\PwaController::class, 'offline']],
    ['GET', '/.well-known/assetlinks.json', [\App\Controllers\PwaController::class, 'assetLinks']],
    ['GET', '/internal/jobs/run', [\App\Controllers\JobsController::class, 'run']],
    ['GET', '/privacy', [\App\Controllers\LegalController::class, 'privacy']],
    ['GET', '/terms', [\App\Controllers\LegalController::class, 'terms']],
    ['GET', '/robots.txt', [\App\Controllers\LegalController::class, 'robots']],

    // Table link and QR landing (P2-QR-01): /t/A3
    ['GET', '/t/{number}', [TableLinkController::class, 'open']],
    ['POST', '/t/{number}/guest', [TableLinkController::class, 'guest']],

    // Accounts and access
    ...$group('', ['guest' => true], [
        ['GET', '/first-run', [\App\Controllers\FirstRunController::class, 'form']],
        ['POST', '/first-run', [\App\Controllers\FirstRunController::class, 'create']],
        ['GET', '/sign-in', [AuthController::class, 'signIn']],
        ['POST', '/sign-in', [AuthController::class, 'attemptSignIn']],
        ['POST', '/sign-in/otp', [AuthController::class, 'requestOtp']],
        ['GET', '/sign-in/otp', [AuthController::class, 'otpForm']],
        ['POST', '/sign-in/otp/resend', [AuthController::class, 'resendSignInOtp']],
        ['POST', '/sign-in/otp/verify', [AuthController::class, 'verifyOtp']],
        ['GET', '/sign-up', [AuthController::class, 'signUp']],
        ['POST', '/sign-up', [AuthController::class, 'attemptSignUp']],
        ['GET', '/sign-up/verify', [AuthController::class, 'signUpVerifyForm']],
        ['POST', '/sign-up/verify', [AuthController::class, 'signUpVerify']],
        ['POST', '/sign-up/resend', [AuthController::class, 'signUpResend']],
        ['GET', '/forgot-password', [AuthController::class, 'forgot']],
        ['POST', '/forgot-password', [AuthController::class, 'attemptForgot']],
        ['GET', '/forgot-password/verify', [AuthController::class, 'forgotVerifyForm']],
        ['POST', '/forgot-password/verify', [AuthController::class, 'forgotVerify']],
        ['POST', '/forgot-password/resend', [AuthController::class, 'forgotResend']],
        ['GET', '/reset-password', [AuthController::class, 'resetForm']],
        ['POST', '/reset-password', [AuthController::class, 'reset']],
    ]),
    // Google round trip: also used while signed in (profile linking), so not guest-only.
    ['GET', '/two-factor', [\App\Controllers\TwoFactorController::class, 'challengeForm']],
    ['POST', '/two-factor', [\App\Controllers\TwoFactorController::class, 'challenge']],
    ['POST', '/two-factor/cancel', [\App\Controllers\TwoFactorController::class, 'cancel']],
    ['GET', '/auth/google', [AuthController::class, 'google']],
    ['GET', '/auth/google/callback', [AuthController::class, 'googleCallback']],
    ['GET', '/sign-up/google', [AuthController::class, 'googleSignUp'], ['guest' => true]],
    ['POST', '/sign-out', [AuthController::class, 'signOut']],
    ['GET', '/change-password', [AuthController::class, 'changePasswordForm'], ['password_change' => true]],
    ['POST', '/change-password', [AuthController::class, 'changePassword'], ['password_change' => true]],
    ['GET', '/waiting-for-approval', [AuthController::class, 'waiting']],

    ...$group('/profile', ['roles' => ['customer', 'order_taker', 'kitchen_staff', 'admin']], [
        ['GET', '', [ProfileController::class, 'show']],
        ['POST', '/details', [ProfileController::class, 'updateDetails']],
        ['POST', '/password', [ProfileController::class, 'updatePassword']],
        ['POST', '/mobile', [ProfileController::class, 'requestMobileChange']],
        ['GET', '/mobile/verify', [ProfileController::class, 'mobileVerifyForm']],
        ['POST', '/mobile/verify', [ProfileController::class, 'verifyMobileChange']],
        ['POST', '/mobile/resend', [ProfileController::class, 'resendMobileChange']],
        ['GET', '/two-factor', [\App\Controllers\TwoFactorController::class, 'show']],
        ['POST', '/two-factor/enable', [\App\Controllers\TwoFactorController::class, 'enable']],
        ['POST', '/two-factor/disable', [\App\Controllers\TwoFactorController::class, 'disable']],
        ['GET', '/google/link', [ProfileController::class, 'linkGoogle']],
        ['POST', '/google/unlink', [ProfileController::class, 'unlinkGoogle']],
        ['POST', '/sessions/{id}/end', [ProfileController::class, 'endSession']],
        ['POST', '/sessions/end-others', [ProfileController::class, 'endOtherSessions']],
    ]),

    // Customer app
    ...$group('', ['roles' => ['customer']], [
        ['GET', '/home', [HomeController::class, 'customerHome']],
        ['GET', '/menu', [MenuController::class, 'index']],
        ['GET', '/menu/items/{id}', [MenuController::class, 'show']],
        ['GET', '/cart', [CartController::class, 'show']],
        ['POST', '/cart/items', [CartController::class, 'add']],
        ['POST', '/cart/items/{id}', [CartController::class, 'update']],
        ['POST', '/cart/items/{id}/remove', [CartController::class, 'remove']],
        ['POST', '/cart/empty', [CartController::class, 'empty']],
        ['GET', '/checkout', [CheckoutController::class, 'show']],
        ['POST', '/checkout/accept-price', [CheckoutController::class, 'acceptPrice']],
        ['POST', '/orders', [CheckoutController::class, 'place']],
        ['GET', '/orders', [OrdersController::class, 'index']],
        ['GET', '/orders/{token}', [OrdersController::class, 'show']],
        ['POST', '/orders/{token}/cancel', [OrdersController::class, 'cancel']],
        ['POST', '/orders/{token}/items/{id}', [OrdersController::class, 'updateItem']],
        ['GET', '/orders/{token}/add-more', [OrdersController::class, 'addMore']],
        ['POST', '/orders/{token}/add-cart', [OrdersController::class, 'addCart']],
        ['POST', '/orders/{token}/add-stop', [OrdersController::class, 'addStop']],
        ['POST', '/orders/{token}/pay', [CheckoutController::class, 'payAgain']],
        ['GET', '/orders/{token}/pay-manual', [ManualPaymentController::class, 'show']],
        ['POST', '/orders/{token}/pay-manual', [ManualPaymentController::class, 'submit']],
        ['GET', '/payments/return', [CheckoutController::class, 'paymentReturn']],
        ['GET', '/menu/combos/{id}', [MenuController::class, 'combo']],
        ['POST', '/menu/items/{id}/favourite', [CustomerAccountController::class, 'toggleFavourite']],
        ['POST', '/cart/combos', [CartController::class, 'addCombo']],
        ['POST', '/orders/{token}/reorder', [OrdersController::class, 'reorder']],
        ['GET', '/orders/{token}/receipt', [CustomerAccountController::class, 'receipt']],
        ['POST', '/orders/{token}/receipt/email', [CustomerAccountController::class, 'emailReceipt']],
        ['POST', '/orders/{token}/feedback', [CustomerAccountController::class, 'feedback']],
        ['GET', '/wallet', [CustomerAccountController::class, 'wallet']],
        ['POST', '/wallet/top-up', [CustomerAccountController::class, 'topUp']],
        ['GET', '/loyalty', [CustomerAccountController::class, 'loyalty']],
        ['GET', '/notifications', [CustomerAccountController::class, 'notifications']],
        ['POST', '/notifications/{id}/read', [CustomerAccountController::class, 'notificationRead']],
        ['POST', '/notifications/read-all', [CustomerAccountController::class, 'notificationsReadAll']],
        ['GET', '/favourites', [CustomerAccountController::class, 'favourites']],
        ['GET', '/groups', [CustomerAccountController::class, 'groups']],
        ['POST', '/groups', [CustomerAccountController::class, 'createGroup']],
        ['POST', '/groups/join', [CustomerAccountController::class, 'joinGroup']],
        ['GET', '/groups/{token}', [CustomerAccountController::class, 'group']],
        ['POST', '/groups/{token}/items', [CustomerAccountController::class, 'groupAddItem']],
        ['POST', '/groups/{token}/items/{itemId}/remove', [CustomerAccountController::class, 'groupRemoveItem']],
        ['POST', '/groups/{token}/pay', [CustomerAccountController::class, 'groupPay']],
        ['POST', '/groups/{token}/close', [CustomerAccountController::class, 'groupClose']],
    ]),
    ['POST', '/staff/clock', [\App\Controllers\Admin\StaffHrController::class, 'clock'], ['roles' => ['order_taker', 'kitchen_staff', 'admin']]],
    ['POST', '/profile/offers', [\App\Controllers\OffersController::class, 'update'], ['roles' => ['customer']]],
    ['POST', '/push/subscribe', [\App\Controllers\PushController::class, 'subscribe'], ['roles' => ['customer']]],
    ['POST', '/push/unsubscribe', [\App\Controllers\PushController::class, 'unsubscribe'], ['roles' => ['customer']]],
    ['POST', '/language', [CustomerAccountController::class, 'language'], ['roles' => ['customer', 'order_taker', 'kitchen_staff', 'admin']]],

    // Payment gateway (mock gateway pages and the signed server-to-server callback)
    ['GET', '/gateway/mock/pay/{reference}', [\App\Controllers\MockGatewayController::class, 'show']],
    ['POST', '/gateway/mock/pay/{reference}', [\App\Controllers\MockGatewayController::class, 'decide']],
    ['POST', '/api/payments/webhook/{gateway}', [\App\Controllers\PaymentWebhookController::class, 'handle'], ['csrf' => false]],

    // Counter (Order Taker)
    ...$group('/counter', ['roles' => ['order_taker']], [
        ['GET', '', [CounterController::class, 'queue']],
        ['GET', '/orders/new', [CounterController::class, 'newOrder']],
        ['POST', '/orders', [CounterController::class, 'createOrder']],
        ['GET', '/cash', [CounterController::class, 'cash']],
        ['GET', '/menu', [CounterController::class, 'menu']],
        ['POST', '/messages', [CounterController::class, 'sendMessage']],
        ['POST', '/handover', [CounterController::class, 'handover']],
        ['POST', '/acknowledge', [CounterController::class, 'acknowledge']],
        ['GET', '/shift', [CounterController::class, 'shift']],
        ['POST', '/shift/open', [CounterController::class, 'openShift']],
        ['POST', '/shift/close', [CounterController::class, 'closeShift']],
        ['GET', '/shift/report', [CounterController::class, 'shiftReport']],
        ['POST', '/pin', [CounterController::class, 'setPin']],
        ['POST', '/wallet/top-up', [CounterController::class, 'walletTopUp']],
        ['POST', '/orders/{id}/refund', [CounterController::class, 'refund']],
        ['GET', '/orders/{id}/add-items', [\App\Controllers\OrderChangesController::class, 'form']],
        ['POST', '/orders/{id}/add-items', [\App\Controllers\OrderChangesController::class, 'store']],
        ['POST', '/orders/{id}/override-cancel', [CounterController::class, 'overrideCancel']],
        ['POST', '/orders/{id}/rush', [CounterController::class, 'rush']],
        ['POST', '/orders/{id}/move-table', [CounterController::class, 'moveTable']],
        ['POST', '/tables/merge', [CounterController::class, 'mergeTables']],
        ['GET', '/tables', [CounterController::class, 'tables']],
        ['GET', '/orders/{id}/receipt', [CounterController::class, 'receipt']],
        ['GET', '/offline', [CounterController::class, 'offline']],
        ['GET', '/payments/{id}/proof', [ManualPaymentController::class, 'proof']],
        ['POST', '/payments/{id}/approve', [ManualPaymentController::class, 'approve']],
        ['POST', '/payments/{id}/reject', [ManualPaymentController::class, 'reject']],
    ]),
    ...$group('/api/counter', ['roles' => ['order_taker']], [
        ['POST', '/offline/sync', [CounterController::class, 'offlineSync']],
        ['GET', '/queue', [CounterController::class, 'queueData']],
        ['GET', '/menu', [CounterController::class, 'menuData']],
        ['GET', '/shelf', [CounterController::class, 'shelfData']],
        ['POST', '/orders', [CounterController::class, 'storeOrder']],
        ['POST', '/orders/{id}/cash', [CounterController::class, 'takeCash']],
        ['POST', '/orders/{id}/complete', [CounterController::class, 'complete']],
        ['POST', '/orders/{id}/notes', [CounterController::class, 'addNote']],
        ['POST', '/orders/{id}/call', [CounterController::class, 'callKitchen']],
    ]),

    // Kitchen board (Kitchen Staff, and the Admin through ADO-06)
    ['GET', '/kitchen', [KitchenController::class, 'board'], ['roles' => ['kitchen_staff', 'admin']]],
    ['GET', '/kitchen/orders/{id}/ticket', [KitchenController::class, 'ticket'], ['roles' => ['kitchen_staff', 'admin']]],
    ['GET', '/kitchen/stock', [KitchenController::class, 'stock'], ['roles' => ['kitchen_staff', 'admin']]],
    ['GET', '/kitchen/wastage', [KitchenController::class, 'wastage'], ['roles' => ['kitchen_staff', 'admin']]],
    ...$group('/kitchen', ['roles' => ['kitchen_staff']], [
        ['POST', '/stock/{id}/flag-low', [KitchenController::class, 'flagLow']],
        ['POST', '/wastage', [KitchenController::class, 'logWastage']],
        ['POST', '/sold-out', [KitchenController::class, 'toggleSoldOut']],
        ['POST', '/messages', [KitchenController::class, 'sendMessage']],
        ['POST', '/reports', [KitchenController::class, 'reportItem']],
        ['POST', '/handover', [KitchenController::class, 'handover']],
        ['POST', '/acknowledge', [KitchenController::class, 'acknowledge']],
    ]),
    ...$group('/api/kitchen', ['roles' => ['kitchen_staff', 'admin']], [
        ['GET', '/board', [KitchenController::class, 'boardData']],
        ['POST', '/items/{id}/status', [KitchenController::class, 'itemStatus']],
        ['POST', '/menu/{id}/sold-out', [KitchenController::class, 'setSoldOut']],
        ['POST', '/orders/{id}/call/acknowledge', [KitchenController::class, 'acknowledgeCall']],
    ]),

    // Table board for staff
    ['GET', '/tables', [TableBoardController::class, 'index'], ['roles' => ['order_taker', 'admin']]],
    ['GET', '/api/tables/board', [TableBoardController::class, 'data'], ['roles' => ['order_taker', 'admin']]],

    // Live event feed for every signed-in screen
    ['GET', '/api/live', [LiveController::class, 'poll'], ['roles' => ['customer', 'order_taker', 'kitchen_staff', 'admin']]],

    ['GET', '/payments/qr/{method}', [ManualPaymentController::class, 'qr'], ['roles' => ['customer', 'order_taker', 'admin']]],
    // Admin console
    ['GET', '/admin', [DashboardController::class, 'index'], ['roles' => ['admin']]],
    ...$group('/admin', ['roles' => ['admin']], [
        ['GET', '/orders', [AdminOrdersController::class, 'index']],
        ['GET', '/orders/{token}', [AdminOrdersController::class, 'show']],
        ['POST', '/orders/{token}/confirm-payment', [AdminOrdersController::class, 'confirmPayment']],
        ['POST', '/orders/{token}/cancel', [AdminOrdersController::class, 'cancel']],
        ['POST', '/orders/{token}/complete', [AdminOrdersController::class, 'complete']],
        ['GET', '/payments', [AdminPaymentsController::class, 'index']],
        ['GET', '/payments/{id}/proof', [ManualPaymentController::class, 'proof']],
        ['POST', '/payments/{id}/approve', [ManualPaymentController::class, 'approve']],
        ['POST', '/payments/{id}/reject', [ManualPaymentController::class, 'reject']],
        ['POST', '/settings/manual-payments', [SettingsController::class, 'manualPayments']],
        ['GET', '/kitchen', [KitchenController::class, 'board']],

        ['GET', '/users', [UsersController::class, 'index']],
        ['GET', '/users/new', [UsersController::class, 'create']],
        ['POST', '/users', [UsersController::class, 'store']],
        ['GET', '/users/import', [UsersController::class, 'importForm']],
        ['POST', '/users/import/preview', [UsersController::class, 'importPreview']],
        ['POST', '/users/import', [UsersController::class, 'import']],
        ['GET', '/users/export', [UsersController::class, 'export']],
        ['GET', '/users/{id}', [UsersController::class, 'edit']],
        ['POST', '/users/{id}', [UsersController::class, 'update']],
        ['POST', '/users/{id}/deactivate', [UsersController::class, 'deactivate']],
        ['POST', '/users/{id}/reactivate', [UsersController::class, 'reactivate']],
        ['POST', '/users/{id}/reset-password', [UsersController::class, 'resetPassword']],
        ['POST', '/users/{id}/approve', [UsersController::class, 'approve']],
        ['POST', '/users/{id}/google/unlink', [UsersController::class, 'unlinkGoogle']],
        ['POST', '/users/{id}/delete', [UsersController::class, 'delete']],

        ['GET', '/menu', [AdminMenuController::class, 'index']],
        ['GET', '/menu/items/new', [AdminMenuController::class, 'createItem']],
        ['POST', '/menu/items', [AdminMenuController::class, 'storeItem']],
        ['GET', '/menu/items/{id}', [AdminMenuController::class, 'editItem']],
        ['POST', '/menu/items/{id}', [AdminMenuController::class, 'updateItem']],
        ['POST', '/menu/items/{id}/duplicate', [AdminMenuController::class, 'duplicateItem']],
        ['POST', '/menu/items/{id}/deactivate', [AdminMenuController::class, 'deactivateItem']],
        ['POST', '/menu/items/{id}/restore', [AdminMenuController::class, 'restoreItem']],
        ['POST', '/menu/items/{id}/delete', [AdminMenuController::class, 'deleteItem']],
        ['POST', '/menu/items/{id}/sold-out', [AdminMenuController::class, 'toggleSoldOut']],
        ['GET', '/menu/import', [AdminMenuController::class, 'importForm']],
        ['POST', '/menu/import/preview', [AdminMenuController::class, 'importPreview']],
        ['POST', '/menu/import', [AdminMenuController::class, 'import']],
        ['GET', '/menu/export', [AdminMenuController::class, 'export']],
        ['POST', '/menu/categories', [AdminMenuController::class, 'storeCategory']],
        ['POST', '/menu/categories/{id}', [AdminMenuController::class, 'updateCategory']],
        ['POST', '/menu/categories/{id}/delete', [AdminMenuController::class, 'deleteCategory']],
        ['POST', '/menu/categories/{id}/hide', [AdminMenuController::class, 'hideCategory']],
        ['POST', '/menu/categories/{id}/show', [AdminMenuController::class, 'showCategory']],
        ['POST', '/menu/categories/{id}/deactivate', [AdminMenuController::class, 'deactivateCategory']],
        ['POST', '/menu/categories/{id}/restore', [AdminMenuController::class, 'restoreCategory']],
        ['POST', '/menu/option-groups', [AdminMenuController::class, 'storeGroup']],
        ['POST', '/menu/option-groups/{id}', [AdminMenuController::class, 'updateGroup']],
        ['POST', '/menu/option-groups/{id}/delete', [AdminMenuController::class, 'deleteGroup']],
        ['POST', '/menu/option-groups/{id}/deactivate', [AdminMenuController::class, 'deactivateGroup']],
        ['POST', '/menu/option-groups/{id}/restore', [AdminMenuController::class, 'restoreGroup']],
        ['POST', '/menu/tags', [AdminMenuController::class, 'storeTag']],
        ['POST', '/menu/tags/{id}', [AdminMenuController::class, 'updateTag']],
        ['POST', '/menu/tags/{id}/delete', [AdminMenuController::class, 'deleteTag']],
        ['POST', '/menu/reorder', [AdminMenuController::class, 'reorder']],

        ['GET', '/tables', [AdminTablesController::class, 'index']],
        ['POST', '/tables', [AdminTablesController::class, 'store']],
        // Area routes first: '/tables/{id}' would otherwise swallow '/tables/areas'.
        ['POST', '/tables/areas', [AdminTablesController::class, 'storeArea']],
        ['POST', '/tables/areas/{id}', [AdminTablesController::class, 'updateArea']],
        ['POST', '/tables/areas/{id}/delete', [AdminTablesController::class, 'deleteArea']],
        ['POST', '/tables/{id}', [AdminTablesController::class, 'update']],
        ['POST', '/tables/{id}/deactivate', [AdminTablesController::class, 'deactivate']],
        ['POST', '/tables/{id}/reactivate', [AdminTablesController::class, 'reactivate']],
        ['POST', '/tables/{id}/delete', [AdminTablesController::class, 'delete']],

        ['GET', '/messages', [MessagesController::class, 'index']],
        ['POST', '/messages', [MessagesController::class, 'send']],
        ['POST', '/handover', [MessagesController::class, 'handover']],

        ['GET', '/notifications', [NotificationsController::class, 'index']],
        ['POST', '/notifications/{id}/read', [NotificationsController::class, 'read']],
        ['POST', '/notifications/read-all', [NotificationsController::class, 'readAll']],

        ['POST', '/orders/{token}/refund', [AdminOrdersController::class, 'refund']],
        ['GET', '/orders/{token}/add-items', [\App\Controllers\OrderChangesController::class, 'form']],
        ['POST', '/orders/{token}/add-items', [\App\Controllers\OrderChangesController::class, 'store']],
        ['POST', '/orders/{token}/rush', [AdminOrdersController::class, 'rush']],
        ['POST', '/orders/{token}/move-table', [AdminOrdersController::class, 'moveTable']],
        ['GET', '/orders/{token}/receipt', [AdminOrdersController::class, 'receipt']],
        ['POST', '/users/{id}/order-block', [UsersController::class, 'orderBlock']],
        ['POST', '/users/{id}/reset-pin', [UsersController::class, 'resetPin']],
        ['GET', '/tables/qr-sheet', [AdminTablesController::class, 'qrSheet']],

        ['GET', '/stock', [StockController::class, 'index']],
        ['POST', '/stock', [StockController::class, 'store']],
        ['GET', '/stock/export', [StockController::class, 'export']],
        ['POST', '/stock/import', [StockController::class, 'import']],
        ['POST', '/stock/recipes/{menuItemId}', [StockController::class, 'recipe']],
        ['POST', '/stock/options/{optionId}', [StockController::class, 'optionIngredients']],
        ['POST', '/stock/batches/{id}/write-off', [StockController::class, 'writeOffBatch']],
        ['POST', '/stock/{id}', [StockController::class, 'update']],
        ['POST', '/stock/{id}/active', [StockController::class, 'active']],
        ['POST', '/stock/{id}/delete', [StockController::class, 'delete']],
        ['POST', '/stock/{id}/adjust', [StockController::class, 'adjust']],
        ['POST', '/stock/{id}/batches', [StockController::class, 'receiveBatch']],

        ['GET', '/finance', [FinanceController::class, 'index']],
        ['POST', '/finance/expenses', [FinanceController::class, 'storeExpense']],
        ['POST', '/finance/expenses/{id}', [FinanceController::class, 'updateExpense']],
        ['POST', '/finance/expenses/{id}/delete', [FinanceController::class, 'deleteExpense']],
        ['POST', '/finance/expense-categories', [FinanceController::class, 'storeCategory']],
        ['POST', '/finance/expense-categories/{id}', [FinanceController::class, 'updateCategory']],
        ['POST', '/finance/expense-categories/{id}/active', [FinanceController::class, 'categoryActive']],
        ['POST', '/finance/expense-categories/{id}/delete', [FinanceController::class, 'deleteCategory']],
        ['GET', '/finance/reconciliation', [FinanceController::class, 'reconciliation']],
        ['POST', '/finance/reconciliation/lock', [FinanceController::class, 'lockDay']],
        ['GET', '/finance/reconciliation/online.csv', [FinanceController::class, 'onlineCsv']],
        ['GET', '/finance/shifts', [FinanceController::class, 'shifts']],
        ['POST', '/finance/shifts/{id}/force-close', [FinanceController::class, 'forceCloseShift']],
        ['GET', '/finance/shifts/{id}/report', [FinanceController::class, 'shiftReport']],
        ['GET', '/finance/wallets', [FinanceController::class, 'wallets']],
        ['GET', '/finance/wallets/{userId}', [FinanceController::class, 'walletDetail']],
        ['POST', '/finance/wallets/{userId}/correct', [FinanceController::class, 'correctWallet']],
        ['POST', '/finance/wallets/{userId}/loyalty-correct', [FinanceController::class, 'correctLoyalty']],

        ['GET', '/approvals', [ApprovalsController::class, 'index']],
        ['POST', '/approvals/{id}/approve', [ApprovalsController::class, 'approve']],
        ['POST', '/approvals/{id}/reject', [ApprovalsController::class, 'reject']],

        ['GET', '/promotions', [PromotionsController::class, 'index']],
        ['POST', '/promotions/combos', [PromotionsController::class, 'storeCombo']],
        ['POST', '/promotions/combos/{id}', [PromotionsController::class, 'updateCombo']],
        ['POST', '/promotions/combos/{id}/active', [PromotionsController::class, 'comboActive']],
        ['POST', '/promotions/promos', [PromotionsController::class, 'storePromo']],
        ['POST', '/promotions/promos/{id}', [PromotionsController::class, 'updatePromo']],
        ['POST', '/promotions/promos/{id}/active', [PromotionsController::class, 'promoActive']],
        ['POST', '/promotions/happy-hours', [PromotionsController::class, 'storeHappyHour']],
        ['POST', '/promotions/happy-hours/{id}', [PromotionsController::class, 'updateHappyHour']],
        ['POST', '/promotions/happy-hours/{id}/active', [PromotionsController::class, 'happyHourActive']],

        ['GET', '/purchasing', [PurchasingController::class, 'index']],
        ['POST', '/purchasing/suppliers', [PurchasingController::class, 'storeSupplier']],
        ['POST', '/purchasing/suppliers/{id}', [PurchasingController::class, 'updateSupplier']],
        ['POST', '/purchasing/suppliers/{id}/active', [PurchasingController::class, 'supplierActive']],
        ['POST', '/purchasing/suppliers/{id}/delete', [PurchasingController::class, 'deleteSupplier']],
        ['POST', '/purchasing/purchase-orders', [PurchasingController::class, 'storePurchaseOrder']],
        ['POST', '/purchasing/purchase-orders/draft-low-stock', [PurchasingController::class, 'draftFromLowStock']],
        ['GET', '/purchasing/purchase-orders/{id}', [PurchasingController::class, 'purchaseOrder']],
        ['POST', '/purchasing/purchase-orders/{id}', [PurchasingController::class, 'updatePurchaseOrder']],
        ['POST', '/purchasing/purchase-orders/{id}/status', [PurchasingController::class, 'purchaseOrderStatus']],
        ['POST', '/purchasing/purchase-order-items/{id}/receive', [PurchasingController::class, 'receive']],
        ['POST', '/purchasing/wastage/{id}/review', [PurchasingController::class, 'reviewWastage']],

        ['GET', '/reports', [ReportsController::class, 'index']],
        ['GET', '/reports/schedules', [ReportsController::class, 'schedules']],
        ['POST', '/reports/schedules', [ReportsController::class, 'storeSchedule']],
        ['POST', '/reports/schedules/{id}', [ReportsController::class, 'updateSchedule']],
        ['POST', '/reports/schedules/{id}/delete', [ReportsController::class, 'deleteSchedule']],
        ['GET', '/reports/runs/{id}/download', [ReportsController::class, 'downloadRun']],
        ['GET', '/reports/{report}', [ReportsController::class, 'show']],
        ['GET', '/reports/{report}/export', [ReportsController::class, 'export']],

        ['GET', '/feedback', [AdminFeedbackController::class, 'index']],
        ['GET', '/insights', [InsightsController::class, 'index']],
        ['GET', '/staff-hr', [\App\Controllers\Admin\StaffHrController::class, 'index']],
        ['POST', '/staff-hr/roster', [\App\Controllers\Admin\StaffHrController::class, 'addRoster']],
        ['POST', '/staff-hr/roster/{id}/delete', [\App\Controllers\Admin\StaffHrController::class, 'deleteRoster']],
        ['GET', '/staff-hr/payroll.csv', [\App\Controllers\Admin\StaffHrController::class, 'payrollCsv']],
        ['POST', '/staff-hr/{id}/rate', [\App\Controllers\Admin\StaffHrController::class, 'rate']],
        ['GET', '/campaigns', [\App\Controllers\Admin\CampaignController::class, 'index']],
        ['POST', '/campaigns/send', [\App\Controllers\Admin\CampaignController::class, 'send']],
        ['GET', '/roles', [\App\Controllers\Admin\RolesController::class, 'index']],
        ['POST', '/roles', [\App\Controllers\Admin\RolesController::class, 'store']],
        ['POST', '/roles/{id}', [\App\Controllers\Admin\RolesController::class, 'update']],
        ['POST', '/roles/{id}/delete', [\App\Controllers\Admin\RolesController::class, 'delete']],
        ['GET', '/limits', [\App\Controllers\Admin\LimitsController::class, 'index']],
        ['GET', '/accounting', [\App\Controllers\Admin\AccountingController::class, 'index']],
        ['POST', '/accounting/post', [\App\Controllers\Admin\AccountingController::class, 'post']],
        ['GET', '/margins', [\App\Controllers\Admin\MarginController::class, 'index']],
        ['POST', '/insights/reorder/draft-po', [InsightsController::class, 'draftPo']],
        ['POST', '/insights/fraud/{id}/review', [InsightsController::class, 'reviewFlag']],
        ['POST', '/insights/fraud/scan', [InsightsController::class, 'scanFraud']],

        ['GET', '/audit', [AuditController::class, 'index']],
        ['GET', '/security', [\App\Controllers\Admin\SecurityController::class, 'show']],
        ['POST', '/security/disable-demo', [\App\Controllers\Admin\SecurityController::class, 'disableDemo']],
        ['GET', '/errors', [\App\Controllers\Admin\ErrorsController::class, 'index']],
        ['POST', '/errors/clear', [\App\Controllers\Admin\ErrorsController::class, 'clear']],
        ['POST', '/errors/run-jobs', [\App\Controllers\Admin\ErrorsController::class, 'runJobs']],
        ['GET', '/files', [\App\Controllers\Admin\FilesController::class, 'show']],
        ['GET', '/backups', [BackupsController::class, 'index']],
        ['POST', '/backups/run', [BackupsController::class, 'run']],
        ['GET', '/settings', [SettingsController::class, 'index']],
        ['POST', '/settings', [SettingsController::class, 'update']],
        ['POST', '/settings/payment-methods', [SettingsController::class, 'paymentMethods']],
    ]),
    ...$group('/api/admin', ['roles' => ['admin']], [
        ['GET', '/orders', [AdminOrdersController::class, 'data']],
        ['GET', '/orders/{token}', [AdminOrdersController::class, 'detail']],
        ['GET', '/presence', [MessagesController::class, 'presenceData']],
    ]),

    // JSON variants used by the page scripts
    ['GET', '/api/orders/{token}', [OrdersController::class, 'statusData'], ['roles' => ['customer']]],
    ['GET', '/api/cart', [CartController::class, 'data'], ['roles' => ['customer']]],
    ['GET', '/api/notifications/unread', [NotificationsController::class, 'unreadCount'], ['roles' => ['admin']]],
];
