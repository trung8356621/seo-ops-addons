<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Carbon;

/**
 * Validates the import envelope against Desktop's existing SEO data import system (desktop-agent seo-data:
 * profiles.js DATASET_TYPES/VENDORS, service.js dataset meta, seo-tool-catalog `import.<vendor>` tools).
 * Desktop owns file parsing, column mapping, normalization and dedupe; the backend only accepts the resulting
 * dataset meta plus a bounded slice of normalized rows. There is no second parser here.
 *
 * Envelope: {contract?: "seo-data.dataset.v1", dataset: {id, vendor, vendor_name?, tool_id?, dataset_type,
 *            dataset_label?, site_id?, domain?, subject, collected_at, imported_at?, file_hash?, rows, mode,
 *            status?, capabilities?, warnings?, note?, market?, source_url?}, rows: list<object>}
 */
final class MarketResearchDatasetImport
{
    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $clusterSiteIds
     * @return array<string, mixed>
     */
    public static function validate(array $input, array $clusterSiteIds): array
    {
        $fail = static fn (string $msg, array $details = []) => throw new MarketResearchException('market_research_import_invalid', $msg, 422, $details);
        if (isset($input['contract']) && $input['contract'] !== MarketResearchContract::DATASET) {
            $fail('contract phải là '.MarketResearchContract::DATASET.'.');
        }
        $d = $input['dataset'] ?? null;
        if (! is_array($d)) {
            $fail('Thiếu dataset (meta của Desktop SEO data import).');
        }
        $vendor = (string) ($d['vendor'] ?? '');
        if (! in_array($vendor, MarketResearchContract::DATASET_VENDORS, true)) {
            $fail('vendor không hợp lệ.', ['allowed' => MarketResearchContract::DATASET_VENDORS]);
        }
        $type = (string) ($d['dataset_type'] ?? '');
        if (! array_key_exists($type, MarketResearchContract::DATASET_TYPES)) {
            $fail('dataset_type không hợp lệ.', ['allowed' => array_keys(MarketResearchContract::DATASET_TYPES)]);
        }
        if (($d['mode'] ?? 'snapshot') !== 'snapshot') {
            $fail('Chỉ nhận dataset mode=snapshot.');
        }
        if (isset($d['status']) && ! in_array((string) $d['status'], ['active', 'imported', 'ready'], true)) {
            $fail('Dataset ở trạng thái '.$d['status'].' không dùng làm bằng chứng.');
        }
        $subject = (string) ($d['subject'] ?? 'own');
        if (! in_array($subject, ['own', 'competitor', 'market'], true)) {
            $fail('subject phải là own, competitor hoặc market.');
        }
        $collected = null;
        try {
            $collected = isset($d['collected_at']) ? Carbon::parse((string) $d['collected_at']) : null;
        } catch (\Throwable) {
        }
        if ($collected === null || $collected->isFuture()) {
            $fail('collected_at (ngày dữ liệu được thu thập ở công cụ gốc) là bắt buộc và không ở tương lai.');
        }
        $siteId = isset($d['site_id']) && $d['site_id'] !== null && $d['site_id'] !== '' ? (int) $d['site_id'] : null;
        if ($siteId !== null && ! in_array($siteId, $clusterSiteIds, true)) {
            $fail('site_id không thuộc cụm nghiên cứu.');
        }
        $rows = $input['rows'] ?? null;
        if (! is_array($rows) || $rows === [] || ! array_is_list($rows)) {
            $fail('rows phải là danh sách dòng đã chuẩn hóa (không rỗng).');
        }
        if (count($rows) > MarketResearchContract::LIMITS['import_rows']) {
            throw new MarketResearchException('market_research_import_too_large', 'Tối đa '.MarketResearchContract::LIMITS['import_rows'].' dòng mỗi dataset; gửi phần tiêu biểu, giữ rows (tổng) trong meta.', 413);
        }
        $clean = [];
        foreach ($rows as $i => $r) {
            if (! is_array($r)) {
                $fail('rows['.$i.'] phải là object.');
            }
            $out = [];
            foreach (array_slice($r, 0, 40, true) as $k => $v) {
                $out[mb_substr((string) $k, 0, 64)] = is_scalar($v) || $v === null ? (is_string($v) ? mb_substr($v, 0, 1000) : $v) : mb_substr((string) json_encode($v, JSON_UNESCAPED_UNICODE), 0, 1000);
            }
            $clean[] = $out;
        }
        $blob = json_encode($clean, JSON_UNESCAPED_UNICODE) ?: '';
        foreach (MarketResearchOutputValidator::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $blob) === 1) {
                $fail('Dữ liệu nhập chứa chuỗi giống thông tin bí mật; đã từ chối.');
            }
        }
        $total = max(count($clean), (int) ($d['rows'] ?? 0));
        $warnings = array_values(array_map(static fn ($w): string => mb_substr((string) $w, 0, 300), array_slice((array) ($d['warnings'] ?? []), 0, 20)));
        if ($total > count($clean)) {
            $warnings[] = 'Chỉ lưu '.count($clean).'/'.$total.' dòng; dataset đầy đủ nằm ở Desktop ('.($d['id'] ?? 'dataset').').';
        }
        $id = isset($d['id']) ? mb_substr((string) $d['id'], 0, 64) : null;
        $url = isset($d['source_url']) && preg_match('#^https?://#i', (string) $d['source_url']) === 1 ? mb_substr((string) $d['source_url'], 0, 2048) : null;

        return [
            'dataset_id' => $id,
            'vendor' => $vendor,
            'vendor_name' => isset($d['vendor_name']) ? mb_substr((string) $d['vendor_name'], 0, 120) : $vendor,
            'tool_id' => isset($d['tool_id']) ? mb_substr((string) $d['tool_id'], 0, 64) : 'import.'.$vendor,
            'dataset_type' => $type,
            'subject' => $subject,
            'site_id' => $siteId,
            'label' => mb_substr((string) ($d['dataset_label'] ?? ($d['vendor_name'] ?? $vendor).' '.$type.($d['domain'] ?? '' ? ' · '.$d['domain'] : '')), 0, 255),
            'collected_at' => $collected->toDateString(),
            'imported_at' => isset($d['imported_at']) ? (string) $d['imported_at'] : now()->toIso8601String(),
            'file_hash' => isset($d['file_hash']) ? mb_substr((string) $d['file_hash'], 0, 64) : null,
            'desktop_capabilities' => array_values(array_map('strval', array_slice((array) ($d['capabilities'] ?? []), 0, 20))),
            'research_capabilities' => MarketResearchContract::DATASET_TYPES[$type],
            'market' => isset($d['market']) ? mb_substr((string) $d['market'], 0, 64) : null,
            'url' => $url,
            'note' => isset($d['note']) ? mb_substr((string) $d['note'], 0, 2000) : null,
            'row_count' => $total,
            'rows' => $clean,
            'warnings' => $warnings,
        ];
    }
}
