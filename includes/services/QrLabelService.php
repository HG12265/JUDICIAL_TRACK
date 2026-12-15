<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 06 Printable Bundle & Individual Document QR Label Builder
 * Produces black-and-white printable HTML+SVG label sheets without exposing confidential
 * party/case-content metadata or mutable destination custody inside physical labels.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class QrLabelService
{
    /**
     * Configurable physical label presets (development defaults pending court printer standards).
     *
     * @var array<string, array{key: string, label: string, width_mm: int, height_mm: int, qr_mm: int, grid_cols: int}>
     */
    public const PRESETS = [
        'a4_sheet' => [
            'key'       => 'a4_sheet',
            'label'     => 'A4 Label Sheet (2 Columns · 90mm × 52mm)',
            'width_mm'  => 90,
            'height_mm' => 52,
            'qr_mm'     => 34,
            'grid_cols' => 2,
        ],
        'bundle_standard' => [
            'key'       => 'bundle_standard',
            'label'     => 'Single Bundle Label (100mm × 58mm)',
            'width_mm'  => 100,
            'height_mm' => 58,
            'qr_mm'     => 38,
            'grid_cols' => 1,
        ],
        'doc_compact' => [
            'key'       => 'doc_compact',
            'label'     => 'Compact Document Strip (75mm × 42mm · 2 Columns)',
            'width_mm'  => 75,
            'height_mm' => 42,
            'qr_mm'     => 28,
            'grid_cols' => 2,
        ],
    ];

    /**
     * @return array{key: string, label: string, width_mm: int, height_mm: int, qr_mm: int, grid_cols: int}
     */
    public static function resolvePreset(?string $key): array
    {
        $k = is_string($key) ? trim($key) : 'a4_sheet';
        return self::PRESETS[$k] ?? self::PRESETS['a4_sheet'];
    }

    /**
     * Render one physical label card (CASE_BUNDLE or DOCUMENT) using sharp local SVG QR markup.
     * Excludes party names, case summaries, credentials, and mutable custody/destination fields.
     *
     * @param array<string, mixed> $label
     */
    public static function renderLabelCardHtml(array $label): string
    {
        $kind = (string) ($label['entity_kind'] ?? '');
        $svg = QrCodeService::renderQrSvg((string) $label['qr_token'], true);

        if ($kind === 'CASE_BUNDLE') {
            $bundleRef = e((string) $label['bundle_reference_number']);
            return <<<HTML
<article class="qr-label-card qr-label-bundle" aria-label="Case Bundle QR Label {$bundleRef}">
    <div class="qr-label-qr">{$svg}</div>
    <div class="qr-label-meta">
        <div class="qr-label-brand">JUDICIAL TRACK</div>
        <div class="qr-label-org">Salem District Judiciary</div>
        <div class="qr-label-badge">CASE BUNDLE</div>
        <div class="qr-label-ref mono">{$bundleRef}</div>
        <div class="qr-label-notice">Authorised Portal Only</div>
    </div>
</article>
HTML;
        }

        $docRef = e((string) ($label['document_reference'] ?? ''));
        $bundleRef = e((string) ($label['bundle_reference_number'] ?? ''));
        $docType = e((string) ($label['document_type_name'] ?? 'Judicial Document'));

        return <<<HTML
<article class="qr-label-card qr-label-document" aria-label="Document QR Label {$docRef}">
    <div class="qr-label-qr">{$svg}</div>
    <div class="qr-label-meta">
        <div class="qr-label-brand">JUDICIAL TRACK</div>
        <div class="qr-label-badge">DOCUMENT</div>
        <div class="qr-label-ref mono">{$docRef}</div>
        <div class="qr-label-sub mono">Bundle: {$bundleRef}</div>
        <div class="qr-label-type">{$docType}</div>
        <div class="qr-label-notice">Authorised Portal Only</div>
    </div>
</article>
HTML;
    }
}
