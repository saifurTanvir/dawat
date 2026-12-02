// Test data for the staging run. Everyone here is fake; phone numbers start 0170/0171/0172.
import { php, q } from './lib.mjs';

export const P = {
    am1: '01711000001', am2: '01711000002',
    cookA: '01720000001', cookB: '01720000002', cookC: '01720000003', cookD: '01720000004', cookE: '01720000005',
    cookF: '01720000006', cookG: '01720000007', cookH: '01720000008', cookOff1: '01720000011', cookOff2: '01720000012',
    reg1: '01730000001', reg2: '01730000002', regBill: '01730000003', regAsk: '01730000004', regGuest: '01730000005',
    regOff1: '01730000011', regOff2: '01730000012', regOff3: '01730000013', regPause: '01730000006',
    buyer1: '01740000001', buyer2: '01740000002', buyer3: '01740000003', buyer4: '01740000004', buyer5: '01740000005',
    officeContact: '01750000001',
};

export function resetStaging() {
    return php(`
        Artisan::call('migrate:fresh', ['--force' => true]);
        Artisan::call('db:seed', ['--force' => true]);
        Artisan::call('db:seed', ['--class' => 'TestUsersSeeder', '--force' => true]);
        Cache::flush();
        @file_put_contents(storage_path('logs/laravel.log'), '');
        return User::count();
    `);
}

/** Areas, area managers, cooks; returns ids and tokens. */
export function buildWorld() {
    return php(`
        $ub = qa_area(); $ub->update(['for_customers' => true, 'delivery_fee_paisa' => 2000]);
        $mb = Area::where('slug', 'madhya-badda')->first() ?? Area::where('id', '!=', $ub->id)->first();
        $mb->update(['for_customers' => true]);
        $am1 = qa_user(${q(P.am1)}, 'করিম (QA)', Roles::SHAHIDAR); $am1->shahidarAreas()->syncWithoutDetaching([$ub->id]);
        $am2 = qa_user(${q(P.am2)}, 'জামাল (QA)', Roles::SHAHIDAR); $am2->shahidarAreas()->syncWithoutDetaching([$mb->id]);
        $out = ['area' => $ub->id, 'area2' => $mb->id, 'area_name' => $ub->name, 'area2_name' => $mb->name,
            'am1' => ['id' => $am1->id, 't' => qa_token($am1)], 'am2' => ['id' => $am2->id, 't' => qa_token($am2)],
            'admin' => ['id' => qa_admin()->id, 't' => qa_token(qa_admin())]];
        $cooks = [
            'cookA' => [${q(P.cookA)}, 'সালমা (QA)', 'সালমার রান্নাঘর', 23.7872, 90.4268],
            'cookB' => [${q(P.cookB)}, 'রিনা (QA)', 'রিনার রান্নাঘর', 23.7880, 90.4275],
            'cookC' => [${q(P.cookC)}, 'নাসরিন (QA)', 'নাসরিনের রান্নাঘর', 23.7865, 90.4255],
            'cookD' => [${q(P.cookD)}, 'শাহানা (QA)', 'শাহানার রান্নাঘর', 23.7890, 90.4280],
            'cookE' => [${q(P.cookE)}, 'মিনা (QA)', 'মিনার রান্নাঘর', 23.7858, 90.4262],
            'cookF' => [${q(P.cookF)}, 'লাইলা (QA)', 'লাইলার রান্নাঘর', 23.7876, 90.4290],
            'cookG' => [${q(P.cookG)}, 'রুমা (QA)', 'রুমার রান্নাঘর', 23.7869, 90.4245],
            'cookH' => [${q(P.cookH)}, 'পারভীন (QA)', 'পারভীনের রান্নাঘর', 23.7884, 90.4250],
            'cookOff1' => [${q(P.cookOff1)}, 'হাসনা (QA)', 'হাসনার রান্নাঘর', 23.7895, 90.4270],
            'cookOff2' => [${q(P.cookOff2)}, 'জোহরা (QA)', 'জোহরার রান্নাঘর', 23.7861, 90.4285],
        ];
        foreach ($cooks as $key => [$ph, $n, $kn, $lat, $lng]) {
            [$u, $k] = qa_cook($ph, $n, $kn, $lat, $lng);
            $out[$key] = ['id' => $u->id, 'k' => $k->id, 't' => qa_token($u), 'name' => $kn];
        }
        foreach (['buyer1', 'buyer2', 'buyer3', 'buyer4', 'buyer5'] as $i => $key) {
            $ph = '0174000000' . ($i + 1);
            $u = qa_user($ph, ['ক্রেতা এক', 'ক্রেতা দুই', 'ক্রেতা তিন', 'ক্রেতা চার', 'ক্রেতা পাঁচ'][$i] . ' (QA)', Roles::BUYER);
            $out[$key] = ['id' => $u->id, 't' => qa_token($u)];
        }
        return $out;
    `);
}

/** A regular customer added the admin way, paired with a cook and area manager. */
export function regular(W, key, phone, name, cookKey, extra = {}) {
    const data = {
        phone, name, area_id: W.area, address: `বাসা ১২, রোড ৩, উত্তর বাড্ডা (${name})`, meal_slots: ['dinner'], plates: 1,
        weekdays: [0, 1, 2, 3, 4, 5, 6], billing: 'each', welcome_sms: true, ...extra,
    };
    const r = php(`
        $c = App\\Filament\\Resources\\Customers\\CustomerResource::createCustomer(json_decode(${q(JSON.stringify(data))}, true));
        $c->location = GeoPoint::make(23.7870, 90.4270); $c->save();
        $c->user->forceFill(["phone_verified_at" => now()])->save();
        app(App\\Actions\\PairCustomer::class)($c, Kitchen::findOrFail(${W[cookKey].k}), User::findOrFail(${W.am1.id}), qa_admin());
        return ['id' => $c->id, 'uid' => $c->user_id, 't' => qa_token($c->user)];
    `);
    W[key] = r;
    return r;
}

/** A fresh approved cook with a pin, nobody paired: every test that pairs gets its own. */
export function newCook(label = 'QA') {
    return php(`$n = qa_seq(); [$u, $k] = qa_cook('0172' . str_pad((string) (5000 + $n), 7, '0', STR_PAD_LEFT), ${q(label)} . ' ' . $n . ' (QA)', ${q(label)} . ' রান্নাঘর ' . $n, 23.7872 + $n / 20000, 90.4268 - $n / 20000);
        return ['id' => $u->id, 'k' => $k->id, 't' => qa_token($u), 'name' => $k->display_name, 'phone' => $u->phone];`);
}
/** A fresh buyer with a name. */
export function newBuyer(label = 'ক্রেতা') {
    return php(`$n = qa_seq(); $u = qa_user('0174' . str_pad((string) (5000 + $n), 7, '0', STR_PAD_LEFT), ${q(label)} . ' (QA)', Roles::BUYER); return ['id' => $u->id, 't' => qa_token($u), 'phone' => $u->phone];`);
}
/** A fresh regular customer paired with a fresh (or given) cook. */
export function newReg(W, label, extra = {}, cook = null) {
    const c = cook || newCook(label + 'র গৃহিণী');
    const key = 'c' + c.k;
    W[key] = c;
    const phone = php(`return '0173' . str_pad((string) (5000 + qa_seq()), 7, '0', STR_PAD_LEFT);`);
    const r = regular(W, 'r' + c.k + '_' + phone.slice(-3), phone, label + ' (QA)', key, extra);
    return { ...r, phone, cook: c };
}
