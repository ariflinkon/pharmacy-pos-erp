<?php

namespace App\Services;

use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\Response;
use Mpdf\Config\ConfigVariables;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * One shape for every table that leaves the screen: a title, columns and rows. The same sheet is shown, printed as a PDF
 * and written as Excel, so the three can never differ.
 *
 * A column is [key, Bangla, English, kind] with kind text, money, number, qty, date, month, time or percent.
 */
final class Paper
{
    /** Rows of one table in a PDF. */
    private const ROWS = 400;

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $columns
     * @param  iterable<array<string, mixed>|object>  $rows
     * @param  list<string>  $sum  the columns that are added up
     * @return array<string, mixed>
     */
    public static function sheet(string $bn, string $en, array $columns, iterable $rows, array $sum = [], ?string $note = null): array
    {
        $list = [];
        $total = array_fill_keys($sum, 0);
        foreach ($rows as $row) {
            $row = (array) $row;
            $list[] = array_map(fn (array $c): mixed => $row[$c[0]] ?? null, $columns);
            foreach ($sum as $key) {
                $total[$key] += (int) ($row[$key] ?? 0);
            }
        }

        return ['bn' => $bn, 'en' => $en, 'note' => $note, 'columns' => array_map(fn (array $c): array => ['key' => $c[0], 'bn' => $c[1], 'en' => $c[2], 'kind' => $c[3] ?? 'text'], $columns), 'rows' => $list,
            'total' => $sum === [] || $list === [] ? null : array_map(fn (array $c): mixed => $total[$c[0]] ?? null, $columns)];
    }

    public static function say(mixed $value, string $kind, string $lang = 'bn'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($kind) {
            'money' => Say::taka((int) $value, $lang), 'date' => Say::date((string) $value, $lang), 'month' => Say::month((string) $value, $lang), 'time' => Say::time((string) $value, $lang),
            'number', 'qty' => $lang === 'bn' ? Say::bn((string) $value) : (string) $value, 'percent' => ($lang === 'bn' ? Say::bn(rtrim(rtrim(number_format($value / 100, 2), '0'), '.')) : rtrim(rtrim(number_format($value / 100, 2), '0'), '.')).'%',
            default => (string) $value,
        };
    }

