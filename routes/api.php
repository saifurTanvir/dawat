<?php

use App\Http\Controllers\Api\MessengerWebhookController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AppController;
use App\Http\Controllers\Api\V1\ApplyController;
use App\Http\Controllers\Api\V1\AreaController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\CommentController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\CookedLatelyController;
use App\Http\Controllers\Api\V1\FeedController;
use App\Http\Controllers\Api\V1\GeocodeController;
use App\Http\Controllers\Api\V1\GuestMealController;
use App\Http\Controllers\Api\V1\HistoryController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\ImpersonationController;
use App\Http\Controllers\Api\V1\KitchenContactController;
use App\Http\Controllers\Api\V1\KitchenController;
use App\Http\Controllers\Api\V1\KitchenSettingsController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\My\CookDayController;
use App\Http\Controllers\Api\V1\My\CustomerDayController;
use App\Http\Controllers\Api\V1\My\LoyaltyController;
use App\Http\Controllers\Api\V1\My\MealCalculatorController;
use App\Http\Controllers\Api\V1\My\MyBookingController;
use App\Http\Controllers\Api\V1\My\MyMenuController;
use App\Http\Controllers\Api\V1\My\MyMenuNoticeController;
use App\Http\Controllers\Api\V1\My\MyPostController;
use App\Http\Controllers\Api\V1\My\MySalesController;
use App\Http\Controllers\Api\V1\My\PriceGuideController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PostController;
use App\Http\Controllers\Api\V1\PostShowController;
use App\Http\Controllers\Api\V1\PushController;
use App\Http\Controllers\Api\V1\QrController;
use App\Http\Controllers\Api\V1\RegularController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ShahidarApplicationController;
use App\Http\Controllers\Api\V1\ShahidarController;
use App\Http\Controllers\Api\V1\ShahidarDropController;
use App\Http\Controllers\Api\V1\ShahidarHomeController;
use App\Http\Controllers\Api\V1\ShahidarKitchenController;
use App\Http\Controllers\Api\V1\StickerController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Every client (the PWA today, a native app later) talks to these routes.
| Breaking changes go to a new /api/v2 group instead of changing v1.
*/

