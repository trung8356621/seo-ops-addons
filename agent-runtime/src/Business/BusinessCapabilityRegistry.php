<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Throwable;

/**
 * Agent Workspace Wave 2 registry: deterministic phrases -> read-only business capabilities.
 *
 * Capabilities are runtime-registered (internal Agent only). They are not SEO Access
 * resources, so External MCP permissions do not change.
 */
final class BusinessCapabilityRegistry
{
    private const ROLE_RANK = ['content_manager' => 1, 'planner' => 2, 'manager' => 3];

    /**
     * Analysis / recommendation intent. Such questions keep the pre-Wave-2 route
     * (semantic router, Structured RAG, Answer model): a deterministic fact table
     * would drop the reasoning the user asked for.
     */
    private const ANALYTICAL_INTENT = '/\b(?:vì sao|tại sao|phân tích|so sánh|đề xuất|gợi ý|kế hoạch|chiến lược|ưu tiên|nguyên nhân|lý do|ảnh hưởng|áp dụng|cái nào|nên (?:viết|sửa|làm|xử lý|ưu tiên|tối ưu|cải thiện)|why|analy[sz]e|compare|recommend|prioriti[sz]e)\b/u';

    /**
     * Decision / judgement intent (V0.4 WP1). "Which X should be excluded", "which articles deserve rewriting",
     * "how should this site improve": the answer is a business decision, so it must reach Native Agent reasoning
     * instead of a direct typed read. Letter lookarounds instead of , because  is ASCII-only for Vietnamese.
     */
    private const DECISION_INTENT = '/(?<!\p{L})(?:nên|có nên|đáng|xứng đáng|cần (?:loại|giữ|gộp|viết lại|xử lý|sửa|cải thiện|tối ưu)|giữ hay|loại hay|cải thiện|should|deserve|deserves|worth|improve|which\s+\w+\s+(?:to|need|needs))(?!\p{L})/u';

    /** Commands must stay on the execution/read-only-boundary path, never a deterministic read match. */
    private const MUTATION_INTENT = '/\b(?:xóa|xoá|sửa|chỉnh sửa|cập nhật|thêm|tạo|đăng|publish|unpublish|delete|remove|edit|update|create|write)\b/u';

    /** @var array<string, BusinessCapability>|null */
    private static ?array $definitions = null;

    private static ?SkillCatalog $skillCatalog = null;

    /** @return array<string, BusinessCapability> */
    public static function definitions(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }
        $all = [];
        foreach (self::groups() as $group) {
            foreach ($group::capabilities() as $capability) {
                $all[$capability->key] = $capability;
            }
        }

