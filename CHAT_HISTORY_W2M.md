# W2M Exporter & MukhlesurCMS Migration — Chat History (2026-12-10)

এই নথিতে **W2M Exporter (`v2.0.0`)** WordPress প্লাগিন এবং **MukhlesurCMS WordPress Importer** নিয়ে আমাদের আজকের আলোচনার সম্পূর্ণ সারসংক্ষেপ, অডিট, সিদ্ধান্ত এবং সম্পন্ন করা কাজগুলো সংরক্ষিত রয়েছে।

---

## ১. আলোচনার মূল বিষয়সমূহ ও অডিট (Audit Findings)

### ক) W2M Exporter-এর সাথে MukhlesurCMS-এর অমিল ও ঘাটতি
1. **পোস্টের নতুন SEO ও নিউজ পোর্টাল ফিল্ড মিসিং ছিল:**
   - MukhlesurCMS-এর `posts` টেবিলে থাকা `seo_noindex`, `seo_canonical_url`, `sub_title`, `format`, `word_count`, `char_count`, `flags`, `seo_score` ফিল্ডগুলো আগের `W2M Exporter v1.2.0` এক্সপোর্ট করত না।
   - `post_date` লোকাল টাইমে থাকায় UTC ISO 8601 (`post_date_gmt`) ফরম্যাটের সাথে ৫–৬ ঘণ্টার টাইমজোন শিফট হওয়ার ঝুঁকি ছিল।
   - ক্যাটাগরি/ট্যাগের ক্ষেত্রে শুধু `slug` এক্সপোর্ট হতো, অথচ অ্যাডমিন এডিটরে চেকবক্সে `name` ম্যাচ করে।
   - পোস্টের `content` ফিল্ড মেটাডেটা JSON-এ পাঠানো হতো না।
2. **Terms, Pages, Users ও Redirects:**
   - **Terms:** `terms.seo_title` ও `terms.seo_description` (Yoast/RankMath/description) এক্সপোর্ট ও ইমপোর্ট হতো না।
   - **Pages:** স্ট্যাটিক পেজের `seo_title`, `seo_description`, `focus_keyword`, `seo_noindex` ইমপোর্ট হতো না।
   - **Users:** E-E-A-T ও Author Schema-এর জন্য `job_title`, `twitter_url`, `linkedin_url`, `facebook_url`, `instagram_url` এক্সপোর্ট/ইমপোর্ট হতো না।
   - **Redirects:** WordPress-এর Redirection প্লাগিন, RankMath Redirections এবং পুরনো পারমালিংক (`legacy_path`) থেকে অটো-`301` রিডাইরেক্ট হতো না।
3. **শেয়ার্ড হোস্টিং বাগ ও উন্নতি:**
   - `admin-ui.php`-এ Settings চেকবক্সের ভ্যালু ছিল `options`, কিন্তু `class-db-exporter.php` শুধু `settings` চেক করত।
   - সস্তা cPanel হোস্টিংয়ে PHP-তে AVIF সাপোর্ট (`imageavif` / Imagick) না থাকলে ড্রপডাউনেই তা দেখানো দরকার ছিল।
   - কম ট্রাফিকের হোস্টিংয়ে `WP-Cron` দেরিতে চললে ডিস্ক খালি করার জন্য ম্যানুয়াল **"Clean Staging Files 🧹"** বাটন প্রয়োজন ছিল।

### খ) পুরনো `W2M-v4` নোট ক্রস-চেক
- পুরনো `W2M-v4` নোটে উল্লিখিত `assets/admin.js`-এর missing HTML tags এবং `iframe` এম্বেডগুলো বর্তমান `WordpressPlugin` কোডে ইতিমধ্যেই ঠিক করা ছিল।
- শর্টকোড ক্লিনিংয়ের ক্ষেত্রে `preg_replace('/\[\/?[^\]]+\]/', '', $content)` ব্যবহার করলে বাংলা টেক্সটের `[...]` কেটে যাওয়ার ঝুঁকি ছিল — তাই শুধুমাত্র নির্দিষ্ট থিম/বিল্ডার শর্টকোড (`[vc_...]`, `[td_...]`, `[et_pb_...]`, `[elementor-template...]`, ইত্যাদি) নিরাপদভাবে পরিষ্কার করা হয়েছে।

