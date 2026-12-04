<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Operations;

use App\Support\Database\SqlExpressions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI cost aggregates from prompt_results — never reads prompt text.
 */
final class ContentProjectAiCostAggregateService
{
    private const CONNECTION = 'omi_seo_ai';

    /**
     * @param  list<int>|null  $siteIds
     * @return array{
     *     totals: array{prompt_tokens: int, completion_tokens: int, estimated_cost: float},
     *     by_model: list<array{model: string, prompt_tokens: int, completion_tokens: int, estimated_cost: float}>,
     *     by_site: list<array{site_id: int, prompt_tokens: int, completion_tokens: int, estimated_cost: float}>,
     * }
     */
    public function aggregate(?Carbon $date = null, ?array $siteIds = null): array
    {
        if (! Schema::connection(self::CONNECTION)->hasTable('prompt_results')) {
            return $this->empty();
        }

        $date = ($date ?? Carbon::today())->copy()->startOfDay();
        $end = $date->copy()->endOfDay();

        $modelExpr = $this->modelExpression();
        $c = self::CONNECTION;
        $sums = 'COALESCE(SUM('.SqlExpressions::castUnsigned(SqlExpressions::jsonText('token_usage', 'prompt_tokens', $c), $c).'), 0) AS prompt_tokens, '
            .'COALESCE(SUM('.SqlExpressions::castUnsigned(SqlExpressions::jsonText('token_usage', 'completion_tokens', $c), $c).'), 0) AS completion_tokens, '
            .'COALESCE(SUM('.SqlExpressions::castDecimal(SqlExpressions::jsonText('token_usage', 'estimated_cost', $c), 14, 6, $c).'), 0) AS estimated_cost';

        $base = DB::connection(self::CONNECTION)
            ->table('prompt_results')
            ->whereBetween('finished_at', [$date, $end])
            ->where('status', 'completed');

        if (is_array($siteIds) && $siteIds !== []) {
            $base->whereIn('site_id', $siteIds);
        }

        $totalsRow = (clone $base)->selectRaw("
            {$sums}
        ")->first();

        $byModel = (clone $base)
            ->selectRaw("
                {$modelExpr} AS model,
                {$sums}
            ")
            ->groupBy('model')
            ->orderByDesc('estimated_cost')
            ->get()
            ->map(static fn ($row): array => [
                'model' => (string) ($row->model ?? 'unknown'),
                'prompt_tokens' => (int) $row->prompt_tokens,
                'completion_tokens' => (int) $row->completion_tokens,
                'estimated_cost' => round((float) $row->estimated_cost, 6),
            ])
            ->values()
            ->all();

        $bySite = (clone $base)
            ->selectRaw("
                site_id,
                {$sums}
            ")
            ->groupBy('site_id')
            ->orderByDesc('estimated_cost')
            ->get()
            ->map(static fn ($row): array => [
                'site_id' => (int) $row->site_id,
                'prompt_tokens' => (int) $row->prompt_tokens,
                'completion_tokens' => (int) $row->completion_tokens,
                'estimated_cost' => round((float) $row->estimated_cost, 6),
            ])
            ->values()
            ->all();

        return [
            'totals' => [
                'prompt_tokens' => (int) ($totalsRow->prompt_tokens ?? 0),
                'completion_tokens' => (int) ($totalsRow->completion_tokens ?? 0),
                'estimated_cost' => round((float) ($totalsRow->estimated_cost ?? 0), 6),
            ],
            'by_model' => $byModel,
            'by_site' => $bySite,
        ];
    }

    private function modelExpression(): string
    {
        $schema = Schema::connection(self::CONNECTION);

        if ($schema->hasColumn('prompt_results', 'model_name')) {
            return "COALESCE(NULLIF(model_name, ''), ".SqlExpressions::jsonText('token_usage', 'model', self::CONNECTION).", 'unknown')";
        }

        if ($schema->hasColumn('prompt_results', 'model')) {
            return "COALESCE(NULLIF(model, ''), ".SqlExpressions::jsonText('token_usage', 'model', self::CONNECTION).", 'unknown')";
        }

        return "COALESCE(".SqlExpressions::jsonText('token_usage', 'model', self::CONNECTION).", 'unknown')";
    }

    /**
     * @return array{
     *     totals: array{prompt_tokens: int, completion_tokens: int, estimated_cost: float},
     *     by_model: list<array{model: string, prompt_tokens: int, completion_tokens: int, estimated_cost: float}>,
     *     by_site: list<array{site_id: int, prompt_tokens: int, completion_tokens: int, estimated_cost: float}>,
     * }
     */
    private function empty(): array
    {
        return [
            'totals' => [
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'estimated_cost' => 0.0,
            ],
            'by_model' => [],
            'by_site' => [],
        ];
    }
}