// F80: Meta's Messenger webhook (https://dawat.cloud/api/webhooks/messenger).
Route::get('/webhooks/messenger', [MessengerWebhookController::class, 'verify'])->middleware('throttle:30,1')->name('webhooks.messenger.verify');
Route::post('/webhooks/messenger', [MessengerWebhookController::class, 'receive'])->middleware('throttle:600,1')->name('webhooks.messenger');
// F255: Meta's WhatsApp Cloud API webhook (https://dawat.cloud/api/webhooks/whatsapp).
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1')->name('webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:600,1')->name('webhooks.whatsapp');

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('/ping', fn () => ['ok' => true, 'app' => config('app.name')])->name('ping');
    Route::get('/areas', [AreaController::class, 'index'])->name('areas.index');
    Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
    Route::get('/push/key', [PushController::class, 'key'])->name('push.key');
    // Owner (24 Dec): the store apps
    Route::get('/app-config', [AppController::class, 'config'])->name('app.config');
    Route::match(['get', 'post'], '/app-update/{app}', [AppController::class, 'update'])->middleware('throttle:60,1')->name('app.update');

    // F12–F14: what buyers see. Public, so a QR scan works without signing in.
    // F53: apply to work as a shahidar (public)
    Route::get('/shahidar-applications/options', [ShahidarApplicationController::class, 'options'])->middleware('throttle:feed')->name('shahidar-applications.options');
    Route::post('/shahidar-applications', [ShahidarApplicationController::class, 'store'])->middleware('throttle:apply')->name('shahidar-applications.store');
    // F168: a cook or a regular customer applies with just a number — no SMS code yet
    Route::post('/apply/cook', [ApplyController::class, 'cook'])->middleware('throttle:apply')->name('apply.cook');
    Route::post('/apply/regular', [ApplyController::class, 'regular'])->middleware('throttle:apply')->name('apply.regular');

    // F52: the first screen for new visitors
    Route::get('/home', HomeController::class)->middleware('throttle:feed')->name('home');
    Route::get('/feed', [FeedController::class, 'index'])->middleware('throttle:feed')->name('feed');
    // Owner, 3 Dec: real meals our cooks sent lately — photo, dish, what the customer paid
    Route::get('/cooked-lately', [CookedLatelyController::class, 'index'])->middleware('throttle:feed')->name('cooked-lately');
    // F15: printed QR codes
    Route::get('/qr/{code}', [QrController::class, 'show'])->middleware('throttle:feed')->name('qr.show');
    // F16, F18: call / message / share — guests too; reveals the number only on tap
    Route::post('/posts/{post}/contact', [ContactController::class, 'store'])->middleware('throttle:contact')->name('posts.contact');
    // F17: one post (shared links) and its comments
    Route::get('/posts/{post}', PostShowController::class)->middleware('throttle:feed')->name('posts.show');
    Route::get('/posts/{post}/comments', [CommentController::class, 'index'])->middleware('throttle:feed')->name('posts.comments.index');

    // F27: scanning a box sticker (sign-in optional; strangers see nothing personal)
    Route::get('/stickers/{code}', [StickerController::class, 'show'])->middleware('throttle:feed')->name('stickers.show');
    // F67: the customer confirms with their SMS code, no sign-in.
    Route::post('/stickers/{code}/confirm', [StickerController::class, 'confirm'])->middleware('throttle:otp')->name('stickers.confirm');

    // F1: phone + OTP sign-in
    Route::middleware('throttle:otp')->prefix('auth')->name('auth.')->group(function () {
        Route::post('/otp', [OtpController::class, 'request'])->middleware('throttle:otp-send')->name('otp');
        // F57: sign up without a code, or get a code when the account exists
        Route::post('/start', [OtpController::class, 'start'])->middleware('throttle:otp-send')->name('start');
        Route::post('/verify', [OtpController::class, 'verify'])->name('verify');
        // F50: when the SMS does not arrive
        Route::post('/link', [OtpController::class, 'link'])->name('link');
        Route::post('/no-code', [OtpController::class, 'noCode'])->name('no-code');
    });

    // F51: opening the app as someone else (the code comes from the admin or a shahidar)
    Route::post('/impersonate/claim', [ImpersonationController::class, 'claim'])->middleware('throttle:otp')->name('impersonate.claim');

    Route::middleware(['auth:sanctum', 'active', 'impersonation'])->group(function () {
        Route::post('/impersonate/end', [ImpersonationController::class, 'end'])->name('impersonate.end');
        Route::post('/auth/logout', [OtpController::class, 'logout'])->name('auth.logout');
        Route::get('/me', [MeController::class, 'show'])->name('me');
        // F62: find a home pin from an address or a map link
        Route::get('/geocode', GeocodeController::class)->middleware('throttle:20,1')->name('geocode');
        // F66: the 🔔 list
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('/notifications/unread', [NotificationController::class, 'unread'])->name('notifications.unread');
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id')->name('notifications.read');
        Route::post('/push/subscribe', [PushController::class, 'subscribe'])->middleware('throttle:comments')->name('push.subscribe');
        Route::post('/push/device', [AppController::class, 'device'])->middleware('throttle:comments')->name('push.device');
        Route::delete('/push/device', [AppController::class, 'forgetDevice'])->name('push.device.forget');
        Route::post('/me/delete-request', [AppController::class, 'requestDeletion'])->middleware('throttle:otp')->name('me.delete-request');
        Route::delete('/push/subscribe', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
        Route::patch('/me', [MeController::class, 'update'])->name('me.update');
        Route::put('/me/contact-hours', [MeController::class, 'contactHours'])->name('me.contact-hours');

        // F3: become a cook (pending until an admin approves)
        Route::get('/kitchen', [KitchenController::class, 'show'])->name('kitchen.show');
        Route::post('/kitchen', [KitchenController::class, 'store'])->name('kitchen.store');
        // F4–F5: location, area and contact preferences
        Route::patch('/kitchen', [KitchenController::class, 'update'])->name('kitchen.update');
        // F151: her own settings — address, home pin (area follows it), more numbers
        Route::get('/kitchen/settings', [KitchenSettingsController::class, 'show'])->name('kitchen.settings.show');
        Route::put('/kitchen/settings/address', [KitchenSettingsController::class, 'address'])->middleware('throttle:comments')->name('kitchen.settings.address');
        Route::put('/kitchen/settings/location', [KitchenSettingsController::class, 'location'])->middleware('throttle:comments')->name('kitchen.settings.location');
        Route::post('/kitchen/phones', [KitchenSettingsController::class, 'addPhone'])->name('kitchen.phones.store');
        Route::delete('/kitchen/phones/{phone}', [KitchenSettingsController::class, 'removePhone'])->whereNumber('phone')->name('kitchen.phones.destroy');
        // F5: another contact number, confirmed by OTP or by an admin
        Route::post('/kitchen/contact', [KitchenContactController::class, 'store'])->middleware(['throttle:otp', 'throttle:otp-send'])->name('kitchen.contact.store');
        Route::post('/kitchen/contact/verify', [KitchenContactController::class, 'verify'])->middleware('throttle:otp')->name('kitchen.contact.verify');
        Route::delete('/kitchen/contact', [KitchenContactController::class, 'destroy'])->name('kitchen.contact.destroy');

        // F6–F9: publish a post
        Route::post('/posts', [PostController::class, 'store'])->name('posts.store');

        // F20: AI suggestions while writing a post (approved cooks only)
        Route::middleware(['can:publish-posts', 'throttle:ai'])->prefix('ai')->name('ai.')->group(function () {
            Route::post('/photo', [AiController::class, 'photo'])->name('photo');
            Route::post('/note', [AiController::class, 'note'])->name('note');
        });

        // F10: the cook's own posts
        Route::get('/my/posts', [MyPostController::class, 'index'])->name('my.posts.index');
        Route::patch('/my/posts/{post}', [MyPostController::class, 'update'])->name('my.posts.update');
        Route::post('/my/posts/{post}/sold-out', [MyPostController::class, 'soldOut'])->name('my.posts.sold-out');

        // F29: "নিতে চাই" — one-off orders from the feed
        Route::post('/posts/{post}/orders', [OrderController::class, 'store'])->middleware('throttle:comments')->name('posts.orders.store');
        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');

        // F26: the cook's regular bookings today
        // Simple cook journey (staging first): আজকের কাজ, টাকার হিসাব, পাওয়া টাকা.
        Route::get('/my/day', [CookDayController::class, 'show'])->name('my.day');
        Route::put('/my/day/tomorrow', [CookDayController::class, 'tomorrow'])->name('my.day.tomorrow');
        Route::post('/my/day/menu', [CookDayController::class, 'menu'])->middleware(['can:publish-posts', 'throttle:comments'])->name('my.day.menu');
        Route::post('/my/day/public', [CookDayController::class, 'publicPost'])->middleware(['can:publish-posts', 'throttle:comments']);
        Route::post('/my/day/ready', [CookDayController::class, 'ready'])->middleware(['can:publish-posts', 'throttle:comments'])->name('my.day.ready');
        Route::get('/my/money', [CookDayController::class, 'money'])->name('my.money');
        Route::post('/my/money/received-all', [CookDayController::class, 'receivedAll'])->middleware('throttle:comments');
        Route::post('/my/money/{order}/received', [CookDayController::class, 'received'])->middleware('throttle:comments')->name('my.money.received');
        Route::post('/my/money/{order}/undo', [CookDayController::class, 'undo'])->middleware('throttle:comments')->name('my.money.undo');
        Route::get('/my/bookings', [MyBookingController::class, 'index'])->name('my.bookings.index');
        Route::post('/my/bookings/ready', [MyBookingController::class, 'ready'])->middleware('can:publish-posts')->name('my.bookings.ready');
        Route::post('/my/bookings/off', [MyBookingController::class, 'off'])->middleware('can:publish-posts')->name('my.bookings.off');
        // F43: daily menus that post themselves
        Route::get('/my/menus', [MyMenuController::class, 'index'])->name('my.menus.index');
        // F61: today's dish, told to the regular customer
        // F64: guest meals the customer asked for; no customer names.
        // F95: the area manager's coming for office boxes; "ready" or "10 more minutes"
        Route::get('/my/rounds', [MyBookingController::class, 'rounds'])->name('my.rounds.index');
        Route::post('/my/rounds/{stop}/reply', [MyBookingController::class, 'roundReply'])->middleware('throttle:comments')->name('my.rounds.reply');
        // F110: "got the boxes and the money", and when she takes her money
        Route::post('/my/rounds/{stop}/confirm', [MyBookingController::class, 'roundConfirm'])->middleware('throttle:comments')->name('my.rounds.confirm');
        Route::get('/my/pay-schedule', [MyBookingController::class, 'paySchedule'])->name('my.pay-schedule');
        Route::put('/my/pay-schedule', [MyBookingController::class, 'savePaySchedule'])->name('my.pay-schedule.save');
        Route::post('/my/payouts/{settlement}/confirm', [MyBookingController::class, 'payoutConfirm'])->middleware('throttle:comments')->name('my.payouts.confirm');
        Route::get('/my/guest-meals', [GuestMealController::class, 'forCook'])->name('my.guest-meals.index');
        Route::post('/my/guest-meals/{guest}/reply', [GuestMealController::class, 'reply'])->middleware('throttle:comments')->name('my.guest-meals.reply');
        // F145: which meal might sell for how much
        Route::get('/price-guide', [PriceGuideController::class, 'index'])->name('price-guide');
        // F175: build a plate and see its cost and a fair price
        Route::get('/my/meal-calculator', [MealCalculatorController::class, 'index'])->name('my.meal-calculator');
        Route::post('/my/meal-calculator/quote', [MealCalculatorController::class, 'quote'])->middleware('throttle:60,1')->name('my.meal-calculator.quote');
        Route::get('/my/menu-notices', [MyMenuNoticeController::class, 'index'])->name('my.menu-notices.index');
        Route::put('/my/menu-notices/{slot}', [MyMenuNoticeController::class, 'save'])->middleware('can:publish-posts')->name('my.menu-notices.save');
        // F47: sales, reviews and history
        Route::get('/my/sales', [MySalesController::class, 'index'])->name('my.sales');
        Route::post('/my/reviews/{review}/reply', [MySalesController::class, 'reply'])->middleware('throttle:comments')->name('my.reviews.reply');
        Route::get('/my/history', [HistoryController::class, 'index'])->name('my.history');
        Route::post('/my/history/{order}/review', [HistoryController::class, 'review'])->middleware('throttle:comments')->name('my.history.review');
        // F44: before posting, where the plates will go
        Route::get('/my/posts/preview', [PostController::class, 'preview'])->name('my.posts.preview');
        Route::put('/my/menus/{slot}', [MyMenuController::class, 'save'])->middleware('can:publish-posts')->name('my.menus.save');
        Route::delete('/my/menus/{slot}', [MyMenuController::class, 'destroy'])->name('my.menus.destroy');
        // F29: the cook's one-off orders
        Route::post('/my/orders/{order}/decline', [MyBookingController::class, 'decline'])->name('my.orders.decline');
        Route::post('/my/orders/{order}/handed', [MyBookingController::class, 'handed'])->name('my.orders.handed');

        // F27: the shahidar's day
        Route::middleware('can:work-as-shahidar')->prefix('shahidar')->name('shahidar.')->group(function () {
            Route::get('/today', [ShahidarController::class, 'today'])->name('today');
            // Simple area-manager journey (staging): হাতের টাকা, আমার আয়, আমার মানুষ
            Route::get('/cash', [ShahidarHomeController::class, 'cash'])->name('cash');
            Route::post('/cash/handover', [ShahidarHomeController::class, 'handover'])->middleware('throttle:comments')->name('cash.handover'); // F186
            Route::get('/income', [ShahidarHomeController::class, 'income'])->name('income');
            Route::get('/people', [ShahidarHomeController::class, 'people'])->name('people');
            // F259: "ম্যাপ সেটআপ" — a customer's or a cook's pin from where he stands
            Route::get('/map-setup', [ShahidarHomeController::class, 'mapSetup'])->name('map-setup');
            Route::post('/map-setup/customers/{customer}', [ShahidarHomeController::class, 'mapCustomer'])->middleware('throttle:comments')->name('map-setup.customer');
            Route::post('/map-setup/kitchens/{kitchen}', [ShahidarHomeController::class, 'mapKitchen'])->middleware('throttle:comments')->name('map-setup.kitchen');
            Route::get('/boxes', [ShahidarHomeController::class, 'boxes'])->name('boxes');
            Route::get('/box-round/plan', [ShahidarHomeController::class, 'boxPlan'])->name('box-round.plan');
            Route::post('/box-round', [ShahidarHomeController::class, 'boxStart'])->middleware('throttle:comments')->name('box-round.start');
            Route::get('/box-rounds/{round}', [ShahidarHomeController::class, 'boxRound'])->name('box-rounds.show');
            Route::post('/box-rounds/{round}/finish', [ShahidarHomeController::class, 'boxFinish'])->name('box-rounds.finish');
            Route::post('/box-round/stops/{stop}/give', [ShahidarHomeController::class, 'boxGive'])->middleware('throttle:comments')->name('box-round.give');
            Route::post('/box-round/stops/{stop}/skip', [ShahidarHomeController::class, 'boxSkip'])->name('box-round.skip');
            Route::post('/kitchens/{kitchen}/boxes', [ShahidarHomeController::class, 'giveBoxes'])->middleware('throttle:comments')->name('kitchens.boxes');
            Route::delete('/boxes/{supply}', [ShahidarHomeController::class, 'undoBoxes'])->middleware('throttle:comments')->name('boxes.undo');
            Route::get('/kitchens/{kitchen}/day', [ShahidarHomeController::class, 'kitchenDay'])->name('kitchens.day');
            Route::post('/kitchens/{kitchen}/menu', [ShahidarHomeController::class, 'menu'])->middleware('throttle:comments')->name('kitchens.menu');
            Route::post('/kitchens/{kitchen}/override', [ShahidarHomeController::class, 'overrideKitchen'])->middleware('throttle:comments')->name('kitchens.override'); // F176
            Route::post('/customers/{customer}/override', [ShahidarHomeController::class, 'overrideCustomer'])->middleware('throttle:comments')->name('customers.override');
            Route::post('/orders/{order}/pickup', [ShahidarController::class, 'pickup'])->name('orders.pickup');
            Route::post('/bills/{bill}/collected', [ShahidarController::class, 'billCollected'])->middleware('throttle:comments')->name('bills.collected'); // F219
            // F79: named stickers printed before leaving (before {code}, so "printed" isn't read as a code)
            Route::post('/stickers/print', [ShahidarController::class, 'printStickers'])->middleware('throttle:comments')->name('stickers.print');
            Route::get('/stickers/printed', [ShahidarController::class, 'printedStickers'])->name('stickers.printed');
            Route::get('/stickers/{code}', [ShahidarController::class, 'scan'])->name('stickers.scan');
            // F68
            Route::post('/drops/{drop}/pickup', [ShahidarDropController::class, 'pickup'])->name('drops.pickup');
            // F95: the office round, house by house on the map
            Route::get('/drops/{drop}/round', [ShahidarDropController::class, 'round'])->name('drops.round');
            Route::post('/drops/{drop}/round/start', [ShahidarDropController::class, 'start'])->name('drops.round.start');
            Route::post('/drops/{drop}/round/stops/{stop}/later', [ShahidarDropController::class, 'later'])->name('drops.round.later');
            // F110: the evening return round — empty boxes back, cooks paid at the door
            Route::get('/drops/{drop}/return', [ShahidarDropController::class, 'round'])->name('drops.return');
            Route::post('/drops/{drop}/return/start', [ShahidarDropController::class, 'start'])->name('drops.return.start');
            Route::post('/drops/{drop}/return/stops/{stop}/later', [ShahidarDropController::class, 'later'])->name('drops.return.later');
            Route::post('/drops/{drop}/return/stops/{stop}/done', [ShahidarDropController::class, 'returned'])->name('drops.return.done');
            Route::post('/drops/{drop}/deliver', [ShahidarDropController::class, 'deliver'])->middleware('throttle:otp')->name('drops.deliver');
            Route::post('/drops/{drop}/receiver', [ShahidarDropController::class, 'receiver'])->middleware('throttle:comments')->name('drops.receiver'); // F182
            Route::post('/drops/{drop}/rider', [ShahidarDropController::class, 'rider'])->middleware('throttle:comments')->name('drops.rider');
            Route::post('/orders/{order}/deliver', [ShahidarController::class, 'deliver'])->middleware('throttle:otp')->name('orders.deliver');
            Route::post('/orders/{order}/fail', [ShahidarController::class, 'fail'])->name('orders.fail');
            Route::post('/orders/{order}/paid', [ShahidarController::class, 'paid'])->name('orders.paid');
            Route::post('/orders/{order}/skip', [ShahidarController::class, 'skip'])->name('orders.skip');
            Route::post('/orders/{order}/accept', [ShahidarController::class, 'accept'])->name('orders.accept');
            // F43: post today's food for a cook after a phone call
            Route::post('/kitchens/{kitchen}/posts', [ShahidarController::class, 'postFor'])->middleware('throttle:comments')->name('kitchens.posts');
            Route::get('/kitchens/{kitchen}/preview', [ShahidarController::class, 'preview'])->name('kitchens.preview');
            // F46: act for a cook
            Route::get('/kitchens/{kitchen}', [ShahidarKitchenController::class, 'show'])->name('kitchens.show');
            Route::post('/kitchens/{kitchen}/view-as', [ImpersonationController::class, 'shahidarStart'])->name('kitchens.view-as');
            Route::post('/kitchens/{kitchen}/ready', [ShahidarKitchenController::class, 'ready'])->name('kitchens.ready');
            // F110: pay a cook at her door from the cash he holds
            Route::post('/kitchens/{kitchen}/pay', [ShahidarKitchenController::class, 'pay'])->name('kitchens.pay');
            Route::post('/kitchens/{kitchen}/off', [ShahidarKitchenController::class, 'off'])->name('kitchens.off');
            Route::put('/kitchens/{kitchen}/menus/{slot}', [ShahidarKitchenController::class, 'saveMenu'])->name('kitchens.menus.save');
            // F61
            Route::put('/kitchens/{kitchen}/menu-notices/{slot}', [ShahidarKitchenController::class, 'saveNotice'])->name('kitchens.menu-notices.save');
            Route::get('/guest-meals', [GuestMealController::class, 'forShahidar'])->name('guest-meals.index');
            Route::post('/guest-meals/{guest}/cook', [GuestMealController::class, 'cookAnswered'])->name('guest-meals.cook');
            Route::get('/guest-meals/{guest}/posts', [GuestMealController::class, 'posts'])->name('guest-meals.posts');
            Route::post('/guest-meals/{guest}/arrange', [GuestMealController::class, 'arrange'])->name('guest-meals.arrange');
            Route::post('/guest-meals/{guest}/close', [GuestMealController::class, 'close'])->name('guest-meals.close');
            Route::post('/meal-choices/{choice}/handled', [ShahidarController::class, 'handleMealChoice'])->name('meal-choices.handled');
            Route::delete('/kitchens/{kitchen}/menus/{slot}', [ShahidarKitchenController::class, 'deleteMenu'])->name('kitchens.menus.destroy');
            Route::patch('/posts/{post}', [ShahidarKitchenController::class, 'updatePost'])->name('posts.update');
            Route::post('/posts/{post}/sold-out', [ShahidarKitchenController::class, 'soldOut'])->name('posts.sold-out');
            Route::post('/kitchen-orders/{order}/decline', [ShahidarKitchenController::class, 'decline'])->name('kitchen-orders.decline');
            Route::post('/kitchen-orders/{order}/handed', [ShahidarKitchenController::class, 'handed'])->name('kitchen-orders.handed');
            Route::post('/reviews/{review}/reply', [ShahidarKitchenController::class, 'reply'])->middleware('throttle:comments')->name('reviews.reply');
        });
        Route::post('/stickers/{code}/received', [StickerController::class, 'received'])->name('stickers.received');

        // Simple customer journey (staging): আজকের খাবার, টাকার হিসাব, দেওয়া টাকা, সেটিংস
        Route::get('/my/meals', [CustomerDayController::class, 'show'])->name('my.meals');
        Route::put('/my/meals/tomorrow', [CustomerDayController::class, 'tomorrow'])->middleware('throttle:comments');
        Route::post('/my/meals/orders/{order}/accept', [CustomerDayController::class, 'accept'])->middleware('throttle:comments');
        Route::get('/my/meals/settings', [CustomerDayController::class, 'settings']);
        Route::put('/my/meals/settings', [CustomerDayController::class, 'saveSettings'])->middleware('throttle:comments');
        Route::put('/my/meals/days/{date}', [CustomerDayController::class, 'day'])->middleware('throttle:comments');
        Route::get('/my/meals/money', [CustomerDayController::class, 'money']);
        Route::get('/my/loyalty', [LoyaltyController::class, 'show']); // owner, 30 Dec
        Route::post('/my/meals/money/paid-all', [CustomerDayController::class, 'paidAll'])->middleware('throttle:comments');
        Route::post('/my/meals/money/{order}/paid', [CustomerDayController::class, 'paid'])->middleware('throttle:comments');
        Route::post('/my/meals/money/{order}/undo', [CustomerDayController::class, 'undo'])->middleware('throttle:comments');

        // F25: regular home food (customer side)
        Route::get('/regular', [RegularController::class, 'show'])->name('regular.show');
        Route::get('/regular/bills', [RegularController::class, 'bills'])->name('regular.bills');
        Route::put('/regular', [RegularController::class, 'save'])->middleware('throttle:comments')->name('regular.save');
        // F26: skip today's box, days off
        Route::post('/regular/orders/{order}/skip', [RegularController::class, 'skip'])->name('regular.orders.skip');
        // F61: "আজ খাব না" / "এই খাবার খাব না"
        Route::get('/regular/guest-meals', [GuestMealController::class, 'mine'])->name('regular.guest-meals.index');
        Route::post('/regular/guest-meals', [GuestMealController::class, 'store'])->middleware('throttle:comments')->name('regular.guest-meals.store');
        Route::post('/regular/guest-meals/{guest}/cancel', [GuestMealController::class, 'cancel'])->middleware('throttle:comments')->name('regular.guest-meals.cancel');
        Route::post('/regular/choices', [RegularController::class, 'choose'])->middleware('throttle:comments')->name('regular.choices');
        Route::get('/regular/nearby', [RegularController::class, 'nearby'])->middleware('throttle:feed')->name('regular.nearby');
        Route::post('/regular/orders/{order}/accept', [RegularController::class, 'accept'])->name('regular.orders.accept');
        Route::post('/regular/pauses', [RegularController::class, 'pause'])->middleware('throttle:comments')->name('regular.pauses.store');
        Route::delete('/regular/pauses/{pause}', [RegularController::class, 'unpause'])->name('regular.pauses.destroy');

        // F17: comments and reports
        Route::post('/posts/{post}/comments', [CommentController::class, 'store'])->middleware('throttle:comments')->name('posts.comments.store');
        Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
        Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:comments')->name('reports.store');
    });
});
