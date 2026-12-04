// Staging QA runner helpers. Runs on a GitHub runner, never on production.
// STAGING_URL, STAGING_AUTH ("user:password"), DEPLOY_HOST, DEPLOY_USER, DEPLOY_PORT come from the workflow.
import { spawnSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';

const LOCAL = process.env.QA_LOCAL === '1'; // developer's own machine: local server + local database, never staging
export const BASE = LOCAL ? 'http://127.0.0.1:8099' : (process.env.STAGING_URL || 'https://staging.dawat.cloud').replace(/\/$/, '');
const AUTH = process.env.STAGING_AUTH || '';
const BASIC = 'Basic ' + Buffer.from(AUTH).toString('base64');
const STAGING_DIR = '/var/www/dawat-staging/current'; // the only folder this runner touches
let passCookie = '';

if (!LOCAL && !/^https:\/\/staging\./.test(BASE)) throw new Error('Refusing to run: not a staging URL');

/** Logs in to the site password once and keeps nginx's pass cookie. */
export async function openSite() {
    if (LOCAL) { passCookie = 'dawat_stage=local'; return passCookie; }
    const r = await fetch(BASE + '/up', { headers: { Authorization: BASIC }, redirect: 'manual' });
    const set = r.headers.get('set-cookie') || '';
    const m = set.match(/dawat_stage=([a-f0-9]+)/);
    if (!m) throw new Error(`No pass cookie from staging (HTTP ${r.status}). Run deploy/setup-staging.sh again on the server.`);
    passCookie = `dawat_stage=${m[1]}`;
    return passCookie;
}
export const cookieValue = () => passCookie.split('=')[1];

/** API call. token: a user's app token or null. Returns { status, json, text }. */
export async function api(token, method, path, body, { form, noRetry } = {}) {
    for (let attempt = 0; attempt < 3; attempt++) {
        const headers = { Accept: 'application/json', Cookie: passCookie };
        if (token) headers.Authorization = `Bearer ${token}`;
        let payload;
        if (form) payload = form;
        else if (body !== undefined) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
        const r = await fetch(BASE + '/api/v1' + path, { method, headers, body: payload });
        const text = await r.text();
        if (r.status === 429 && attempt < 2 && !noRetry) { clearLimits(); continue; }
        let json = null;
        try { json = JSON.parse(text); } catch { /* html or empty */ }
        // Laravel escapes Bangla as \uXXXX: give tests readable text.
        return { status: r.status, json, text: json !== null ? JSON.stringify(json) : text };
    }
}
export async function page(path, token) {
    const headers = { Cookie: passCookie };
    if (token) headers.Authorization = `Bearer ${token}`;
    const r = await fetch(BASE + path, { headers, redirect: 'manual' });
    return { status: r.status, text: await r.text(), headers: r.headers };
}

// ---------- server side (staging folder only) ----------
const SSH = ['-i', process.env.QA_SSH_KEY || `${process.env.HOME}/.ssh/deploy_key`, '-p', process.env.DEPLOY_PORT || '22', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new',
    '-o', 'ControlMaster=auto', '-o', 'ControlPath=/tmp/qa-ssh-%r@%h', '-o', 'ControlPersist=900',
    `${process.env.DEPLOY_USER}@${process.env.DEPLOY_HOST}`];

const PRE = `<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
if (! app()->environment('staging') || ! str_contains(base_path(), 'dawat-staging')) { fwrite(STDERR, "not staging\\n"); exit(3); }
use App\\Models\\{User, Kitchen, Customer, Order, Post, Area, Settlement, GuestMeal, AppNotification, Comment, Report, Bill, Company, SmsLog};
use App\\Enums\\{KitchenStatus, OrderStatus, CustomerStatus, PostStatus, MealSlot};
use App\\Support\\Roles; use App\\Support\\Geo\\GeoPoint;
use Illuminate\\Support\\Facades\\{DB, Cache, Artisan, Hash};
function qa_user($phone, $name, $role = null) {
    $u = User::firstOrCreate(['phone' => $phone], ['name' => $name, 'status' => App\\Enums\\UserStatus::Active, 'phone_verified_at' => now()]);
    if ($name !== null && $u->name !== $name) { $u->name = $name; $u->save(); }
    if ($role) $u->assignRole($role);
    return $u;
}
function qa_token($u) { return $u->createToken('qa')->plainTextToken; }
function qa_admin() { return User::where('email', 'admin@dawat.test')->firstOrFail(); }
function qa_area() { return Area::where('slug', 'uttar-badda')->firstOrFail(); }
function qa_cook($phone, $name, $kname, $lat, $lng, $extra = []) {
    $u = qa_user($phone, $name, Roles::COOK);
    $k = Kitchen::updateOrCreate(['user_id' => $u->id], array_merge(['display_name' => $kname, 'area_id' => qa_area()->id,
        'location' => GeoPoint::make($lat, $lng), 'allow_call' => true, 'allow_message' => true, 'allow_comment' => true, 'allow_order' => true, 'daily_plates' => 2], $extra));
    if ($k->status !== KitchenStatus::Approved) $k->approve(qa_admin());
    return [$u, $k->fresh()];
}
function qa_logs($needle, $lines = 4000) {
    $files = glob(storage_path('logs/*.log')) ?: [];
    usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
    $out = [];
    foreach (array_slice($files, 0, 3) as $f) foreach (array_slice(file($f), -$lines) as $l) if (str_contains($l, $needle)) $out[] = trim($l);
    return $out;
}
function qa_seq() { return random_int(100000, 990000); }
`;

/** Runs PHP (a function body that returns a value) on the staging server; returns the decoded value. */
export function php(body, head = '') {
    const code = PRE + head + `\n$__r = (function () {\n${body}\n})();\necho "\\n__QA__" . json_encode($__r, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\\n";\n`;
    const r = LOCAL
        ? spawnSync('php', ['-d', 'memory_limit=512M'], { cwd: process.env.QA_LOCAL_DIR || '/home/claude/dawat', input: code.replace(/^if \(! app\(\)->environment\('staging'\).*$/m, ''), encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
        : spawnSync('ssh', [...SSH, `cd ${STAGING_DIR} && php -d memory_limit=512M`], { input: code, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
    const line = (r.stdout || '').split('\n').reverse().find((l) => l.startsWith('__QA__'));
    if (r.status !== 0 || !line) throw new Error(`server php failed (${r.status}): ${(r.stderr || r.stdout || '').slice(-1200)}`);
    return JSON.parse(line.slice(6));
}
export const artisan = (cmd, args = {}) => php(`Artisan::call(${JSON.stringify(cmd)}, ${phpArr(args)}); return Artisan::output();`);
export function phpArr(o) { return '[' + Object.entries(o).map(([k, v]) => `${JSON.stringify(k)} => ${JSON.stringify(v)}`).join(', ') + ']'; }
export const q = (s) => JSON.stringify(s); // quote a JS string for PHP code
export function clearLimits() { try { php(`Cache::flush(); try { Cache::store(config('cache.limiter') ?: config('cache.default'))->flush(); } catch (Throwable $e) {} return true;`); } catch { /* best effort */ } }

// ---------- results ----------
export const results = {};
let current = null;
export class Fail extends Error {}
export class Skip extends Error {}
export function expect(cond, msg) { if (!cond) throw new Fail(msg); }
export function eq(a, b, msg) { if (a !== b) throw new Fail(`${msg}: পাওয়া গেল ${JSON.stringify(a)}, আশা ছিল ${JSON.stringify(b)}`); }
export function has(text, needle, msg) { if (!String(text ?? '').includes(needle)) throw new Fail(`${msg || 'লেখা নেই'}: "${needle}"`); }
export function hasNot(text, needle, msg) { if (String(text ?? '').includes(needle)) throw new Fail(`${msg || 'থাকার কথা নয়'}: "${needle}"`); }
export function skip(why) { throw new Skip(why); }
const notes = [];
export function note(s) { notes.push(s); }

export async function t(id, fn) {
    current = id; notes.length = 0;
    const started = Date.now();
    try {
        await fn();
        results[id] = { r: 'পাস', n: notes.join(' · ') };
    } catch (e) {
        if (e instanceof Skip) results[id] = { r: 'বাদ', n: e.message };
        else if (e instanceof Fail) results[id] = { r: 'ফেল', n: e.message + (notes.length ? ' · ' + notes.join(' · ') : '') };
        else results[id] = { r: 'আটকে আছে', n: 'টেস্ট চালাতে সমস্যা: ' + String(e && e.message || e).slice(0, 600) };
    }
    results[id].ms = Date.now() - started;
    console.log(`${id}\t${results[id].r}\t${results[id].n}`);
}
export function save(file = 'qa-results.json') {
    writeFileSync(file, JSON.stringify(results, null, 1));
    const s = Object.values(results).reduce((a, x) => (a[x.r] = (a[x.r] || 0) + 1, a), {});
    console.log('SUMMARY ' + JSON.stringify(s));
    console.log('__RESULTS__' + Buffer.from(JSON.stringify(results)).toString('base64'));
}
export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
export const bnDigits = /[0-9]/;
