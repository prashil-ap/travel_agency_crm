<?php

/**
 * Render a Markdown document from docs/ to a branded PDF (uses the project's own CommonMark + mPDF).
 *
 *   php scripts/md-to-pdf.php docs/DEMO-GUIDE.md docs/DEMO-GUIDE.pdf "Demo Guide"
 */

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use Mpdf\Mpdf;

require __DIR__.'/../vendor/autoload.php';

[$script, $source, $target, $title] = array_pad($argv, 4, null);
if (! $source || ! $target) {
    fwrite(STDERR, "Usage: php scripts/md-to-pdf.php <source.md> <target.pdf> [title]\n");
    exit(1);
}
$markdown = file_get_contents($source);
if ($markdown === false || trim($markdown) === '') {
    fwrite(STDERR, "Cannot read {$source}\n");
    exit(1);
}
$title ??= trim(ltrim(strtok($markdown, "\n"), '# '));

$env = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]);
$env->addExtension(new CommonMarkCoreExtension);
$env->addExtension(new GithubFlavoredMarkdownExtension);   // tables, task lists, strikethrough
$body = (string) (new MarkdownConverter($env))->convert($markdown);

// Task-list checkboxes and arrows render better as text in mPDF.
$body = str_replace(['<input disabled="" type="checkbox">', '<input checked="" disabled="" type="checkbox">'], ['☐', '☑'], $body);

$css = <<<'CSS'
body { font-family: dejavusans; font-size: 9.6pt; color: #1f2933; line-height: 1.45; }
h1 { font-size: 20pt; color: #243b53; margin: 0 0 4pt; border-bottom: 2.5pt solid #168c83; padding-bottom: 6pt; }
h2 { font-size: 13.5pt; color: #243b53; margin: 18pt 0 6pt; padding-bottom: 3pt; border-bottom: 0.6pt solid #d3dae3; page-break-after: avoid; }
h3 { font-size: 11pt; color: #168c83; margin: 12pt 0 4pt; page-break-after: avoid; }
p { margin: 0 0 6pt; }
a { color: #168c83; text-decoration: none; }
strong { color: #102a43; }
code { font-family: dejavusansmono; font-size: 8.4pt; background: #eef2f6; color: #243b53; padding: 0 2pt; }
pre { background: #f4f6f9; border: 0.6pt solid #d3dae3; border-left: 2.5pt solid #168c83; padding: 6pt 8pt; font-size: 8pt; }
pre code { background: none; padding: 0; }
blockquote { margin: 6pt 0; padding: 5pt 9pt; background: #effaf9; border-left: 2.5pt solid #168c83; color: #334e68; }
table { width: 100%; border-collapse: collapse; margin: 4pt 0 10pt; font-size: 8.6pt; }
th { background: #243b53; color: #ffffff; text-align: left; padding: 4pt 5pt; font-weight: bold; }
td { padding: 4pt 5pt; border-bottom: 0.5pt solid #d3dae3; vertical-align: top; }
tr:nth-child(even) td { background: #f7f9fb; }
ul, ol { margin: 0 0 6pt 0; padding-left: 14pt; }
li { margin-bottom: 2.5pt; }
hr { border: 0; border-top: 0.6pt solid #d3dae3; margin: 10pt 0; }
.cover { margin-bottom: 10pt; }
.cover .brand { font-size: 8.5pt; color: #168c83; font-weight: bold; letter-spacing: 1pt; text-transform: uppercase; }
.cover .meta { font-size: 8.5pt; color: #627d98; }
CSS;

$generated = (new DateTimeImmutable('now', new DateTimeZone('Asia/Muscat')))->format('d M Y');
$html = '<div class="cover"><div class="brand">Travel Agency Suite · Operations &amp; Accounting</div>'
    .'<div class="meta">Demo: https://travel.heavens.co.in/app/ · Generated '.$generated.'</div></div>'.$body;

// Preview mode: a .html target writes the exact markup/CSS the PDF is rendered from.
if (str_ends_with(strtolower($target), '.html')) {
    file_put_contents($target, '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.htmlspecialchars($title).'</title><style>'
        .str_replace(['dejavusansmono', 'dejavusans'], ['Consolas, monospace', 'Segoe UI, Arial, sans-serif'], $css)
        .' body{max-width:180mm;margin:12mm auto;}</style></head><body>'.$html.'</body></html>');
    echo "Written {$target} (HTML preview)\n";
    exit(0);
}

$tmp = sys_get_temp_dir().'/mpdf-docs';
if (! is_dir($tmp)) {
    mkdir($tmp, 0775, true);
}
$mpdf = new Mpdf([
    'tempDir' => $tmp, 'format' => 'A4', 'margin_top' => 16, 'margin_bottom' => 16, 'margin_left' => 15, 'margin_right' => 15,
    'default_font' => 'dejavusans', 'autoScriptToLang' => true, 'autoLangToFont' => true,
]);
$mpdf->SetTitle($title);
$mpdf->SetAuthor('Travel Agency Suite');
$mpdf->SetHTMLFooter('<table width="100%" style="font-size:7.5pt;color:#829ab1;border:0"><tr>'
    .'<td style="border:0">'.htmlspecialchars($title).'</td><td style="border:0;text-align:right">Page {PAGENO} of {nbpg}</td></tr></table>');
$mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
$mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
$mpdf->Output($target, \Mpdf\Output\Destination::FILE);

echo "Written {$target} (".number_format(filesize($target) / 1024, 1)." KB, {$mpdf->page} pages)\n";
