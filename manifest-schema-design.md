# Manifest.json — Central State Tracking (Export + Import)

এই ডকুমেন্টে একটা single manifest.json ডিজাইন করা হলো যেটা Export (WordPress প্লাগিন) এবং Import (Astro/Cloudflare) — দুই সাইডেই ব্যবহৃত হবে। এটাই সব "state restore", "resume", "duplicate prevention" ফিচারের ভিত্তি।

---

## ১. State Machine (প্রতিটা ইউনিটের জীবনচক্র)

প্রতিটা এক্সপোর্টযোগ্য ইউনিট (একটা মাসের মিডিয়া, বা database chunk, বা posts chunk) নিচের state গুলোর মধ্য দিয়ে যাবে:

```
pending → processing → compressed → downloaded → (deleted)
                ↓
             failed → (retry → processing)
```

| State | মানে |
|---|---|
| `pending` | এখনো প্রসেস শুরু হয়নি |
| `processing` | কম্প্রেশন/জিপিং চলছে |
| `compressed` | জিপ ফাইল তৈরি, ডাউনলোডযোগ্য |
| `downloaded` | ইউজার অন্তত একবার ডাউনলোড ক্লিক করেছে |
| `deleted` | ইউজার ম্যানুয়ালি ডিলিট করেছে বা cron cleanup করেছে |
| `failed` | কোনো error হয়েছে, retry দরকার |

---

## ২. Export-Side Manifest (WordPress Plugin)

**পাথ:** `mukhlesur_export/{batch_id}/manifest.json`

```json
{
  "batch_id": "webp-100-pdf_mp4-20260705-131511",
  "created_at": "2026-07-05T13:15:11Z",
  "settings": {
    "compression": "webp",
    "max_chunk_mb": 100,
    "extra_extensions": ["pdf", "mp4"]
  },
  "database": {
    "status": "compressed",
    "chunks": [
      {
        "file": "db-part1.zip",
        "sha256": "a1b2c3...",
        "size_bytes": 52428800,
        "table_scope": "all",
        "date_range": null
      }
    ]
  },
  "posts": {
    "status": "processing",
    "chunks": [
      { "file": "posts-2024-01.zip", "sha256": "d4e5f6...", "size_bytes": 10485760, "date_range": "2024-01" }
    ]
  },
  "media": {
    "2024-01": {
      "status": "compressed",
      "image_count": 342,
      "chunks": [
        { "file": "media-2024-01-part1.zip", "sha256": "f7g8h9...", "size_bytes": 104857600 }
      ]
    },
    "2024-02": {
      "status": "pending",
      "image_count": 410,
      "chunks": []
    }
  }
}
```

**নিয়ম:**
- প্রতিটা compression/zip অপারেশন শেষ হওয়ার সাথে সাথেই এই ফাইল rewrite হবে (atomic write — টেম্প ফাইলে লিখে rename করা, যাতে মাঝপথে crash হলে corrupt manifest না হয়)
- Batch History dropdown এই manifest পড়েই UI render করবে — কোথায় "Compress" বাটন, কোথায় "Download" বাটন দেখাবে তা এখান থেকেই নির্ধারিত হবে
- `sha256` প্রতিটা chunk-এর জন্য বাধ্যতামূলক — এটাই import সাইডে duplicate detection-এর ভিত্তি

---

## ৩. Import-Side Tracking (D1 Table, Astro Backend)

Export manifest-এর সাথে সিঙ্ক রাখতে D1-এ একটা টেবিল:

```sql
CREATE TABLE import_progress (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  batch_id TEXT NOT NULL,
  chunk_file TEXT NOT NULL,
  sha256 TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending', -- pending | processing | done | failed
  imported_count INTEGER DEFAULT 0,
  skipped_count INTEGER DEFAULT 0,
  error_log TEXT,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(batch_id, sha256)
);
```

**ওয়ার্কফ্লো:**

1. ইউজার একটা zip chunk আপলোড করলে, প্রথমে তার `sha256` হিসাব করা হয়
2. `import_progress`-এ চেক করা হয় — এই `(batch_id, sha256)` কম্বিনেশন আগে থেকেই `done` কিনা
3. যদি `done` থাকে → স্কিপ করা হয় (silent, ইউজারকে জানানো হয় *"এই অংশ আগেই ইমপোর্ট হয়েছে"*)
4. যদি না থাকে বা `failed`/`processing` থাকে (মাঝপথে crash) → আবার প্রসেস করা হয়, শেষে `done` মার্ক হয়

এতে ব্রাউজার রিলোড, নেটওয়ার্ক ড্রপ, বা যেকোনো কারণে মাঝপথে থেমে যাওয়া import — নিরাপদে resume করা যাবে, কোনো ডুপ্লিকেট ছাড়াই।

---

## ৪. Dashboard UI Logic (Manifest থেকে UI Render)

```
manifest.media["2024-02"].status অনুযায়ী:

  pending      → [Compress and Download] বাটন দেখাবে
  processing   → স্পিনার + "প্রসেস হচ্ছে..." (বাটন ডিসেবল)
  compressed   → সবুজ [Download 📦] + লাল [Delete 🗑️] বাটন
  downloaded   → same as compressed, কিন্তু একটা ছোট ✓ আইকন যোগ (indicate করে অন্তত একবার ডাউনলোড হয়েছে)
  failed       → হলুদ [Retry ⟳] বাটন + error message tooltip
```

---

## ৫. Delete Confirmation (আগের ফিডব্যাক অনুযায়ী)

Delete বাটনে ক্লিক করলে:

```
⚠️ আপনি কি নিশ্চিত ফাইলটি সম্পূর্ণ ডাউনলোড হয়েছে?
ডিলিট করলে এটি আর ফিরে পাওয়া যাবে না, পুনরায় Compress করতে হবে।

[হ্যাঁ, ডিলিট করুন]   [না, রাখুন]
```

Confirm করলে manifest-এ ওই chunk-এর status `deleted` হবে এবং actual zip ফাইল সার্ভার থেকে মুছে যাবে। কিন্তু manifest entry থেকে যাবে (fully remove না) — যাতে ইউজার পরে দেখতে পারে যে এটা আগে compress করা হয়েছিল এবং ডিলিট হয়ে গেছে, ইতিহাস হারাবে না।

---

## ৬. গুরুত্বপূর্ণ Note — Staging vs Original

Manifest এবং UI দুই জায়গাতেই স্পষ্ট label থাকা উচিত:

> **"এটি শুধুমাত্র এক্সপোর্ট স্টেজিং কপি ডিলিট করছে — আপনার ওয়ার্ডপ্রেস মিডিয়া লাইব্রেরি অপরিবর্তিত থাকবে।"**

এই লাইনটা Delete confirmation modal-এও থাকা উচিত, যাতে ইউজার confusion বা ভয় না পায়।

---

## সারসংক্ষেপ

এই manifest.json + D1 tracking টেবিল একসাথে তিনটা ফিচারকে সম্ভব করে তুলবে:
1. **Batch History restore** (export সাইড UI state)
2. **Resume-safe import** (duplicate-free, crash-safe)
3. **Safe deletion** (confirmation সহ, history preserved)

এটাই পুরো ব্যাচ সিস্টেমের "single source of truth"।
