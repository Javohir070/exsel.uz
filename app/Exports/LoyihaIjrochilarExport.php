<?php

namespace App\Exports;

use Generator;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Faol loyihalar va ularning ijrochilari: har bir ijrochi alohida qatorda, loyiha ustunlari takrorlanadi.
 * Ijrochisi kiritilmagan loyiha ham bitta qator bo'lib chiqadi (ijrochi ustunlari bo'sh).
 * WithStrictNullComparison: shtat birligi 0 bo'lsa, katak bo'sh qolmay 0 yoziladi.
 */
class LoyihaIjrochilarExport extends DefaultValueBinder implements FromGenerator, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStrictNullComparison
{
    public const DARAJA_YOQ = "Yo'q";
    public const DARAJA_PHD = 'Fan nomzodi(PhD)';
    public const DARAJA_DSC = 'Fan doktori(DSc)';
    public const DARAJA_AKADEMIK = 'Akademik';

    // Bir odam bo'yicha xodimlar jadvalida har xil yozuv bo'lsa, eng yuqori daraja olinadi
    private const DARAJA_TARTIBI = [
        self::DARAJA_YOQ => 0,
        self::DARAJA_PHD => 1,
        self::DARAJA_DSC => 2,
        self::DARAJA_AKADEMIK => 3,
    ];

    /** @var array<string, string> JSHSHIR yoki "F.I.Sh.|tug'ilgan yil" => ilmiy daraja */
    private array $xodimDarajalari = [];

    /**
     * @param int|null $tashkilotId Faqat shu tashkilot loyihalari; null bo'lsa barcha tashkilotlar
     */
    public function __construct(private readonly ?int $tashkilotId = null)
    {
    }

    public function headings(): array
    {
        return [
            'Shartnoma raqami',
            'Loyiha raqami',
            'Loyiha nomi',
            'Loyiha boshlanish sanasi',
            'Loyiha tugash sanasi',
            'Loyiha summasi',
            'Loyiha rahbari',
            'Ijrochi tashkilot',
            'Science ID',
            'Ijrochi F.I.Sh.',
            'Lavozim',
            "Tug'ilgan yili",
            'Yoshi',
            'Ilmiy daraja',
            'Shtat birligi',
        ];
    }

    public function columnWidths(): array
    {
        return array_merge(array_fill_keys(range('A', 'O'), 31), ['H' => 98, 'C' => 60]);
    }

    /**
     * Matn matnligicha yoziladi: "9524115128" kabi shartnoma raqami songa,
     * "=" bilan boshlangan matn formulaga aylanib qolmasin.
     */
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function generator(): Generator
    {
        $this->xodimDarajalariniYukla();

        $qatorlar = DB::table('ilmiy_loyihas as l')
            ->leftJoin('loyihaijrochilars as i', 'i.ilmiy_loyiha_id', '=', 'l.id')
            ->leftJoin('tashkilots as t', 't.id', '=', 'l.tashkilot_id')
            ->where('l.is_active', 1)
            ->when($this->tashkilotId !== null, fn ($query) => $query->where('l.tashkilot_id', $this->tashkilotId))
            ->orderBy('l.id')
            ->orderBy('i.id')
            ->select([
                'l.sh_raqami', 'l.raqami', 'l.mavzusi', 'l.bosh_sana', 'l.tug_sana', 'l.sum',
                'l.rahbar_name', 'l.rahbariilmiy_darajasi', 'l.hamrahbar_fish', 't.name as tashkilot_name',
                'i.id as ijrochi_id', 'i.fio', 'i.science_id', 'i.jshshir', 'i.birth_date', 'i.shtat_birligi',
            ]);

        foreach ($qatorlar->cursor() as $qator) {
            yield [
                $qator->sh_raqami,
                $qator->raqami,
                $qator->mavzusi,
                self::sana($qator->bosh_sana),
                self::sana($qator->tug_sana),
                self::summa($qator->sum),
                $qator->rahbar_name,
                $qator->tashkilot_name,
                ...$this->ijrochiUstunlari($qator),
            ];
        }
    }

    private function ijrochiUstunlari(object $qator): array
    {
        if ($qator->ijrochi_id === null) {
            return array_fill(0, 7, null);
        }

        $ism = self::ismKaliti($qator->fio);
        $rahbarmi = $ism !== '' && $ism === self::ismKaliti($qator->rahbar_name);
        $hamrahbarmi = $ism !== '' && $ism === self::ismKaliti($qator->hamrahbar_fish);

        $yil = self::tugilganYil($qator->birth_date, $qator->jshshir);

        $daraja = $this->xodimDarajalari[trim((string) $qator->jshshir)]
            ?? $this->xodimDarajalari["{$ism}|{$yil}"]
            ?? null;

        if ($rahbarmi) {
            $daraja = self::ilmiyDaraja($qator->rahbariilmiy_darajasi) ?? $daraja;
        }

        return [
            $qator->science_id,
            trim((string) $qator->fio),
            // Ijrochining loyihadagi lavozimi tizimda saqlanmaydi, faqat rahbar va hamrahbar ma'lum
            $rahbarmi ? 'Loyiha rahbari' : ($hamrahbarmi ? 'Loyiha hamrahbari' : null),
            $yil,
            $yil ? now()->year - $yil : null,
            $daraja,
            is_numeric($qator->shtat_birligi) ? (float) $qator->shtat_birligi : $qator->shtat_birligi,
        ];
    }

