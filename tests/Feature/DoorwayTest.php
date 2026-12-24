<?php

namespace Tests\Feature;

use App\Services\Catalog;
use App\Services\Platform;
use App\Services\Reader;
use App\Services\Tables;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Every page of the shop opens, and what comes in from a file, a picture or the shop next door is looked at first. */
class DoorwayTest extends TestCase
{
    private function made(array $in): int
    {
        return $this->product($in + ['release' => '', 'same_key' => Catalog::sameKey($in['ingredients'], 'tablet', $in['release'] ?? '')]);
    }

    public function test_every_address_that_shows_something_opens_in_an_empty_shop_and_in_a_working_one(): void
    {
        $open = function (): void {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $uri = $route->uri();
                if (! in_array('GET', $route->methods(), true) || ! str_starts_with($uri, 'api/v1/') || str_starts_with($uri, 'api/v1/admin') || preg_match('/\{(?!book|kind)/', $uri)) {
                    continue;
                }
                $books = str_contains($uri, '{book}') ? ['antibiotic', 'controlled'] : (str_contains($uri, '{kind}') ? ['open', 'close'] : ['']);
                foreach ($books as $value) {
                    $answer = $this->as('owner', 'GET', preg_replace('/\{\w+\}/', $value, substr($uri, 7)));
                    // 4xx is an answer in words (something is missing from the question). 5xx is a page that does not work.
                    $this->assertLessThan(500, $answer->getStatusCode(), "$uri: ".substr((string) $answer->getContent(), 0, 600));
                    if ($answer->getStatusCode() >= 400) {
                        $this->assertNotEmpty($answer->json('error.bn') ?? $answer->json('errors'), "$uri answers {$answer->getStatusCode()} without words.");
                    }
                }
            }
        };
        $open();
        $p = $this->product();
        $this->batch($p, 100, '03/2027', 1000, 700);
        $this->sale([['product_id' => $p, 'qty' => 4]], 400)->assertOk();
        $open();
        $this->assertBooks();
    }

    public function test_12_an_old_batch_keeps_its_price_and_the_radar_shows_the_new_one(): void
    {
        $p = $this->product();
        $old = $this->batch($p, 20, '03/2027', 1000, 700);
        $new = $this->batch($p, 20, '12/2028', 1800, 1200, no: 'B2');
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000)->assertOk();
        $this->assertSame([10, 20], [$this->left($old), $this->left($new)]);
        $radar = json_encode($this->as('owner', 'GET', 'stock/prices')->assertOk()->json());
        $this->assertStringContainsString('1800', $radar);
        $this->assertStringContainsString('1000', $radar);
        $this->sale([['product_id' => $p, 'qty' => 5, 'price' => 900]], 900)->assertStatus(422);
        $this->assertSame(10, $this->left($old));
    }

    public function test_16_only_the_same_medicine_is_offered_instead(): void
    {
        $one = [['name' => 'Alfa', 'strength' => '500 mg']];
        // Through the same door as the screen, which works out what counts as the same medicine.
        $asked = $this->made(['name' => 'Asked', 'ingredients' => $one]);
        $same = $this->made(['name' => 'Same', 'ingredients' => $one]);
        $slow = $this->made(['name' => 'Slow', 'ingredients' => $one, 'release' => 'SR']);
        $mixed = $this->made(['name' => 'Mixed', 'ingredients' => [...$one, ['name' => 'Beta', 'strength' => '30 mg']]]);
        $weak = $this->made(['name' => 'Weak', 'ingredients' => [['name' => 'Alfa', 'strength' => '250 mg']]]);
        foreach ([$same, $slow, $mixed, $weak] as $id) {
            $this->batch($id, 50, '12/2028', 1000, 700);
        }
        $names = collect($this->as('owner', 'GET', "products/$asked/same")->assertOk()->json())->flatten(1)->pluck('name')->filter()->values()->all();
        $this->assertSame(['Same'], $names);
    }

    public function test_a_strip_from_the_shop_next_door_is_on_the_shelf_at_once(): void
    {
        $p = $this->product();
        $in = ['uuid' => (string) Str::uuid(), 'from' => 'পাশের ফার্মেসি', 'product_id' => $p, 'batch_no' => 'N7', 'exp' => '06/2028', 'qty' => 10, 'paid' => 9000, 'mrp' => 1000];
        $this->as('owner', 'POST', 'purchases/quick', $in)->assertOk();
        $this->as('owner', 'POST', 'purchases/quick', $in)->assertOk();
        $this->assertSame(10, (int) Shop::table('stock')->sum('qty'));
        $this->assertSame('neighbour', Shop::table('suppliers')->value('kind'));
        $this->as('owner', 'POST', 'purchases/quick', ['uuid' => (string) Str::uuid(), 'from' => ''] + $in)->assertStatus(422);
        $this->assertBooks();
    }

    public function test_an_invoice_in_excel_becomes_lines_and_no_stock(): void
    {
        $file = UploadedFile::fake()->createWithContent('invoice.csv', "Invoice 77,,,,\nProduct Name,Batch No,Expiry Date,Qty,MRP\nNapatest 500,B9,06/2028,10,12.50\nTotal,,,,125\n");
        $lines = Reader::table($file->getRealPath(), 'invoice.csv');
        $this->assertCount(1, $lines);
        $this->assertSame(['Napatest 500', 'B9', '10', null], [$lines[0]['name'], $lines[0]['batch_no'], $lines[0]['packs'], $lines[0]['sure']]);
        $this->assertSame(0, Shop::table('batches')->count());
    }

    public function test_an_excel_file_that_claims_millions_of_rows_is_refused(): void
    {
        $make = function (string $row): string {
            $file = tempnam(sys_get_temp_dir(), 'x');
            $zip = new \ZipArchive;
            $zip->open($file, \ZipArchive::OVERWRITE);
            $zip->addFromString('xl/workbook.xml', '<workbook/>');
            $zip->addFromString('xl/worksheets/sheet1.xml', "<worksheet><sheetData>$row</sheetData></worksheet>");
            $zip->close();

            return $file;
        };
        foreach (['<row r="99999999"><c r="A1"/></row>', '<row r="1"><c r="XFDXX1"/></row>', '<row r="1"><c a="'.str_repeat('x', 5000).'" r="A1"/></row>'] as $row) {
            try {
                Tables::read($make($row), 'a.xlsx');
                $this->fail('It was opened.');
            } catch (Fail $e) {
                $this->assertSame('BIG_FILE', $e->why);
            }
        }
    }

    public function test_a_picture_goes_nowhere_until_it_is_switched_on_and_carries_no_name(): void
    {
        Http::fake(['reader.test/*' => Http::response(['lines' => [['name' => 'Napatest', 'dose' => '011', 'batch_no' => '0012', 'days' => 7, 'sure' => 0.6, 'advice' => 'x']]])]);
        try {
            Reader::picture('prescription', 'bytes', 'image/jpeg');
            $this->fail('The picture went out although reading is off.');
        } catch (Fail $e) {
            $this->assertSame('NOT_SET_UP', $e->why);
        }
        Http::assertNothingSent();
        Shop::set(['reader_on' => true]);
        config(['pharmacy.reader' => 'https://reader.test/read', 'pharmacy.reader_key' => 'k']);
        Platform::turn('reader', true);
        $lines = Reader::picture('prescription', 'bytes', 'image/jpeg');
        $this->assertSame(['name' => 'Napatest', 'dose' => '011', 'batch_no' => '0012', 'days' => 7.0, 'sure' => 0.6], $lines[0]);
        Http::assertSent(fn ($r): bool => array_keys($r->data()) === ['kind', 'mime', 'data']);
    }

    /** Test 31: the letters that break first when a font or a PDF maker cannot join Bangla. */
    public function test_31_bangla_words_stay_whole_in_every_pdf(): void
    {
        $words = 'ক্ষুদ্র, স্ত্রী, প্রেসক্রিপশন, মেয়াদোত্তীর্ণ, র‍্যাক';
        $c = $this->as('owner', 'POST', 'customers', ['name' => $words, 'phone' => '01712345678'])->assertOk()->json('id');
        $pdf = $this->as('owner', 'GET', "customers/$c/monthly")->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $file = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($file, $pdf);
        $fonts = (string) shell_exec('pdffonts '.escapeshellarg($file).' 2>/dev/null');
        unlink($file);
        $fonts === '' && $this->markTestIncomplete('pdffonts (poppler-utils) is needed to look inside the PDF.');
        $this->assertStringContainsString('HindSiliguri', str_replace([' ', '-'], '', $fonts));
    }
}
