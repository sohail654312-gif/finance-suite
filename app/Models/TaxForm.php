<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\IsTenantModel;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property-read Customer|null $customer
 */
class TaxForm extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    protected $primaryKey = 'tax_form_id';

    #[\Override]
    protected $fillable = [
        'form_type',
        'customer_id',
        'tax_year',
        'total_payments',
        'total_tax_withheld',
        'status',
        'form_data',
    ];

    #[\Override]
    protected $casts = [
        'form_data' => 'array',
        'total_payments' => 'decimal:2',
        'total_tax_withheld' => 'decimal:2',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function supportsDraftPdf(): bool
    {
        return $this->draftPdfView() !== null;
    }

    private function draftPdfView(): ?string
    {
        return match (strtoupper((string) $this->form_type)) {
            '1099-MISC' => 'tax-forms.1099-misc',
            default => null,
        };
    }

    public function generatePDF()
    {
        $view = $this->draftPdfView();
        if ($view === null || $this->customer === null) {
            throw new DomainException('A draft PDF is not available for this form.');
        }

        $data = [
            'form' => $this,
            'customer' => $this->customer,
        ];

        $pdf = Pdf::loadView($view, $data);

        return $pdf->download($this->form_type.'_'.$this->tax_year.'.pdf');
    }

    public function getTaxSummaryAttribute()
    {
        return $this->form_data['tax_summary'] ?? [];
    }
}
