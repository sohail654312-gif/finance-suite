<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Http\UploadedFile;
use thiagoalessio\TesseractOCR\TesseractOCR;

/** Produces review candidates only; never stores an invoice or posts to a ledger. */
class InvoiceScanner
{
    /** @return array{invoice_number: ?string, amount: ?float, date: ?string, vendor_details: array{name: ?string, tax_id: ?string}} */
    public function scanInvoice(UploadedFile $file): array
    {
        $image = $this->convertToImage($file);

        return $this->extractInvoiceData($this->readImageText($image));
    }

    protected function readImageText(string $image): string
    {
        return new TesseractOCR($image)->run(8);
    }

    /** @return array{invoice_number: ?string, amount: ?float, date: ?string, vendor_details: array{name: ?string, tax_id: ?string}} */
    protected function extractInvoiceData(string $text): array
    {
        return [
            'invoice_number' => $this->extractInvoiceNumber($text),
            'amount' => $this->extractAmount($text),
            'date' => $this->extractDate($text),
            'vendor_details' => $this->extractVendorDetails($text),
        ];
    }

    protected function extractInvoiceNumber(string $text): ?string
    {
        preg_match('/^[ \t]*invoice[ \t]*(?:no\.?|number|#)[ \t]*[:#]?[ \t]*([A-Z0-9][A-Z0-9._\/-]{0,63})[ \t]*\r?$/mi', $text, $matches);

        return $matches[1] ?? null;
    }

    protected function extractAmount(string $text): ?float
    {
        // A subtotal, tax, payment, or remaining balance is not the invoice total.
        preg_match_all('/^[ \t]*(?:grand[ \t]+total|invoice[ \t]+total|total)[ \t]*[:\-]?[ \t]*(?:(PKR|USD|GBP|EUR|[$£€])[ \t]*)?((?:\d{1,3}(?:,\d{3}){1,3}|\d{1,12})(?:\.\d{1,2})?)[ \t]*(PKR|USD|GBP|EUR)?[ \t]*\r?$/miu', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $values = [];
        $labels = [];
        foreach ($matches as [, $prefix, $amount, $suffix]) {
            if ($prefix !== null && $suffix !== null && strtoupper($prefix) !== strtoupper($suffix)) {
                return null;
            }

            $values[] = bcadd(str_replace(',', '', $amount), '0', 2);
            if (($label = $prefix ?? $suffix) !== null) {
                $labels[] = strtoupper($label);
            }
        }
        if (count(array_unique($values)) !== 1 || count(array_unique($labels)) > 1) {
            return null;
        }

        return (float) $values[0];
    }

    protected function extractDate(string $text): ?string
    {
        preg_match('/^[ \t]*(?:invoice[ \t]+)?date[ \t]*:?[ \t]*(\d{4})[-\/](\d{2})[-\/](\d{2})[ \t]*\r?$/mi', $text, $matches);
        if (count($matches) !== 4 || ! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        return $matches[1].'-'.$matches[2].'-'.$matches[3];
    }

    /** @return array{name: ?string, tax_id: ?string} */
    protected function extractVendorDetails(string $text): array
    {
        return [
            'name' => $this->extractVendorName($text),
            'tax_id' => $this->extractTaxId($text),
        ];
    }

    protected function extractVendorName(string $text): ?string
    {
        preg_match('/^[ \t]*(?:from|supplier)[ \t]*:[ \t]*([^\r\n]{1,120})\r?$/mi', $text, $matches);

        return isset($matches[1]) && trim($matches[1]) !== '' ? trim($matches[1]) : null;
    }

    protected function extractTaxId(string $text): ?string
    {
        preg_match('/^[ \t]*tax[ \t]*id[ \t]*[:#][ \t]*([A-Z0-9][A-Z0-9-]{0,39})[ \t]*\r?$/mi', $text, $matches);

        return $matches[1] ?? null;
    }

    protected function convertToImage(UploadedFile $file): string
    {
        if (! $file->isValid() || $file->getSize() > 5 * 1024 * 1024) {
            throw new DomainException('Invoice capture requires an image no larger than 5 MiB.');
        }

        $path = $file->getPathname();
        $image = @getimagesize($path);
        if ($image === false || ! in_array($image[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            || $image[0] < 1 || $image[1] < 1 || $image[0] * $image[1] > 16_000_000) {
            throw new DomainException('Invoice capture requires a supported PNG or JPEG image.');
        }

        return $path;
    }
}
