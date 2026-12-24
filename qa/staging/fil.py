# Filament helpers for the sheet QA (owner, 25 Dec): press an action as the admin would — the real button on the
# page (hidden ones in a "⋮" group too), fill its form, press the modal's submit — and read what the page shows.
import json, re, time

BN = str.maketrans('০১২৩৪৫৬৭৮৯', '0123456789')

_MOUNT_JS = r"""
({name, key, match}) => {
  const all = [...document.querySelectorAll('[wire\\:click]')];
  const hit = all.filter(e => {
    const w = e.getAttribute('wire:click') || '';
    if (!w.includes("mountAction('" + name + "'")) return false;
    if (key !== null && key !== undefined && !(w.includes('recordKey\\u0022:\\u0022' + key + '\\u0022') || w.includes('"recordKey":"' + key + '"'))) return false;
    if (match && !w.includes(match)) return false;
    return true;
  });
  if (!hit.length) return 'missing';
  hit[0].click();
  return 'ok';
}
"""

_SET_JS = r"""
({path, value}) => {
  const comps = Livewire.all().filter(c => !c.name.startsWith('Filament\\Livewire'));
  const c = comps.find(c => Array.isArray(c.$wire.mountedActions) && c.$wire.mountedActions.length) || comps.find(c => c.$wire.tableFilters && typeof c.$wire.tableFilters === 'object') || comps[0];
  c.$wire.set(path, value, false);
  return c.id;
}
"""


PAGE = "Livewire.all().find(c => !c.name.startsWith('Filament\\\\Livewire') && typeof c.$wire.tableRecordsPerPage !== 'function')"


class ActionError(Exception):
    pass


def modal_open(p):
    return p.locator('.fi-modal-window:visible').count() > 0


def act(p, name, key=None, data=None, match=None, submit=True, wait=8000, cell=False):
    """Mount action `name` (for record `key`), set its form fields by state name, submit. Returns notification text.
    cell=True: the action sits on a table cell (click the cell) — mount it for that row the way the cell does."""
    if cell:
        p.evaluate("(a) => " + PAGE + ".$wire.mountAction(a.name, {}, {recordKey: a.key, table: true})", {'name': name, 'key': str(key)})
        r = 'ok'
    else:
        r = p.evaluate(_MOUNT_JS, {'name': name, 'key': None if key is None else str(key), 'match': match})
    if r == 'missing':
        raise ActionError(f'"{name}" বাটন পাতায় নেই' + (f' (রেকর্ড {key})' if key is not None else ''))
    t0 = time.time()
    while time.time() - t0 < wait / 1000 and not modal_open(p):
        p.wait_for_timeout(250)
    p.wait_for_load_state('networkidle')
    if not modal_open(p):
        p.wait_for_timeout(1200)
        return notes(p)  # action ran straight away (no modal)
    for k, v in (data or {}).items():
        # one field at a time, as a person fills it: a "live" field (e.g. status) can show or reset the ones after it
        p.evaluate(_SET_JS, {'path': f'mountedActions.0.data.{k}', 'value': v})
        p.evaluate("async () => { const c = Livewire.all().find(c => Array.isArray(c.$wire.mountedActions) && c.$wire.mountedActions.length); if (c) await c.$wire.$commit(); }")
    if data:
        p.wait_for_load_state('networkidle'); p.wait_for_timeout(500)
    if not submit:
        return ''
    btns = p.locator('.fi-modal-window:visible .fi-modal-footer-actions button')
    chosen = None
    for i in range(btns.count()):
        b = btns.nth(i)
        cls = b.get_attribute('class') or ''
        if 'fi-color-' in cls and 'fi-color-gray' not in cls and b.is_visible():  # the cancel button has no colour
            chosen = b
            break
    if chosen is None:
        p.evaluate("() => Livewire.all().find(c => Array.isArray(c.$wire.mountedActions) && c.$wire.mountedActions.length).$wire.callMountedAction()")
    else:
        chosen.click()
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1500)
    errs = [e.strip() for e in p.locator('.fi-modal-window:visible .fi-fo-field-wrp-error-message, .fi-modal-window:visible [data-validation-error]').all_inner_texts() if e.strip()]
    if not errs and modal_open(p):
        # required fields stop the form in the browser itself (its own "please fill in" bubble)
        errs = p.evaluate("""() => [...document.querySelectorAll('.fi-modal-window input:invalid, .fi-modal-window textarea:invalid, .fi-modal-window select:invalid')]
            .map(e => (e.closest('.fi-fo-field') || e.closest('[data-field-wrapper]') || e.parentElement).innerText.split('\\n')[0] + ': ' + e.validationMessage)""")
    if errs:
        raise ActionError('ফর্মে ভুল: ' + '; '.join(errs)[:300])
    return notes(p)


def close_modals(p):
    p.keyboard.press('Escape'); p.wait_for_timeout(400)


def notes(p):
    return ' | '.join(t.strip() for t in p.locator('.fi-no-notification').all_inner_texts() if t.strip())[:300]


def set_filter(p, path, value):
    p.evaluate(_SET_JS, {'path': 'tableFilters.' + path, 'value': value})
    err = p.evaluate("async () => { const c = Livewire.all().find(c => !c.name.startsWith('Filament\\\\Livewire') && c.$wire.tableFilters && typeof c.$wire.tableFilters === 'object');"
                     " try { await c.$wire.$commit(); return ''; } catch (e) { return 'সার্ভার ' + (e && e.status || '?'); } }")
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)
    if err:
        from qa import Fail
        raise Fail(f'ফিল্টার "{path}" দিতেই {err} ভুল দিল')


def rows(p):
    return p.locator('tr.fi-ta-row').count()


def total(p):
    """Number of records in the table: show them all on one page (largest page size), then count the rows."""
    sel = p.locator('.fi-pagination-records-per-page-select select')
    if sel.count():
        opts = sel.first.locator('option').evaluate_all('o => o.map(x => x.value)')
        best = 'all' if 'all' in opts else max(opts, key=lambda v: int(v) if v.isdigit() else 0)
        if sel.first.input_value() != best:
            p.evaluate("(v) => page_comp().$wire.set('tableRecordsPerPage', v)".replace('page_comp()', PAGE), best)
            p.wait_for_load_state('networkidle'); p.wait_for_timeout(1500)
    return rows(p)
