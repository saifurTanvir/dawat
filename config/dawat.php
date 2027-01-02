<?php

return [
    /*
    | A kitchen's public location is its home moved this many metres in a
    | random direction, chosen once per home. All buyer-facing distances use
    | it, so nobody can find the real house by querying from many points.
    */
    'location_fuzz' => [
        'min_m' => (int) env('LOCATION_FUZZ_MIN_M', 120),
        'max_m' => (int) env('LOCATION_FUZZ_MAX_M', 250),
    ],

    /*
    | OTP SMS cost money. Besides the per-phone limits in OtpService:
    | per IP per day, and for the whole app per hour (a sudden flood stops
    | instead of draining the SMS balance).
    */
    'otp' => [
        'per_ip_per_day' => (int) env('OTP_PER_IP_PER_DAY', 30),
        'global_per_hour' => (int) env('OTP_GLOBAL_PER_HOUR', 300),
    ],

    /*
    | Behind Cloudflare or a load balancer, list its addresses so rate limits
    | see the visitor's real IP. Empty = trust no proxy (nginx faces the internet).
    */
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    /*
    | F19 share cards: a Bangla PNG/JPEG made with headless Chrome. Puppeteer
    | lives outside the app (setup-server.sh installs it), so `npm ci` stays small.
    */
    'share_cards' => [
        'enabled' => (bool) env('SHARE_CARDS_ENABLED', false),
        'chrome_path' => env('SHARE_CARD_CHROME_PATH', '/usr/bin/google-chrome'),
        'node_binary' => env('SHARE_CARD_NODE_BINARY', 'node'),
        'node_modules' => env('SHARE_CARD_NODE_MODULES'),
        'width' => 1080,
        'height' => 1350,
    ],

    /*
    | F26 regular orders: SMS each customer when today's box is booked (with
    | the delivery code) or when their cook is not cooking. ~৳0.35 per SMS.
    */
    'orders' => [
        'sms' => (bool) env('ORDER_SMS_ENABLED', true),
        'max_pause_days' => 60,
        // F30: minutes a customer has to answer when the price is above their limit.
        'ask_minutes' => (int) env('ORDER_ASK_MINUTES', 45),
        // F28: Dawat's share of the food price when paying cooks, in percent.
        'commission_percent' => (float) env('ORDER_COMMISSION_PERCENT', 0),
    ],

    /*
    | F95: office rounds. Travel time is the straight-line distance times a
    | road factor at the area manager's speed, plus a few minutes at each
    | house. Cooks hear about it this many minutes before he comes; an SMS
    | goes when they have no app notifications turned on.
    */
    'rounds' => [
        'speed_kmh' => (float) env('ROUND_SPEED_KMH', 15),
        // F134: road times from our own OSRM (deploy/setup-osrm.sh); "straight" turns it off.
        'router' => env('ROUND_ROUTER', 'osrm'),
        'osrm_url' => env('OSRM_URL', 'http://127.0.0.1:5055'),
        // Road times × this, to match how long rounds really take (see the plan-vs-actual page).
        'time_factor' => (float) env('ROUND_TIME_FACTOR', 1.0),
        'road_factor' => 1.4,
        'stop_minutes' => (int) env('ROUND_STOP_MINUTES', 5),
        'notice_minutes' => (int) env('ROUND_NOTICE_MINUTES', 30),
        'late_minutes' => 10,
        'sms' => (bool) env('ROUND_SMS_ENABLED', true),
    ],

    /*
    | F31: public contact and search settings. The phone shows on the public
    | pages, in Google's structured data and on the Business Profile.
    */
    /*
    | F53: what the shahidar door promises, in taka a month.
    */
    /*
    | F103 (owner, 23 Nov): pins are taken by the team on a call while we run in one small
    | area, so the bot does not ask for them or send reminders unless this is turned on.
    */
    'pins' => [
        'ask_by_bot' => (bool) env('DAWAT_BOT_ASKS_PINS', false),
    ],

    'shahidar' => [
        'income' => [
            'min' => (int) env('DAWAT_SHAHIDAR_INCOME_MIN', 20000),
            'max' => (int) env('DAWAT_SHAHIDAR_INCOME_MAX', 30000),
            // F99: pay per parcel delivered, in taka. F121: ৳25, the delivery inside each plate's price.
            'per_parcel' => (int) env('DAWAT_SHAHIDAR_PER_PARCEL', 25),
        ],
    ],

    // F267 (owner, 2 Jan 2027): the owner's own income-expense book (admin → মালিকের হিসাব খাতা) opens only
    // for the one account with this email — not for other admins. Pinned to that account's id when it ships.
    'owner_books_email' => env('OWNER_BOOKS_EMAIL', 'tanvir.oj.aiub@gmail.com'),

    'contact' => [
        'phone' => env('DAWAT_PHONE', '01348266767'),
        'facebook_url' => env('DAWAT_FACEBOOK_URL', 'https://www.facebook.com/groups/dawat.cloud/'),
        // F191: the Facebook Page, so Google ties the Page, the group and the site together.
        'facebook_page_url' => env('DAWAT_FACEBOOK_PAGE_URL', 'https://www.facebook.com/profile.php?id=61596211028603'),
        // Official email (Zoho Mail, owner 14 Dec).
        'email' => env('DAWAT_EMAIL', 'hello@dawat.cloud'),
        // F41: when people may be called unless they choose otherwise (Dhaka time).
        'default_hours' => ['09:00', '21:00'],
        // Hours a person may pick from: nobody can be called before 7 am or after 10 pm.
        'earliest' => '07:00',
        'latest' => '22:00',
        // Fixed by Dawat: on a day with a box, its meal's delivery window is always open.
        'meal_windows' => [
            'breakfast' => ['07:00', '09:30'],
            'lunch' => ['11:30', '14:30'],
            'snack' => ['16:00', '18:00'],
            'dinner' => ['19:00', '21:30'],
        ],
    ],

    'seo' => [
        // Search Console "HTML tag" method; not needed when the domain is verified by DNS.
        'google_verification' => env('GOOGLE_SITE_VERIFICATION'),
        // F60 was all of Dhaka; F104 (owner, 23 Nov): only Badda for now.
        'region' => 'বাড্ডা',
    ],

    // F206 (owner, 18 Dec): the first pickup at a cook, or handover at a home or office, with no map
    // yet needs the delivery man's location there. Tests turn it off unless they test it.
    'first_visit_pin' => (bool) env('DAWAT_FIRST_VISIT_PIN', true),

    // Owner (30 Dec): loyalty — 10 points a meal, every 5th meal ৳10/20/30/40 off — counts meals from this day.
    // Owner (30 Dec): the work lists and the customers list open on what came from this moment on (App\Support\FreshStart).
    'fresh_start' => env('DAWAT_FRESH_START', '2026-12-30 00:00:00'),

    // F266: the "nobody said anything" rules (admin → সময়সীমা). Off in tests unless a test turns them on.
    'no_answer' => (bool) env('DAWAT_NO_ANSWER', true),

    // Owner (1 Jan): SMS only for login and number codes; everything else goes as free app notifications.
    'sms_extra' => (bool) env('DAWAT_SMS_EXTRA', false),

    'loyalty' => [
        'start' => env('DAWAT_LOYALTY_START', '2026-12-30'),
    ],
];