    /** @param list<array<string, mixed>> $sheets */
    public static function answer(string $as, string $name, array $sheets, string $lang = 'bn', bool $wide = false): array|Response
    {
        if ($as === 'pdf') {
            return response(self::pdf($sheets, $lang, $wide), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$name.pdf\"", 'Cache-Control' => 'private, no-store']);
        }
        if ($as === 'xlsx') {
            return response(self::xlsx($sheets, $lang), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"$name.xlsx\"", 'Cache-Control' => 'private, no-store']);
        }

        return ['sheets' => $sheets];
    }

    /** @param list<array<string, mixed>> $sheets */
    public static function xlsx(array $sheets, string $lang = 'bn'): string
    {
        $file = tempnam(sys_get_temp_dir(), 'ph');
        $writer = new Writer;
        $writer->openToFile($file);
        $bold = (new Style)->withFontBold(true);
        $names = [];
        foreach (array_values($sheets) as $i => $sheet) {
            $page = $i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $name = mb_substr(preg_replace('#[\\\\/?*:\[\]]#u', ' ', $sheet[$lang]), 0, 28);
            $names[$name] = ($names[$name] ?? 0) + 1;
            $page->setName($names[$name] > 1 ? "$name $names[$name]" : $name);
            $writer->addRow(new Row(array_map(fn (array $c): StringCell => new StringCell($c[$lang], $bold), $sheet['columns'])));
            foreach ([...$sheet['rows'], ...($sheet['total'] === null ? [] : [$sheet['total']])] as $row) {
                $cells = [];
                foreach ($row as $n => $value) {
                    $kind = $sheet['columns'][$n]['kind'];
                    // Text stays text. A name that begins with = is never a formula.
                    $cells[] = $value !== null && in_array($kind, ['money', 'number', 'qty', 'percent'], true) && is_numeric($value) ? new NumericCell(in_array($kind, ['money', 'percent'], true) ? $value / 100 : $value + 0, null) : new StringCell(in_array($kind, ['date', 'time', 'month'], true) ? self::say($value, $kind, 'en') : (string) $value, null);
                }
                $writer->addRow(new Row($cells));
            }
        }
        $writer->close();
        $bytes = (string) file_get_contents($file);
        unlink($file);

        return $bytes;
    }

    /** @param list<array<string, mixed>> $sheets */
    public static function pdf(array $sheets, string $lang = 'bn', bool $wide = false): string
    {
        $html = '';
        foreach ($sheets as $n => $sheet) {
            $html .= '<h2'.($n > 0 && count($sheet['rows']) > 25 ? ' style="page-break-before: always"' : '').'>'.e($sheet[$lang]).'</h2>'.($sheet['note'] ? '<p class="note">'.e($sheet['note']).'</p>' : '');
            if ($sheet['rows'] === []) {
                $html .= '<p class="note">'.($lang === 'bn' ? 'কিছু নেই।' : 'None.').'</p>';

                continue;
            }
            $html .= '<table><thead><tr>'.implode('', array_map(fn (array $c): string => '<th'.self::side($c).'>'.e($c[$lang]).'</th>', $sheet['columns'])).'</tr></thead><tbody>';
            foreach ($sheet['rows'] as $row) {
                $html .= self::row($row, $sheet['columns'], $lang);
            }
            $html .= ($sheet['total'] === null ? '' : self::row($sheet['total'], $sheet['columns'], $lang, ' class="total"')).'</tbody></table>';
        }

        return self::print($html, $wide ? 'A4-L' : 'A4', $lang);
    }

    /** @param list<mixed> $row @param list<array<string, string>> $columns */
    private static function row(array $row, array $columns, string $lang, string $class = ''): string
    {
        $out = '';
        foreach ($row as $n => $value) {
            $out .= '<td'.self::side($columns[$n]).'>'.nl2br(e(self::say($value, $columns[$n]['kind'], $lang))).'</td>';
        }

        return "<tr$class>$out</tr>";
    }

    /** @param array<string, string> $column */
    private static function side(array $column): string
    {
        return in_array($column['kind'], ['money', 'number', 'qty', 'percent'], true) ? ' class="r"' : '';
    }

    /** A page with the head of the shop. */
    public static function print(string $html, string $size = 'A4', string $lang = 'bn', bool $head = true): string
    {
        $shop = Shop::row();
        $id = json_decode($shop->identity ?? '{}', true) ?: [];
        $top = $head ? '<div class="head"><b>'.e($lang === 'en' && $shop->name_en ? $shop->name_en : $shop->name).'</b><br>'.e(implode(' · ', array_filter([$id['address'] ?? null, $id['phone'] ?? null, isset($id['licence']) ? ($lang === 'bn' ? 'ড্রাগ লাইসেন্স ' : 'Drug licence ').$id['licence'] : null]))).'</div>' : '';
        set_time_limit(180);                                             // the file of a whole year of a busy shop
        $temp = storage_path('app/pdf');
        is_dir($temp) || mkdir($temp, 0750, true);
        $defaults = (new ConfigVariables)->getDefaults();
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => $size, 'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 16, 'tempDir' => $temp, 'default_font' => 'siliguri', 'default_font_size' => 9,
            'fontDir' => [...$defaults['fontDir'], resource_path('fonts')], 'fontdata' => ['siliguri' => ['R' => 'HindSiliguri-Regular.ttf', 'B' => 'HindSiliguri-Bold.ttf', 'useOTL' => 0xFF]]]);
        $pdf->SetHTMLFooter('<table class="foot"><tr><td>'.e(Say::time(now()->toDateTimeString(), $lang)).'</td><td class="r">{PAGENO} / {nbpg}</td></tr></table>');
        $pdf->WriteHTML('<style>body{font-family:siliguri;color:#111}h2{font-size:13pt;margin:10pt 0 4pt}.head{border-bottom:.4mm solid #111;padding-bottom:3pt;font-size:9pt}.head b{font-size:14pt}.note{color:#444;margin:2pt 0 6pt}table{width:100%;border-collapse:collapse}th{text-align:left;border-bottom:.3mm solid #111;padding:2pt 3pt;font-size:8.5pt}td{padding:2pt 3pt;border-bottom:.1mm solid #bbb;vertical-align:top}.r{text-align:right}.total td{font-weight:bold;border-top:.3mm solid #111}.foot td{border:0;font-size:8pt;color:#555}.sign{margin-top:36pt}.sign td{border:0;padding-top:20pt;text-align:center}</style>'.$top, HTMLParserMode::DEFAULT_MODE, true, false);
        foreach (self::pieces($html) as $piece) {
            $pdf->WriteHTML($piece, HTMLParserMode::DEFAULT_MODE, false, false);
        }
        $pdf->WriteHTML('', HTMLParserMode::DEFAULT_MODE, false, true);

        return $pdf->OutputBinaryData();
    }

    /**
     * A register of a year is longer than the PDF maker takes at once, and a table of thousands of rows eats all memory.
     * So a long table becomes several, each with its head.
     *
     * @return list<string>
     */
    private static function pieces(string $html): array
    {
        $out = [];
        foreach (preg_split('#(?<=</table>)#', $html) ?: [] as $part) {
            $rows = explode('</tr>', $part);
            if (count($rows) <= self::ROWS || ! str_contains($part, '</thead>')) {
                $out[] = $part;

                continue;
            }
            [$front, $body] = explode('</thead>', $part, 2);
            $head = substr($front, (int) strpos($front, '<table')).'</thead><tbody>';
            $body = (string) preg_replace('#</?tbody>|</table>$#', '', $body);
            foreach (array_chunk(array_filter(explode('</tr>', $body), fn (string $r): bool => trim($r) !== ''), self::ROWS) as $n => $some) {
                $out[] = ($n === 0 ? $front.'</thead><tbody>' : $head).implode('</tr>', $some).'</tr></tbody></table>';
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ VAT challan (F087)

    public static function challan(int $bill): string
    {
        $b = Shop::get('bills', $bill);
        $c = $b->customer_id === null ? null : Shop::get('customers', $b->customer_id);
        $id = json_decode(Shop::row()->identity ?? '{}', true) ?: [];
        $rows = '';
        foreach (Shop::table('bill_lines')->where('bill_id', $bill)->orderBy('no')->get() as $l) {
            $was = json_decode($l->was, true);
            $rows .= '<tr><td>'.Say::bn($l->no).'</td><td>'.e(trim(($was['name'] ?? '').' '.($was['strength'] ?? ''))).'</td><td class="r">'.Say::bn($l->qty).'</td><td class="r">'.Say::taka($l->net - $l->vat).'</td><td class="r">'.Say::bn(rtrim(rtrim(number_format($l->vat_bp / 100, 2), '0'), '.')).'%</td><td class="r">'.Say::taka($l->vat).'</td><td class="r">'.Say::taka($l->net).'</td></tr>';
        }
        $buyer = $c === null ? 'সাধারণ ক্রেতা' : (string) Vault::open($c->name);

        return self::print('<p style="text-align:center"><b>গণপ্রজাতন্ত্রী বাংলাদেশ সরকার, জাতীয় রাজস্ব বোর্ড</b><br>কর চালানপত্র (মূসক-৬.৩)</p>
            <p>নিবন্ধিত ব্যক্তির নাম: '.e(Shop::row()->name).'<br>নিবন্ধিত ব্যক্তির বিআইএন: '.e($id['bin'] ?? 'সেট করা হয়নি').'<br>চালানপত্র ইস্যুর ঠিকানা: '.e($id['address'] ?? '').'</p>
            <table><tr><td>ক্রেতার নাম: '.e($buyer).'<br>ক্রেতার বিআইএন: '.e($c->bin ?? '').'<br>সরবরাহের গন্তব্যস্থল: '.e((string) Vault::open($c->address ?? null)).'</td><td>চালানপত্র নম্বর: '.e($b->memo_no).'<br>ইস্যুর তারিখ ও সময়: '.Say::time($b->at).'</td></tr></table><br>
            <table><thead><tr><th>ক্রমিক</th><th>পণ্যের বর্ণনা</th><th class="r">পরিমাণ</th><th class="r">মোট মূল্য (কর ছাড়া)</th><th class="r">মূসকের হার</th><th class="r">মূসকের পরিমাণ</th><th class="r">সকল করসহ মূল্য</th></tr></thead><tbody>'.$rows.'<tr class="total"><td colspan="5">সর্বমোট</td><td class="r">'.Say::taka($b->vat).'</td><td class="r">'.Say::taka($b->total).'</td></tr></tbody></table>
            <table class="sign"><tr><td>দায়িত্বপ্রাপ্ত ব্যক্তির স্বাক্ষর</td><td>সিল</td></tr></table>', 'A4', 'bn', false);
    }

}
