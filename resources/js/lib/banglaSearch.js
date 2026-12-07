// F152: find Bangla names by typing them in English letters ("badda" finds "বাড্ডা").
// Same rules as App\Support\BanglaSearch — keep the two in step.
const RULES = [
    ['[\\s\\-_/,.()|:;]+', ' '],
    ['য়|য়', ''],
    ['ড়|ড়|ঢ়|ঢ়', 'r'],
    ['্য|্ব', ''],
    ['c(?!h)', 'k'],
    ['chh|ch', 'c'],
    ['kh|q', 'k'],
    ['gh', 'g'],
    ['jh|z', 'j'],
    ['th', 't'],
    ['dh', 'd'],
    ['ph', 'f'],
    ['bh|v', 'b'],
    ['sh', 's'],
    ['ng', 'n'],
    ['rh', 'r'],
    ['x', 'ks'],
    ['[কখ]', 'k'],
    ['[গঘ]', 'g'],
    ['[ঙংঁণনঞ]', 'n'],
    ['[চছ]', 'c'],
    ['[জঝয]', 'j'],
    ['[টঠতথৎ]', 't'],
    ['[ডঢদধ]', 'd'],
    ['প', 'p'],
    ['ফ', 'f'],
    ['[বভ]', 'b'],
    ['ম', 'm'],
    ['[রঋৃ]', 'r'],
    ['ল', 'l'],
    ['[শষস]', 's'],
    ['০', '0'], ['১', '1'], ['২', '2'], ['৩', '3'], ['৪', '4'],
    ['৫', '5'], ['৬', '6'], ['৭', '7'], ['৮', '8'], ['৯', '9'],
    ['[^bcdfgjklmnprst0-9 ]', ''],
    ['(.)\\1+', '$1'],
].map(([p, r]) => [new RegExp(p, 'gu'), r]);

/** The sound key of a text: consonants in Latin letters, words separated by spaces. */
export function soundKey(text) {
    let out = String(text ?? '').toLowerCase();
    for (const [re, rep] of RULES) out = out.replace(re, rep);
    return ` ${out.trim()}`;
}

/** Does the text contain the query, either as typed or by sound (from the start of a word)? */
export function soundsLike(text, query) {
    const q = String(query ?? '').trim();
    if (!q) return true;
    const t = String(text ?? '');
    if (t.toLowerCase().includes(q.toLowerCase())) return true;
    const chars = soundKey(q).replace(/ /g, '');
    if (q.length < 2 || !chars) return false;
    return new RegExp(` ${[...chars].join(' ?')}`).test(soundKey(t));
}
