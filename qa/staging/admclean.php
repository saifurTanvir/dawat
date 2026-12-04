// Removes everything the admin-sheet run made: the J test people (by phone) and every row tied to them,
// plus things it named with a leading "J " (areas, tags, price guides, QR codes, bot facts, staff roles, offices).
$phones = ['01300000009', '01600000009', '01600000008', '01600000007', '01600000020', '01700000020', '01800000020', '01800000021'];
foreach (range(1, 9) as $i) { $phones[] = '0170000009' . $i; $phones[] = '0180000009' . $i; }
$users = User::whereIn('phone', $phones)->orWhere('email', 'like', 'j-staff%@dawat.test')->pluck('id')->all();
$kitchens = Kitchen::whereIn('user_id', $users)->pluck('id')->all();
$customers = Customer::whereIn('user_id', $users)->pluck('id')->all();
$posts = Post::whereIn('kitchen_id', $kitchens)->pluck('id')->all();
$orders = Order::whereIn('kitchen_id', $kitchens)->orWhereIn('customer_id', $customers)->orWhereIn('buyer_id', $users)->pluck('id')->all();
$bills = Bill::whereIn('customer_id', $customers)->pluck('id')->all();
$settlements = Settlement::whereIn('kitchen_id', $kitchens)->orWhereIn('shahidar_id', $users)->pluck('id')->all();
$companies = Company::where('name', 'like', 'J %')->pluck('id')->all();
$areas = Area::where('name', 'like', 'J %')->pluck('id')->all();
$ids = ['user_id' => $users, 'shahidar_id' => $users, 'buyer_id' => $users, 'collected_by' => $users, 'kitchen_id' => $kitchens, 'customer_id' => $customers,
    'post_id' => $posts, 'order_id' => $orders, 'bill_id' => $bills, 'settlement_id' => $settlements, 'company_id' => $companies];
$own = ['users' => $users, 'kitchens' => $kitchens, 'customers' => $customers, 'posts' => $posts, 'orders' => $orders, 'bills' => $bills, 'settlements' => $settlements, 'companies' => $companies, 'areas' => $areas];
$skipCols = ['users' => ['user_id'], 'areas' => [], 'companies' => []]; // never delete real people's rows by a nullable "who did it" column
$db = DB::getDatabaseName(); $n = [];
DB::statement('SET FOREIGN_KEY_CHECKS=0');
try {
    foreach (DB::select('select table_name as t from information_schema.tables where table_schema = ?', [$db]) as $row) {
        $t = $row->t; if (in_array($t, ['migrations', 'roles', 'permissions'], true)) continue;
        $cols = Schema::getColumnListing($t);
        foreach ($ids as $col => $list) {
            if (! $list || ! in_array($col, $cols, true) || isset($own[$t])) continue;
            $n[$t] = ($n[$t] ?? 0) + DB::table($t)->whereIn($col, $list)->delete();
        }
        if (in_array('model_id', $cols, true) && in_array('model_type', $cols, true) && $users) {
            $n[$t] = ($n[$t] ?? 0) + DB::table($t)->where('model_type', User::class)->whereIn('model_id', $users)->delete();
        }
        if (in_array('tokenable_id', $cols, true) && $users) $n[$t] = ($n[$t] ?? 0) + DB::table($t)->whereIn('tokenable_id', $users)->delete();
    }
    foreach ($own as $t => $list) if ($list) $n[$t] = DB::table($t)->whereIn('id', $list)->delete();
    foreach (['tags' => 'name', 'price_guides' => 'title', 'qr_codes' => 'label', 'bot_facts' => 'topic', 'roles' => 'name', 'call_requests' => 'name', 'shahidar_applications' => 'name'] as $t => $c) {
        if (Schema::hasTable($t) && Schema::hasColumn($t, $c)) $n[$t . ':J'] = DB::table($t)->where($c, 'like', 'J %')->delete();
    }
} finally {
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
}
return array_filter($n);
