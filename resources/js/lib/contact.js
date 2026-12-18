/**
 * F33: how people reach the Dawat team.
 */
const FALLBACK = {
    phone: '01348266767',
    phoneIntl: '+8801348266767',
    whatsapp: 'https://wa.me/8801348266767?text=' + encodeURIComponent('আসসালামু আলাইকুম, দাওয়াত সম্পর্কে জানতে চাই।'),
    facebook: 'https://www.facebook.com/groups/dawat.cloud/',
    facebookPage: 'https://www.facebook.com/profile.php?id=61596211028603',
    email: 'hello@dawat.cloud',
};

/** F192: the admin keeps these in the panel ("যোগাযোগের তথ্য"); the page brings them in window.DAWAT_CONTACT. */
export const CONTACT = { ...FALLBACK, ...((typeof window !== 'undefined' && window.DAWAT_CONTACT) || {}) };

export const LAUNCH_TAIL = 'আপনার এলাকা তালিকায় নেই? গৃহিণী বা গ্রাহক হিসেবে এখনই নাম নিবন্ধন করে রাখুন। আপনার এলাকায় সেবা চালু হলে আমরা যোগাযোগ করব।';

/** Where Dawat runs, from the areas ticked in admin (F111); same text as Area::launchNotice(). */
export function launchNotice(areas = []) {
    const names = areas.filter((a) => a.serving).map((a) => a.name);
    const head = names.length ? `দাওয়াত এখন যেসব এলাকায় চালু আছে: ${names.length > 1 ? `${names.slice(0, -1).join(', ')} ও ${names.at(-1)}` : names[0]}।` : 'দাওয়াত এখন ঢাকার কয়েকটা এলাকায় চালু।';
    return `${head} ${LAUNCH_TAIL}`;
}

/** Before the area list has loaded (the cook page). */
export const LAUNCH_NOTICE = launchNotice();

/**
 * F33 popup. F52 turned it off: the first screen now explains Dawat itself,
 * and the footer keeps the same phone and WhatsApp.
 * Set to true to bring the popup back.
 */
export const JOIN_BANNER_ENABLED = false;
