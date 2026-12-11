"""Bangla text → what the offline voice can read: numbers as words, no Latin, no symbols."""
import re

W = ('শূন্য এক দুই তিন চার পাঁচ ছয় সাত আট নয় দশ এগারো বারো তেরো চৌদ্দ পনেরো ষোলো সতেরো আঠারো উনিশ বিশ '
     'একুশ বাইশ তেইশ চব্বিশ পঁচিশ ছাব্বিশ সাতাশ আঠাশ উনত্রিশ ত্রিশ একত্রিশ বত্রিশ তেত্রিশ চৌত্রিশ পঁয়ত্রিশ ছত্রিশ সাঁইত্রিশ আটত্রিশ উনচল্লিশ চল্লিশ '
     'একচল্লিশ বিয়াল্লিশ তেতাল্লিশ চুয়াল্লিশ পঁয়তাল্লিশ ছেচল্লিশ সাতচল্লিশ আটচল্লিশ উনপঞ্চাশ পঞ্চাশ একান্ন বাহান্ন তিপ্পান্ন চুয়ান্ন পঞ্চান্ন ছাপ্পান্ন সাতান্ন আটান্ন উনষাট ষাট '
     'একষট্টি বাষট্টি তেষট্টি চৌষট্টি পঁয়ষট্টি ছেষট্টি সাতষট্টি আটষট্টি উনসত্তর সত্তর একাত্তর বাহাত্তর তিয়াত্তর চুয়াত্তর পঁচাত্তর ছিয়াত্তর সাতাত্তর আটাত্তর উনআশি আশি '
     'একাশি বিরাশি তিরাশি চুরাশি পঁচাশি ছিয়াশি সাতাশি আটাশি উননব্বই নব্বই একানব্বই বিরানব্বই তিরানব্বই চুরানব্বই পঁচানব্বই ছিয়ানব্বই সাতানব্বই আটানব্বই নিরানব্বই').split()


def words(n: int) -> str:
    if n < 100:
        return W[n]
    out = []
    for unit, name in ((10_000_000, 'কোটি'), (100_000, 'লাখ'), (1000, 'হাজার'), (100, 'শো')):
        if n >= unit:
            out.append(words(n // unit) + ('' if name == 'শো' else ' ') + name)
            n %= unit
    if n:
        out.append(W[n])
    return ' '.join(out)


BN = str.maketrans('০১২৩৪৫৬৭৮৯', '0123456789')
LATIN = {'Customer Experience': 'কাস্টমার এক্সপেরিয়েন্স', 'SMS': 'এসএমএস', 'WhatsApp': 'হোয়াটসঅ্যাপ', 'Messenger': 'মেসেঞ্জার', 'QR': 'কিউআর'}


def speakable(t: str) -> str:
    for k, v in LATIN.items():
        t = t.replace(k, v)
    t = re.sub(r'\(?0\d{10}\)?', '', t)          # phone numbers: not read out
    t = t.translate(BN)
    t = re.sub(r'৳\s*([\d,]+)', lambda m: m.group(1) + ' টাকা', t)
    t = re.sub(r'(\d+)%', lambda m: m.group(1) + ' শতাংশ', t)
    t = re.sub(r'\d[\d,]*', lambda m: words(int(m.group(0).replace(',', ''))), t)
    t = t.replace('…', ' ').replace('"', '').replace('“', '').replace('”', '').replace("'", '')
    t = re.sub(r'[—–:;·→•/()]', ',', t)
    t = re.sub(r'[A-Za-z]+', '', t)
    t = re.sub(r'[^ঀ-৿\s,.?!।\-]', '', t)
    t = re.sub(r'\s*,\s*(,\s*)*', ', ', t)
    t = re.sub(r'\s+', ' ', t).strip(' ,')
    return t if t.endswith(('।', '?', '!')) else t + '।'


if __name__ == '__main__':
    print(speakable('গৃহিণী রহিমা: কাল দুপুরে ভাত · ৳১৫০ — ৩টা বক্স (01700000001), ৭৯%'))
