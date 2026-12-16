<?php

declare(strict_types=1);

use App\Services\InvoiceScanner;
use Illuminate\Http\UploadedFile;

function invoiceScannerWithText(string $text): InvoiceScanner
{
    return new class($text) extends InvoiceScanner
    {
        public function __construct(private readonly string $text) {}

        protected function readImageText(string $image): string
        {
            expect(is_file($image))->toBeTrue();

            return $this->text;
        }
    };
}

it('extracts review candidates without reading the subtotal, due date or tax as the invoice total', function (): void {
    $text = <<<'TEXT'
Supplier: Synthetic Supplies
Tax ID: TEST-123
Invoice Number: SYN-0042
Due Date: 2027-01-15
Invoice Date: 2026/12/15
Subtotal: PKR 1,000.00
Tax: PKR 180.50
Grand Total: PKR 1,180.50
Amount Due: PKR 600.00
TEXT;

    expect(invoiceScannerWithText($text)->scanInvoice(UploadedFile::fake()->image('sample.png')))
        ->toBe([
            'invoice_number' => 'SYN-0042', 'amount' => 1180.50, 'date' => '2026-12-15',
            'vendor_details' => ['name' => 'Synthetic Supplies', 'tax_id' => 'TEST-123'],
        ]);
});

it('does not guess from conflicting totals, unsupported separators, or ambiguous dates', function (string $text): void {
    expect(invoiceScannerWithText($text)->scanInvoice(UploadedFile::fake()->image('sample.jpg')))
        ->toBe(['invoice_number' => null, 'amount' => null, 'date' => null, 'vendor_details' => ['name' => null, 'tax_id' => null]]);
})->with([
    "Total: 100.00\nGrand Total: 200.00\nDate: 07/08/2026",
    "Subtotal: 100.00\nAmount Due: 25.00\nDue Date: 2026-12-15",
    "Total: 1.100,50\nDate: 2026-02-30",
    'Total: USD -10.00',
    "Total: USD 10.00\nGrand Total: PKR 10.00",
    'Invoice Total: USD 10.00 EUR',
]);

it('refuses a mislabeled file or oversized image before invoking OCR', function (): void {
    $scanner = invoiceScannerWithText('Total: 12.35');
    expect(fn () => $scanner->scanInvoice(UploadedFile::fake()->createWithContent('invoice.png', '%PDF synthetic')))
        ->toThrow(DomainException::class, 'supported PNG or JPEG')
        ->and(fn () => $scanner->scanInvoice(UploadedFile::fake()->image('large.png')->size(5200)))
        ->toThrow(DomainException::class, '5 MiB');
});

it('runs the OCR adapter over a synthetic image and returns review metadata without external processing', function (): void {
    // Freeze the external executable boundary with a local process fixture; the
    // full InvoiceScanner and Tesseract invocation still run. Nothing is uploaded.
    $dir = sys_get_temp_dir().'/invoice-ocr-fixture-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $exe = $dir.'/tesseract';
    $prior = getenv('PATH');
    try {
        file_put_contents($exe, <<<'SH'
#!/bin/sh
if [ "$1" = "--version" ]; then
  printf '%s\n' 'tesseract 5.0.0'
  exit 0
fi
test -f "$1" || exit 1
if [ "$2" = "stdout" ]; then
  printf '%s\n' 'Invoice Number: SYN-OCR-104' 'Invoice Date: 2026-12-16' 'Total: PKR 19.28'
else
  printf '%s\n' 'Invoice Number: SYN-OCR-104' 'Invoice Date: 2026-12-16' 'Total: PKR 19.28' >"$2.txt"
fi
SH);
        chmod($exe, 0700);
        putenv('PATH='.$dir.PATH_SEPARATOR.($prior ?: ''));

        expect((new InvoiceScanner())->scanInvoice(UploadedFile::fake()->image('synthetic-review.png')))
            ->toBe([
                'invoice_number' => 'SYN-OCR-104',
                'amount' => 19.28,
                'date' => '2026-12-16',
                'vendor_details' => ['name' => null, 'tax_id' => null],
            ]);
    } finally {
        putenv($prior === false ? 'PATH' : 'PATH='.$prior);
        unlink($exe);
        rmdir($dir);
    }
});
