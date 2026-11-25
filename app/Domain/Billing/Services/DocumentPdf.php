<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Shared\Money\Money;
use Mpdf\Mpdf;

/**
 * Renders documents to PDF with mPDF (UTF-8, Arabic/RTL capable via automatic font selection).
 * Issued documents print their snapshotted customer/seller details, so reprints show the
 * original values.
 */
class DocumentPdf
{
    public function forDocument(SalesDocument $doc): string
    {
        $doc->loadMissing(['lines', 'customer', 'related']);

        return $this->render('billing.pdf.document', [
            'doc' => $doc,
            'seller' => $doc->seller_snapshot ?? app(BillingSettings::class)->sellerSnapshot(),
            'buyer' => $doc->customer_snapshot ?? ['name' => $doc->customer->name, 'code' => $doc->customer->code, 'address' => $doc->customer->address,
                'tax_number' => $doc->customer->tax_number, 'cr_number' => $doc->customer->cr_number, 'phone' => $doc->customer->phone, 'email' => $doc->customer->email],
            'decimals' => Currency::decimalsFor($doc->currency),
            'footer' => app(BillingSettings::class)->get('invoice_footer'),
        ], ($doc->number ?? 'draft').'.pdf');
    }

    public function forReceipt(Receipt $receipt): string
    {
        $receipt->loadMissing(['customer', 'allocations.document']);

        return $this->render('billing.pdf.receipt', [
            'receipt' => $receipt,
            'seller' => app(BillingSettings::class)->sellerSnapshot(),
            'decimals' => Currency::decimalsFor($receipt->currency),
        ], $receipt->number.'.pdf');
    }

    public static function money(string|int|float|null $amount, int $decimals): string
    {
        $r = Money::round($amount ?? '0', $decimals);
        [$int, $frac] = array_pad(explode('.', ltrim($r, '-')), 2, '');

        return (str_starts_with($r, '-') ? '-' : '').number_format((int) $int).($decimals ? '.'.$frac : '');
    }

    private function render(string $view, array $data, string $title): string
    {
        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }

        $mpdf = new Mpdf([
            'tempDir' => $tmp,
            'format' => 'A4',
            'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 12, 'margin_right' => 12,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);
        $mpdf->SetTitle($title);
        $mpdf->WriteHTML(view($view, $data)->render());

        return $mpdf->Output('', 'S');
    }
}
