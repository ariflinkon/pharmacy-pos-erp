<?php

namespace App\Services;

/** Names of what the books and the stock write down, for people. */
final class Words
{
    public const REASONS = ['opening' => ['শুরুর মজুদ', 'Opening stock'], 'sale' => ['বিক্রি', 'Sale'], 'return' => ['ক্রেতার ফেরত', 'Returned by a customer'], 'void' => ['বিল বাতিল', 'Cancelled bill'], 'purchase' => ['কেনা', 'Purchase'], 'purchase_return' => ['কেনা ফেরত', 'Purchase return'], 'shortage' => ['ঘাটতি মেলানো', 'Shortage settled'], 'found' => ['পাওয়া গেছে', 'Found'],
        'broken' => ['ভাঙা', 'Broken'], 'lost' => ['হারানো', 'Lost'], 'own_use' => ['নিজে ব্যবহার', 'Own use'], 'gift' => ['দান', 'Given away'], 'expired' => ['মেয়াদ শেষ', 'Expired'], 'held' => ['আলাদা রাখা', 'Kept apart'], 'destroyed' => ['ধ্বংস', 'Destroyed'], 'claim' => ['কোম্পানিতে ফেরতের জন্য', 'For return to the company'],
        'claim_back' => ['ফেরত নেওয়া হয়নি', 'Not taken back'], 'claim_taken' => ['কোম্পানি নিয়ে গেছে', 'Taken by the company'], 'claim_goods' => ['ফেরতের বদলে মাল', 'Goods for a return'], 'transfer' => ['শাখায় পাঠানো', 'Between branches'], 'count' => ['গণনার পার্থক্য', 'Count difference']];

    public const ENTRIES = ['sale' => ['বিক্রি', 'Sale'], 'return' => ['ফেরত', 'Return'], 'void' => ['বাতিল', 'Cancelled'], 'due' => ['বাকি আদায়', 'Due taken'], 'purchase' => ['মাল কেনা', 'Purchase'], 'purchase_return' => ['কেনা ফেরত', 'Purchase return'], 'supplier' => ['কোম্পানিকে টাকা', 'Paid to supplier'], 'expense' => ['খরচ', 'Expense'], 'float' => ['বাক্সে টাকা রাখা', 'Float'], 'safe' => ['বাক্স থেকে জমা', 'Put in the safe'], 'transfer_money' => ['টাকা স্থানান্তর', 'Money moved'], 'charge' => ['চার্জ', 'Charge'],
        'capital' => ['মূলধন', 'Capital'], 'draw' => ['মালিকের তোলা', 'Drawings'], 'loan' => ['ধার', 'Loan'], 'opening' => ['শুরুর হিসাব', 'Opening'], 'salary' => ['বেতন', 'Salary'], 'advance' => ['অগ্রিম বেতন', 'Salary advance'], 'short' => ['বাক্সে কম-বেশি', 'Cash difference'], 'adjust' => ['মজুদ সমন্বয়', 'Stock adjusted'], 'destroy' => ['ধ্বংস', 'Destroyed'], 'claim' => ['কোম্পানিতে ফেরত', 'Claim'], 'claim_loss' => ['ফেরতের ক্ষতি', 'Claim loss'], 'claim_settled' => ['ফেরতের টাকা', 'Claim settled'], 'shortage' => ['ঘাটতি', 'Shortage'], 'transfer' => ['শাখায় পাঠানো', 'Between branches'], 'rounding' => ['পয়সার সমন্বয়', 'Rounding'], 'count' => ['গণনা', 'Count'], 'other' => ['অন্য', 'Other']];

    /** @param array<string, array{0: string, 1: string}> $list */
    public static function of(array $list, ?string $key, string $lang = 'bn'): string
    {
        return $list[$key ?? ''][$lang === 'bn' ? 0 : 1] ?? (string) $key;
    }
}