---

## ২. GitHub রিপোজিটরি, অটো-আপডেট ও WordPress.org আলোচনা
- **GitHub রিপোজিটরি:** মূল `MukhlesurCMS` (SaaS) রিপোজিটরি **Private** রেখে, `W2M Exporter` প্লাগিনের জন্য আলাদা একটি **Public GitHub Repository** (যেমন `eTechBuilder/w2m-exporter`) রাখা সবচেয়ে ভালো।
- **এক্সিস্টিং ইউজারদের অটো-আপডেট:**
  1. **GitHub Auto-Updater (`plugin-update-checker` / `update.json`):** যুক্ত করলে ক্লায়েন্টদের WordPress ড্যাশবোর্ডেই অটোমেটিক **"Update Now"** অপশন দেখাবে (কোনো রিভিউ অপেক্ষা ছাড়াই দ্রুত আপডেট)।
  2. **WordPress.org অফিশিয়াল ডিরেক্টরি:** WordPress GPL ও Data Portability নীতিতে এক্সপোর্টার প্লাগিন অ্যাপ্রুভ করে (যেমন Ghost Exporter, Simply Static, WP All Export); `readme.txt` ও সিকিউরিটি স্ট্যান্ডার্ড মেনে সাবমিট করলে ১–৩ সপ্তাহের মধ্যে ডিরেক্টরিতে লিস্ট করা যায়।

---

## ৩. সম্পন্ন করা কাজসমূহ (Implemented Changes)

### ক) W2M Exporter (`v2.0.0`) আপডেট:
- [mukhlesur-exporter.php](mukhlesur-exporter.php): ভার্সন `2.0.0` আপডেট।
- [includes/class-db-exporter.php](includes/class-db-exporter.php): Users সোশ্যাল/জব টাইটেল, Terms SEO (`wpseo_taxonomy_meta` / RankMath), `options`/`settings` বাগ ফিক্স, ও `redirects` টেবিল এক্সপোর্ট (`wp_redirection_items` / `wp_rank_math_redirections`)।
- [includes/class-json-converter.php](includes/class-json-converter.php): `seo_noindex`, `seo_canonical_url`, `sub_title`, `format`, `post_date_gmt` (UTC ISO), `word_count`, `char_count`, `flags`, `seo_score`, `content`, `legacy_path`, ক্যাটাগরি/ট্যাগ `name`, এবং নিরাপদ শর্টকোড ক্লিনিং।
- [includes/admin-ui.php](includes/admin-ui.php), [includes/ajax-handler.php](includes/ajax-handler.php), [assets/admin.js](assets/admin.js): হোস্টিং AVIF সাপোর্ট চেক, `SEO Redirects` চেকবক্স ও ম্যানুয়াল **"Clean Staging Files 🧹"** বাটন।
- [W2M-Exporter-v2.0.0.zip](W2M-Exporter-v2.0.0.zip): WordPress-এ সরাসরি আপলোডযোগ্য ক্লিন `.zip` প্যাকেজ (`37,812 bytes`)।

### খ) MukhlesurCMS Importer প্রান্তের ফিক্স ও ক্রস-চেক:
- `src/pages/api/admin/restore-wordpress.ts`: Users, Terms SEO, Pages SEO, Posts-এর সব নতুন SEO/Health ফিল্ড, `redirects` + `legacy_path` অটো-`301`, খালি ইউজার ইমেইল `null` (UNIQUE collision ফিক্স), এবং `media.created_at` সংরক্ষণ যুক্ত করা হয়েছে।
- `src/pages/api/content/[...path].ts`: `content/`-এর পাশাপাশি `posts/` প্রিফিক্স অনুমোদন করা হয়েছে।
- `src/pages/admin/backup.astro`: বড় সাইটের ডেটাবেস আপলোডে ৫০ পোস্ট / ২০০ মিডিয়া প্রতি ব্যাচে চাংকিং ও `redirects` যুক্ত করা হয়েছে।
- `astro build --outDir dist_verify` সফলভাবে যাচাইকৃত (`BUILD_EXIT:0`)।
