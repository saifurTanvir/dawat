<?php

namespace Tests\Unit\Support;

use App\Support\BanglaSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** F152: Bangla names are found by typing them in English letters. */
class BanglaSearchTest extends TestCase
{
    public static function spellings(): array
    {
        return [
            ['উত্তর বাড্ডা', 'uttar badda'], ['উত্তর বাড্ডা', 'badda'], ['উত্তর বাড্ডা', 'uttarbadda'],
            ['মিরপুর ১০', 'mirpur 10'], ['মিরপুর-১০', 'Mirpur'], ['ধানমন্ডি', 'Dhanmondi'], ['গুলশান', 'gulshan'],
            ['খিলগাঁও', 'khilgaon'], ['মহাখালী', 'mohakhali'], ['বনশ্রী', 'banasree'], ['বসুন্ধরা', 'bashundhara'],
            ['যাত্রাবাড়ী', 'jatrabari'], ['শ্যামলী', 'shyamoli'], ['লালবাগ', 'lalbag'], ['চকবাজার', 'chawkbazar'],
            ['তেজগাঁও', 'tejgaon'], ['মতিঝিল', 'motijheel'], ['ফার্মগেট', 'farmgate'], ['ওয়ারী', 'wari'],
            ['শেওড়াপাড়া', 'shewrapara'], ['ক্যান্টনমেন্ট', 'cantonment'], ['সাভার', 'savar'],
            ['রহিমার রান্নাঘর', 'rahima'], ['ভুনা খিচুড়ি', 'khichuri'], ['মোহাম্মদপুর', 'mohammadpur'],
            ['বাড্ডা', 'বাড্ডা'], ['Rahima Kitchen', 'kitchen'],
        ];
    }

    #[DataProvider('spellings')]
    public function test_english_spellings_find_bangla_names(string $name, string $typed): void
    {
        $this->assertTrue(BanglaSearch::matches($name, $typed), "$typed should find $name");
    }

    public function test_other_names_and_word_middles_are_not_found(): void
    {
        $this->assertFalse(BanglaSearch::matches('গুলশান', 'dhanmondi'));
        $this->assertFalse(BanglaSearch::matches('বাড্ডা', 'adda'));
        $this->assertFalse(BanglaSearch::matches('মিরপুর', 'uttara'));
        // One letter is too little to search by sound; it still matches as typed.
        $this->assertFalse(BanglaSearch::matches('বাড্ডা', 'b'));
        $this->assertTrue(BanglaSearch::matches('Badda', 'b'));
    }

    public function test_sound_key(): void
    {
        $this->assertSame(' tr bd', BanglaSearch::key('উত্তর বাড্ডা'));
        $this->assertSame(' tr bd', BanglaSearch::key('Uttar Badda'));
        $this->assertSame(' mrpr 10', BanglaSearch::key('মিরপুর ১০'));
        $this->assertNull(BanglaSearch::pattern('a'));
    }

    public function test_filter_options_keeps_groups(): void
    {
        $options = [1 => 'বাড্ডা', 2 => 'গুলশান', 'ঢাকা উত্তর' => [3 => 'উত্তর বাড্ডা', 4 => 'বনানী']];

        $this->assertSame([1 => 'বাড্ডা', 'ঢাকা উত্তর' => [3 => 'উত্তর বাড্ডা']], BanglaSearch::filterOptions($options, 'badda'));
        $this->assertSame([1 => 'বাড্ডা'], BanglaSearch::filterOptions($options, 'badda', 1));
    }
}