        return self::$definitions = $all;
    }

    /** @return list<class-string> */
    public static function groups(): array
    {
        return [
            Groups\SiteInventoryCapabilities::class,
            Groups\KeywordSemanticCapabilities::class,
            Groups\ContentTopicCapabilities::class,
            Groups\OnPageCapabilities::class,
            Groups\InternalLinkCapabilities::class,
            Groups\OperationsCapabilities::class,
        ];
    }

    public static function match(string $message): ?BusinessCapability
    {
        $text = mb_strtolower(trim($message));
        if ($text === '' || self::isAnalytical($text) || preg_match(self::MUTATION_INTENT, $text) === 1) {
            return null;
        }
        foreach (self::definitions() as $capability) {
            if ($capability->matches($text)) {
                return $capability;
            }
        }

        return null;
    }

    public static function isAnalytical(string $message): bool
    {
        $text = mb_strtolower($message);

        return preg_match(self::ANALYTICAL_INTENT, $text) === 1 || preg_match(self::DECISION_INTENT, $text) === 1;
    }

    public static function registerCatalog(?BusinessCapability $only = null): void
    {
        foreach ($only !== null ? [$only] : self::definitions() as $capability) {
            if (AgentCapabilityCatalog::known($capability->key)) {
                continue;
            }
            AgentCapabilityCatalog::register($capability->key, [
                'label' => $capability->label,
                'description' => $capability->description,
                'jev_selectable' => false,
                'execution_mode' => 'internal',
                'requires_confirmation' => false,
                'status' => 'available',
                'modules' => [$capability->module],
            ]);
        }
    }

    public static function registerHandlers(AgentOperationHandlerRegistry $registry, Container $app): void
    {
        self::registerCatalog();
        foreach (self::definitions() as $capability) {
            if ($registry->canDispatch($capability->key)) {
                continue;
            }
            $registry->register($capability->key, static fn (array $payload): AgentResponse => self::handle($capability, $payload, $app));
        }
    }

    /** @param array<string, mixed> $payload */
    public static function handle(BusinessCapability $capability, array $payload, Container $app): AgentResponse
    {
        $scope = $payload['scope'] ?? null;
        if ($scope instanceof AgentProjectScope && $scope->isAssigned()) {
            return BusinessAnswer::notice($capability->key, BusinessAnswer::SCOPE_REQUIRED,
                'Tài khoản này làm việc theo Content Project được giao, nên không xem được báo cáo cấp website này.');
        }
        if (! $scope instanceof AgentProjectScope || ! $scope->isSite() || $scope->siteId === null) {
            return BusinessAnswer::notice($capability->key, BusinessAnswer::SCOPE_REQUIRED,
                'Chức năng này phân tích dữ liệu của một website. Hãy chọn website trước khi hỏi.');
        }
        $userId = (int) ($payload['user_id'] ?? 0);
        $context = $app->make(BusinessCapabilityAccess::class)->contextFor($userId);
        if (! in_array($scope->siteId, array_map('intval', $context->siteIds), true)) {
            return BusinessAnswer::notice($capability->key, BusinessAnswer::FORBIDDEN,
                'Tài khoản này không có quyền xem dữ liệu của website đã chọn.');
        }
        if ((self::ROLE_RANK[$context->role] ?? 0) < (self::ROLE_RANK[$capability->minRole] ?? 3)) {
            return BusinessAnswer::notice($capability->key, BusinessAnswer::FORBIDDEN,
                'Vai trò hiện tại không được xem báo cáo này.');
        }

        $request = new BusinessCapabilityRequest(
            $userId,
            $scope->siteId,
            $context->role,
            (string) ($payload['message'] ?? ''),
            is_array($payload['parameters'] ?? null) ? $payload['parameters'] : [],
            $scope->dataLanguage,
        );
        try {
            [$class, $method] = $capability->handler;
            $response = $app->make($class)->{$method}($request);
        } catch (Throwable $exception) {
            Log::warning('agent_business_capability_failed', [
                'capability' => $capability->key,
                'site_id' => $scope->siteId,
                'error' => $exception::class,
            ]);

            return BusinessAnswer::notice($capability->key, BusinessAnswer::UNAVAILABLE,
                'Không đọc được dữ liệu cho yêu cầu này lúc này. Chưa có kết luận nào được đưa ra.');
        }

        $limit = self::requestedLimit(is_array($payload['parameters'] ?? null) ? $payload['parameters'] : [], (string) ($payload['message'] ?? ''));

        return $response instanceof AgentResponse ? self::stampData($response, $capability->key, $scope->siteId, $limit) : BusinessAnswer::notice(
            $capability->key, BusinessAnswer::UNAVAILABLE, 'Không đọc được dữ liệu cho yêu cầu này lúc này.');
    }

    /**
     * Requested number of records: an explicit `limit` parameter, else a count in the question
     * ("10 nhóm từ khóa", "top 5 bài", "list 20 articles"). Null when the question names no count.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function requestedLimit(array $parameters, string $message): ?int
    {
        $explicit = $parameters['limit'] ?? null;
        if (is_numeric($explicit) && (int) $explicit > 0) {
            return min(500, (int) $explicit);
        }
        $nouns = 'nhóm|bài|bài viết|từ khóa|từ khoá|keyword|keywords|chủ đề|topic|topics|trang|link|liên kết|mục|dòng|cụm|vấn đề|article|articles|page|pages|group|groups|item|items|row|rows|result|results|kết quả';
        if (preg_match('/(?<![\p{L}\d])(?:top|liệt kê|list|show|hiển thị|cho xem|lấy|xem)\s+(\d{1,3})(?!\d)/iu', $message, $m)
            || preg_match('/(?<!\d)(\d{1,3})\s+(?:'.$nouns.')(?!\p{L})/iu', $message, $m)) {
            $n = (int) $m[1];

            return $n > 0 ? min(500, $n) : null;
        }

        return null;
    }

    /** Typed payload provenance is stamped here once, not in each handler: the site and the catalog skills served. */
    private static function stampData(AgentResponse $response, string $capability, int $siteId, ?int $limit = null): AgentResponse
    {
        if ($response->data === []) {
            return $response;
        }
        $data = $response->data;
        if ($limit !== null && is_array($data['datasets'] ?? null)) {
            // The user's requested count wins over the handler's output cap ("10 nhóm" returns 10, not 25).
            foreach ($data['datasets'] as $i => $dataset) {
                $items = is_array($dataset['items'] ?? null) ? array_values($dataset['items']) : [];
                $total = (int) ($dataset['total'] ?? count($items));
                $shown = array_slice($items, 0, $limit);
                $data['datasets'][$i]['items'] = $shown;
                $data['datasets'][$i]['truncated'] = $total > count($shown);
                $data['datasets'][$i]['pagination'] = BusinessAnswer::pagination(count($shown), $total, $limit, 0);
            }
            $data['requested_limit'] = $limit;
        }

        return $response->withData(array_merge($data, [
            'site_ref' => 'site:'.$siteId,
            'skill_ids' => self::skillIdsFor($capability),
        ]));
    }

    /** @return list<string> */
    public static function skillIdsFor(string $capability): array
    {
        if (self::$skillCatalog === null) {
            try {
                self::$skillCatalog = SkillCatalog::load(dirname(__DIR__, 2).'/resources/agent/seo-ops/catalog');
            } catch (Throwable) {
                return [];
            }
        }

        return self::$skillCatalog->skillIdsForCapability($capability);
    }

    /** @internal tests only */
    public static function flush(): void
    {
        self::$definitions = null;
    }

    /**
     * @internal tests only
     *
     * @param  list<BusinessCapability>  $capabilities
     */
    public static function swap(array $capabilities): void
    {
        self::$definitions = [];
        foreach ($capabilities as $capability) {
            self::$definitions[$capability->key] = $capability;
        }
    }
}
