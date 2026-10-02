<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Repositories\InvoiceRepository;
use RuntimeException;
use ZipArchive;

final class InvoiceArchiveService {
    public function __construct(private readonly InvoiceRepository $invoices, private readonly InvoicePdfService $pdf) {}

    /** @return array{bytes:string,filename:string,count:int} */
    public function build(int $year): array {
        $year = max(2000, min(2100, $year));
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('ZIP support is not available on this server.');
        }
        $items = $this->invoices->list()['items'] ?? [];
        $selected = array_values(array_filter($items, static function($invoice) use ($year): bool {
            if (! is_array($invoice) || ($invoice['status'] ?? 'draft') === 'draft') return false;
            $date = (string)($invoice['invoice_date'] ?? '');
            return preg_match('/^'.preg_quote((string)$year, '/').'-\\d{2}-\\d{2}$/', $date) === 1;
        }));
        if ($selected === []) throw new RuntimeException('No issued invoices or credit notes were found for the selected year.');

        $tmp = wp_tempnam('nimble-ltc-invoices-'.$year.'.zip');
        if (! is_string($tmp) || $tmp === '') throw new RuntimeException('The temporary archive could not be created.');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            wp_delete_file($tmp); throw new RuntimeException('The invoice archive could not be opened.');
        }
        foreach ($selected as $summary) {
            $invoice = $this->invoices->getByPublicId((string)($summary['public_id'] ?? ''));
            if ($invoice === []) continue;
            $zip->addFromString($this->pdf->filename($invoice), $this->pdf->render($invoice));
        }
        $count = $zip->numFiles;
        $zip->close();
        $bytes = (string)file_get_contents($tmp);
        wp_delete_file($tmp);
        if ($bytes === '' || $count < 1) throw new RuntimeException('The invoice archive was empty.');
        return ['bytes'=>$bytes,'filename'=>'fakturaarkiv-'.$year.'.zip','count'=>$count];
    }
}
