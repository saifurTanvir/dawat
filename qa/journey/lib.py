import os, time, subprocess, json
from playwright.sync_api import sync_playwright
BASE = os.environ.get('DAWAT_URL', 'http://127.0.0.1:8000')
APP = os.environ.get('DAWAT_APP', os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..')))

def art(*args):
    r = subprocess.run(['php', 'artisan', *args], cwd=APP, capture_output=True, text=True)
    return r.stdout + r.stderr

def php(code):
    r = subprocess.run(['php', '-r', 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); ' + code], cwd=APP, capture_output=True, text=True)
    return (r.stdout + r.stderr).strip()

def app_login(page, phone):
    page.goto(BASE + '/logout-local', wait_until='domcontentloaded') if False else None
    try:
        page.wait_for_load_state('networkidle')
        if page.url.startswith(BASE):
            page.evaluate("() => { try { localStorage.clear(); } catch(e){} }")
    except Exception:
        pass
    page.context.clear_cookies()
    php('App\\Models\\OtpCode::query()->delete(); Illuminate\\Support\\Facades\\Cache::flush();')
    page.goto(BASE + '/login')
    try:
        page.wait_for_selector('#phone', timeout=6000)
    except Exception:
        # still signed in from the last person: forget them and open the login again
        page.evaluate("() => { try { localStorage.clear(); sessionStorage.clear(); } catch(e){} }")
        page.goto(BASE + '/login')
        page.wait_for_selector('#phone', timeout=15000)
    page.fill('#phone', phone)
    page.click('button[type=submit]')
    page.wait_for_selector('#code')
    page.fill('#code', '123456')
    page.click('button[type=submit]')
    page.wait_for_url(lambda u: '/login' not in u, timeout=15000)
    page.wait_for_load_state('networkidle')

def admin_login(page, phone):
    page.context.clear_cookies()
    page.goto(BASE + '/admin/login')
    page.fill('input[id$="email"]', phone)
    page.fill('input[type=password]', '123456')
    page.click('button[type=submit]')
    page.wait_for_load_state('networkidle')
