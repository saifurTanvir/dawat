<?php

use App\Models\AppNotification;
use App\Models\OtpCode;
use App\Services\Calls\CallsNight;
use App\Services\Cx\CxIssues;
use App\Services\Settings\Cutoffs;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Delete OTP codes older than a day.
Schedule::command('model:prune', ['--model' => [OtpCode::class, AppNotification::class]])->daily();

// F11: close posts whose time is up.
Schedule::command('posts:expire')->everyFiveMinutes()->withoutOverlapping();

// F30: boxes held for a price answer that never came go back to the feed.
Schedule::command('orders:expire-asks')->everyMinute()->withoutOverlapping();

// F39: weekly bills on Saturday, monthly on the 1st, early morning in Dhaka.
Schedule::command('bills:issue')->dailyAt('07:10')->timezone('Asia/Dhaka')->withoutOverlapping();
// F221 (owner, 18 Dec): the day's account closes at 10pm; Saturday also the week, the last night also the month.
Schedule::command('pairings:temp')->everyTenMinutes()->withoutOverlapping(); // owner, 20 Dec: temporary cooks in and out
Schedule::command('money:close')->dailyAt('22:00')->timezone('Asia/Dhaka')->withoutOverlapping();

// F43: cooks' daily menus post themselves at their time.
Schedule::command('posts:daily-menus')->everyMinute()->withoutOverlapping();
// F61: from 8 am, daily menus tell regular customers what is cooking today.
Schedule::command('menus:announce')->everyFiveMinutes()->withoutOverlapping();

// F95: on office rounds, cooks hear about 30 minutes before the area manager comes.
Schedule::command('rounds:tick')->everyMinute()->withoutOverlapping();
// Simple cook journey: days off after midnight; the menu reminder and the posting of unsent menus
// run at the admin's times (admin → সময়সীমা; 9am and 10am by default).
Schedule::command('cook-days apply')->dailyAt('00:01')->timezone('Asia/Dhaka')->withoutOverlapping();
// Owner (24 Dec): the team's unfinished tasks go onto the new day's list.
Schedule::command('staff-tasks:carry')->dailyAt('00:02')->timezone('Asia/Dhaka')->withoutOverlapping();
// F248: repeating team tasks, each at its time
Schedule::command('staff-tasks:repeat')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('meetings:remind')->everyFiveMinutes()->withoutOverlapping(); // F246
Schedule::command('cook-days remind')->everyMinute()->when(fn () => Cutoffs::isNowForAnyone('menu_reminder'))->withoutOverlapping();
Schedule::command('cook-days close')->everyMinute()->when(fn () => Cutoffs::isNowForAnyone('menu_until'))->withoutOverlapping();
Schedule::command('cook-days publish')->everyMinute()->when(fn () => Cutoffs::isNowForAnyone('menu_publish'))->withoutOverlapping(); // F162

// F64: the cook has 5 minutes to answer a guest-meal request.
Schedule::command('guests:follow-up')->everyMinute()->withoutOverlapping();

// F80: the Messenger bot checks in on the status page while it is on.
Schedule::command('messenger:heartbeat')->everyTenMinutes()->withoutOverlapping();

// Cooks without a home pin get their own link on Messenger during the day.
Schedule::command('messenger:customer-followups')->dailyAt('10:30')->timezone('Asia/Dhaka')->withoutOverlapping(); // F100
Schedule::command('messenger:remind-pins')->hourlyAt(5)->between('7:00', '21:00')->timezone('Asia/Dhaka')->withoutOverlapping();
// Chats whose answer did not go out (e.g. the AI timed out) are tried again.
Schedule::command('messenger:answer-waiting')->everyFiveMinutes()->withoutOverlapping();

// F80: when many chats come at once, three more queue workers answer alongside the main one.
// Each lives just under a minute and the scheduler starts it again, so nothing on the server changes.
foreach ([1, 2, 3] as $i) {
    Schedule::command("queue:work redis --queue=default --name=messenger-{$i} --sleep=1 --tries=4 --timeout=85 --max-time=55")
        ->everyMinute()->withoutOverlapping(3)->runInBackground();
}

// F188: admins hear of customer/cook problems nobody has taken up for 30 minutes.
// F193: the day's menu for the Facebook Page, at the times set in the panel.
Schedule::command('facebook:menu-tick')->everyMinute()->withoutOverlapping();

Schedule::call(fn () => CxIssues::escalate())->everyFiveMinutes()->name('cx-escalate')->withoutOverlapping();

// F195: Meta lead-form leads into "অ্যাডের লিড" (the leadgen webhook brings them at once; this catches the rest).
Schedule::command('ads:pull-leads')->everyFiveMinutes()->withoutOverlapping();
// F200: call recordings → text, only at night so the site stays fast.
// F208 (owner, 18 Dec): all of it off until an admin turns it on again ("কল রেকর্ডিং" page).
// F202 (owner, 16 Dec): all night — fetch the day's recordings from Drive at midnight (and again at 3), then transcribe until 7.
Schedule::command('calls:pull-drive')->dailyAt('00:05')->timezone('Asia/Dhaka')->withoutOverlapping(60)->when(fn () => CallsNight::on());
Schedule::command('calls:pull-drive')->dailyAt('03:00')->timezone('Asia/Dhaka')->withoutOverlapping(60)->when(fn () => CallsNight::on());
Schedule::command('calls:transcribe --until=07:00')->everyThirtyMinutes()->between('00:15', '06:59')->timezone('Asia/Dhaka')->withoutOverlapping(480)->runInBackground()->when(fn () => CallsNight::on());
Schedule::command('calls:transcripts-to-drive')->dailyAt('07:01')->timezone('Asia/Dhaka')->withoutOverlapping()->when(fn () => CallsNight::on()); // F205: before the 07:05 CX report
// F201: activity-log lines older than 180 days → monthly compressed blobs (still in the DB backup).
Schedule::command('activity:archive')->dailyAt('03:40')->timezone('Asia/Dhaka')->withoutOverlapping();
