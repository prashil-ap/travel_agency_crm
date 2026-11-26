<?php

namespace App\Domain\Reports;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Mpdf\Mpdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exports a report table to CSV, XLSX or PDF. A table is plain data:
 *   ['title' => ..., 'subtitle' => ..., 'columns' => [['label' => ..., 'numeric' => bool]],
 *    'rows' => [['cells' => [...], 'style' => null|'heading'|'subtotal'|'total']]]
 * Amounts arrive as exact decimal strings; XLSX cells get a numeric type with 3-decimal format so
 * spreadsheets can total them, CSV/PDF keep the exact strings. Every export is permission-checked
 * and audited; the data comes from the same tenant-scoped services as the screen.
 */
class ReportExporter
{
    public const FORMATS = ['csv' => 'CSV', 'xlsx' => 'Excel (XLSX)', 'pdf' => 'PDF'];

    public function __construct(private AuditLogger $audit, private TenantContext $context) {}

    public function download(array $table, string $format, string $permission = 'accounting.export'): StreamedResponse
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to export this report.');
        }
        abort_unless(isset(self::FORMATS[$format]), 404);

        $name = str($table['title'])->slug().'-'.now()->format('Ymd-His').'.'.$format;
        $this->audit->log('report.exported', $this->context->getOrFail(), null, ['report' => $table['title'], 'subtitle' => $table['subtitle'] ?? null, 'format' => $format]);

        $content = match ($format) {
            'csv' => $this->spreadsheet($table, new CsvWriter),
            'xlsx' => $this->spreadsheet($table, new XlsxWriter),
            'pdf' => $this->pdf($table),
        };
        $mime = ['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'][$format];

        return response()->streamDownload(fn () => print($content), $name, ['Content-Type' => $mime]);
    }

    /** Rendered HTML for print views (same markup as the PDF). */
    public function html(array $table): string
    {
        return view('reports.table', ['table' => $table, 'organisation' => $this->context->getOrFail()])->render();
    }

    private function spreadsheet(array $table, CsvWriter|XlsxWriter $writer): string
    {
        $file = tempnam(sys_get_temp_dir(), 'rpt');
        $writer->openToFile($file);
        $xlsx = $writer instanceof XlsxWriter;
        $bold = (new Style)->setFontBold();
        $number = (new Style)->setFormat('#,##0.000');
        $boldNumber = (new Style)->setFontBold()->setFormat('#,##0.000');

        $writer->addRow(Row::fromValues([$table['title']], $bold));
        if (! empty($table['subtitle'])) {
            $writer->addRow(Row::fromValues([$table['subtitle']]));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(array_column($table['columns'], 'label'), $bold));

        foreach ($table['rows'] as $row) {
            $strong = in_array($row['style'] ?? null, ['heading', 'subtotal', 'total'], true);
            $values = [];
            $styles = [];
            foreach ($row['cells'] as $i => $cell) {
                $numeric = ($table['columns'][$i]['numeric'] ?? false) && $cell !== null && $cell !== '' && is_numeric($cell);
                // XLSX: numeric cell so the sheet can sum; the stored value is the exact 3-dp decimal.
                $values[] = $numeric && $xlsx ? (float) $cell : ($cell ?? '');
                if ($numeric && $xlsx) {
                    $styles[$i] = $strong ? $boldNumber : $number;
                }
            }
            $writer->addRow(Row::fromValuesWithStyles($values, $strong ? $bold : null, $styles));
        }
        $writer->close();
        $content = file_get_contents($file);
        @unlink($file);

        return $content;
    }

    private function pdf(array $table): string
    {
        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }
        $wide = count($table['columns']) > 6;
        $mpdf = new Mpdf([
            'tempDir' => $tmp, 'format' => $wide ? 'A4-L' : 'A4',
            'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 10, 'margin_right' => 10,
            'default_font' => 'dejavusans', 'autoScriptToLang' => true, 'autoLangToFont' => true,
        ]);
        $mpdf->SetTitle($table['title']);
        $mpdf->SetFooter($table['title'].'||Page {PAGENO} of {nbpg}');
        $mpdf->WriteHTML($this->html($table));

        return $mpdf->Output('', 'S');
    }
}
