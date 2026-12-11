# একদিনের পুরো জার্নি — ভিডিও (F187)

মালিকের চাওয়া (১১ ডিসেম্বর): আগের সন্ধ্যা থেকে পরদিন পর্যন্ত দাওয়াতের একটা পুরো দিন, প্রত্যেকে নিজের লগইনে —
গৃহিণী, গ্রাহক, Customer Experience, অপারেশন হেড, রাইডার, অ্যাডমিন।

চালানো (লোকাল কপিতে, `APP_ENV=local`, `OTP_ANY_CODE=true`, `php artisan serve` চালু থাকতে হবে):

```
pip install playwright        # Chrome আলাদা লাগে: CHROME=/path/to/chrome
./record.sh                   # প্রতিটা পর্ব আলাদা ক্লিপ → clips/*.webm
```

ডেটা: `php artisan demo:training journey` (আগের সন্ধ্যা), `--night` (রাতে মেনু বন্ধ, গ্রাহকদের জানানো),
`--morning` (রাত পেরিয়ে সকাল: বক্স বুক, ট্রিপ ভাগ, দলের রিসিভার)। কখনো লাইভে চলে না।

বাংলা বর্ণনা: Microsoft-এর `bn-BD-NabanitaNeural` কণ্ঠ (`pip install edge-tts soundfile`; `speech.platform.bing.com`
অনুমতি লাগে; প্রক্সির পেছনে `SSL_CERT_FILE` দিন)। অন্য কণ্ঠ: `NARRATOR=bn-BD-PradeepNeural`। আগে `dry.sh` (সব বর্ণনা
একবার বানিয়ে রাখে), তারপর `record.sh`; `mix.py` প্রতিটা বর্ণনা ঠিক সময়ে ক্লিপের নিচে বসায়।

আলাদা ভূমিকার ভিডিও: পুরো দিন রেকর্ড হওয়ার পর `python3 roles.py` — প্রত্যেকের অংশ কেটে শুরু আর শেষে কণ্ঠসহ কার্ড ("কী করবেন / কী করবেন না", `roles.json`)। ফল `roles/*.mp4`।