    /**
     * Xodimlar jadvalida JSHSHIR ko'pincha "yoq" deb yozilgan, shuning uchun
     * ikkinchi kalit sifatida F.I.Sh. va tug'ilgan yil birgalikda ishlatiladi.
     */
    private function xodimDarajalariniYukla(): void
    {
        $xodimlar = DB::table('xodimlars')
            ->whereNotNull('ilmiy_daraja')
            ->select(['fish', 'jshshir', 'yil', 'ilmiy_daraja']);

        foreach ($xodimlar->cursor() as $xodim) {
            $daraja = self::ilmiyDaraja($xodim->ilmiy_daraja);

            if ($daraja === null) {
                continue;
            }

            $jshshir = trim((string) $xodim->jshshir);
            $ism = self::ismKaliti($xodim->fish);
            $yil = self::xodimYili($xodim->yil);

            $kalitlar = [
                preg_match('/^\d{14}$/', $jshshir) ? $jshshir : null,
                $ism !== '' && $yil ? "{$ism}|{$yil}" : null,
            ];

            foreach (array_filter($kalitlar) as $kalit) {
                $mavjud = $this->xodimDarajalari[$kalit] ?? null;

                if ($mavjud === null || self::DARAJA_TARTIBI[$daraja] > self::DARAJA_TARTIBI[$mavjud]) {
                    $this->xodimDarajalari[$kalit] = $daraja;
                }
            }
        }
    }

    /**
     * Erkin yozilgan ilmiy darajani bitta ko'rinishga keltiradi. Tushunarsiz qiymat uchun null.
     */
    public static function ilmiyDaraja(?string $qiymat): ?string
    {
        $matn = preg_replace('/[^\p{Ll} ]/u', '', mb_strtolower(trim((string) $qiymat)));

        return match (true) {
            in_array($matn, ['yoq', 'mavjud emas'], true) => self::DARAJA_YOQ,
            str_contains($matn, 'akademik') => self::DARAJA_AKADEMIK,
            str_contains($matn, 'phd'), str_contains($matn, 'falsafa'), str_contains($matn, 'nomzod') => self::DARAJA_PHD,
            str_contains($matn, 'dsc'), str_contains($matn, 'doktor') => self::DARAJA_DSC,
            default => null,
        };
    }

    /**
     * Tug'ilgan sana kiritilmagan bo'lsa, yil JSHSHIR'dan olinadi:
     * 1-raqam asrni (3-4: 1900, 5-6: 2000), 6-7-raqamlar yilni bildiradi.
     */
    public static function tugilganYil(?string $sana, ?string $jshshir): ?int
    {
        if ($sana) {
            return (int) substr($sana, 0, 4);
        }

        if (! preg_match('/^([3-6])\d{4}(\d{2})\d{7}$/', trim((string) $jshshir), $m)) {
            return null;
        }

        return ($m[1] <= 4 ? 1900 : 2000) + (int) $m[2];
    }

    /**
     * Xodimlar jadvalida sana har xil: 1980-05-12, 12.05.1980, 12/05/1980 yoki Excel seriya raqami (29353).
     */
    private static function xodimYili(?string $qiymat): ?int
    {
        $qiymat = trim((string) $qiymat);

        if (preg_match('/^\d{5}$/', $qiymat)) {
            return (int) ExcelDate::excelToDateTimeObject((int) $qiymat)->format('Y');
        }

        return preg_match('/(?:19|20)\d{2}/', $qiymat, $m) ? (int) $m[0] : null;
    }

    /**
     * Ismlarni solishtirish uchun kalit: registr, bo'sh joy va turli apostroflar hisobga olinmaydi.
     */
    private static function ismKaliti(?string $ism): string
    {
        return preg_replace('/[^\p{Lu}]/u', '', mb_strtoupper((string) $ism));
    }

    private static function summa(?string $summa): ?string
    {
        $raqam = preg_replace('/\s+/u', '', (string) $summa);

        return preg_match('/^\d+$/', $raqam) ? number_format((int) $raqam, 0, '', ' ') : $summa;
    }

    private static function sana(?string $sana): ?string
    {
        return $sana ? date('d.m.Y', strtotime($sana)) : null;
    }
}
