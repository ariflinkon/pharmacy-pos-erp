<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The rules of law as we read them on 24 December 2026, each with its source. The super admin confirms them or enters newer
 * ones; a rule is never changed, a later one starts beside it. What nobody has confirmed says so on the settings page.
 */
return new class extends Migration
{
    public function up(): void
    {
        $act = 'ঔষধ ও কসমেটিকস আইন, ২০২৩, ';
        $web = ' (bdlaws.minlaw.gov.bd/act-print-1447.html)';
        $rules = [
            // key, value, source, confirmed, note
            ['vat', ['medicine_bp' => 240, 'other_bp' => 500], 'ব্যবসায়ী পর্যায়ের হার, সূত্রভেদে ২.৪% ও ৩%', false, 'যাচাই করুন: ২০২৬-২৭ অর্থবছরের হার, আর MRP-তে ধরা আছে কি না, হিসাবরক্ষক নিশ্চিত করবেন। ভ্যাট নিবন্ধন নম্বর (BIN) না দেওয়া পর্যন্ত কোনো বিলে ভ্যাট ধরা হয় না।'],
            ['prescription', ['only_otc_without' => true], $act.'ধারা ৪০(ঘ)'.$web, true, 'OTC ছাড়া কোনো ওষুধ, বিশেষ করে অ্যান্টিবায়োটিক, প্রেসক্রিপশন ছাড়া নয়।'],
            ['never_sold', ['government' => true, 'expired' => true, 'banned' => true, 'sample' => true], $act.'ধারা ৪০(ক) থেকে (গ)'.$web, true, 'সরকারি, মেয়াদোত্তীর্ণ, নিষিদ্ধ ও চিকিৎসকের নমুনা ওষুধ বিক্রি, মজুত বা প্রদর্শন নয়।'],
            ['mrp', ['above' => false], $act.'ধারা ৩০(৪)'.$web, true, 'নির্ধারিত সর্বোচ্চ খুচরা মূল্যের বেশি নয়।'],
            ['supervision', ['retail' => true], $act.'ধারা ৪৫'.$web, true, 'খুচরা বিক্রিতে ফার্মাসিস্ট, ডিপ্লোমা ফার্মাসিস্ট বা ফার্মেসি টেকনিশিয়ানের তত্ত্বাবধান।'],
            ['licence', ['years' => 2, 'renew_from_days' => 90], $act.'ধারা ১৫'.$web, true, 'লাইসেন্স ২ বছরের। মেয়াদ শেষের আগে, সর্বোচ্চ ৯০ দিন আগে নবায়নের আবেদন।'],
            ['online', ['licence_needed' => true, 'claims_need_permit' => true], $act.'ধারা ১৪(২) ও ৭১'.$web, true, 'লাইসেন্স ছাড়া অনলাইনে বিক্রি নয়। আরোগ্যের দাবিসহ বিজ্ঞাপনে অনুমোদন লাগে।'],
            ['antibiotic', ['register' => true, 'memo' => true, 'course' => true], 'DGDA বিজ্ঞপ্তি, নভেম্বর ২০২৫ (খবরের সূত্রে, ittefaq.com.bd/762992)', false, 'যাচাই করুন: মূল বিজ্ঞপ্তির সঙ্গে। কেনাবেচার রেজিস্টার, স্বাক্ষর ও তারিখসহ মেমো, পুরো কোর্সের পরামর্শ, শুধু লাল চিহ্নের প্যাকেট।'],
            ['shop_care', ['expired_apart' => true, 'child_under' => 12], 'মডেল মেডিসিন শপের মান, DGDA', false, 'যাচাই করুন: সর্বশেষ সংস্করণের সঙ্গে। মেয়াদোত্তীর্ণ ও নষ্ট ওষুধ লিখে, সিল করে আলাদা রাখা; ১২ বছরের কম শিশুর হাতে ওষুধ নয়।'],
            ['model', ['years' => 2], 'National Guideline on Accreditation of Model Pharmacy and Model Medicine Shop in Bangladesh', false, 'যাচাই করুন: সর্বশেষ সংস্করণের সঙ্গে। স্বীকৃতি ২ বছরের।'],
            ['controlled', ['register' => true], 'মাদকদ্রব্য নিয়ন্ত্রণ আইন, ২০১৮', false, 'যাচাই করুন: তফসিল, লাইসেন্সের শর্ত ও রেজিস্টার কত বছর রাখতে হবে।'],
            ['keeping', ['room_max' => 300, 'fridge_min' => 20, 'fridge_max' => 80, 'invoice_months' => 24], 'শুরুর মান', false, 'যাচাই করুন: ঘর সর্বোচ্চ ৩০°C, ফ্রিজ ২ থেকে ৮°C, চালান কমপক্ষে ২ বছর।'],
            ['otc_list', ['known' => false], 'DGDA', false, 'যাচাই করুন: DGDA-র সর্বশেষ OTC তালিকা। তালিকা না আসা পর্যন্ত যে ওষুধের শ্রেণি জানা নেই, তা প্রেসক্রিপশনের ওষুধ ধরা হয়।'],
        ];
        foreach ($rules as [$key, $value, $source, $confirmed, $note]) {
            DB::table('laws')->insert(['key' => $key, 'value' => json_encode($value), 'starts' => '2023-09-18', 'source' => $source, 'confirmed' => $confirmed, 'note' => $note, 'entered_by' => 'শুরুর মান', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('laws')->where('entered_by', 'শুরুর মান')->delete();
    }
};
