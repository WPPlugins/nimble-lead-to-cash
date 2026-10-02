<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Documents;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\InvoiceArchiveService;

final class InvoiceArchivePage {
    public function __construct(private readonly SessionService $sessions, private readonly InvoiceArchiveService $archive) {}
    public function register(): void { add_action('template_redirect', [$this,'maybeRender'], -20); }
    public function maybeRender(): void {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) return;
        $path=(string)(wp_parse_url(isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash((string)$_SERVER['REQUEST_URI'])) : '', PHP_URL_PATH) ?: '');
        $homePath=rtrim((string)(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: ''), '/');
        $relative='/'.ltrim(substr($path, strlen($homePath)), '/');
        if (! preg_match('#^/nimble-ltc/invoices/archive/(20\\d{2})/?$#', $relative, $m)) return;
        $user=$this->sessions->currentUser();
        if (! $user || ! user_can($user,'nimble_ltc_access') || ! user_can($user,'nimble_ltc_decrypt')) { status_header(401); exit; }
        try { $file=$this->archive->build((int)$m[1]); }
        catch (\Throwable $e) { status_header(400); header('Content-Type: text/plain; charset='.get_bloginfo('charset')); echo esc_html($e->getMessage()); exit; }
        status_header(200); nocache_headers(); header('Content-Type: application/zip'); header('Content-Length: '.strlen($file['bytes'])); header('Content-Disposition: '.AttachmentHeader::build('attachment',$file['filename'])); header('X-Content-Type-Options: nosniff');
        /*
         * Et zip-arkiv, ikke en side. Kodetjekket beder om en escape-funktion
         * paa alt, der echoes; her ville den oedelaegge filen, for det er
         * raa bytes med Content-Type: application/zip og nosniff paa.
         */
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary zip payload; escaping would corrupt the download.
        echo $file['bytes'];
        exit;
    }
}
