<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Vocabulary;

use App\Models\Site;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\BusinessEvidenceFilter;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyRelevanceFilter;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticRetrievalService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;

/**
 * Assemble Task 2 vocabulary from site/article business data (no provider call).
 */
final class InternalVocabularyAssembler
{
  private const SITE_KEYWORD_LIMIT = 80;

  /** Outline text sent as lexical-guard context (headings preferred). */
  private const OUTLINE_CONTEXT_LIMIT = 20000;

  /**
   * $reuseFilter is kept for constructor compatibility; Task 1B.1 removed the keyword_score
   * Site Keyword source it guarded.
   */
  public function __construct(
      private readonly InternalVocabularyReuseFilter $reuseFilter,
      private readonly VocabularyMarkdownCodec $codec = new VocabularyMarkdownCodec,
  ) {}

  /**
   * @param  array<string, mixed>  $contextExtras
   * @param  array<string, mixed>  $variables
   * @return array<string, list<string>>
   */
  public function assemble(array $contextExtras, array $variables, string $outlineMarkdown = ''): array
  {
      return $this->assembleDetailed($contextExtras, $variables, $outlineMarkdown)['groups'];
  }

  /**
   * Task 1B.2: same single assembly (one Semantic retrieval) plus per-source candidate counts for
   * Supplement statistics.
   *
   * @param  array<string, mixed>  $contextExtras
   * @param  array<string, mixed>  $variables
   * @return array{groups: array<string, list<string>>, sources: array<string, int>, candidates: int, domain_links: array{total: int, kept: int}}
   */
  public function assembleDetailed(array $contextExtras, array $variables, string $outlineMarkdown = ''): array
  {
      $this->trace = ['sources' => [], 'domain_links' => ['total' => 0, 'kept' => 0]];
      try {
          $groups = $this->assembleUnsafe($contextExtras, $variables, $outlineMarkdown);
      } catch (\Throwable $e) {
          // Tests / partial schemas must not break outline+vocabulary execution — but never fail silently.
          $this->reportFailure('assemble', $contextExtras, $e);
          $groups = [];
      }

      return [
          'groups' => $groups,
          'sources' => $this->trace['sources'],
          'candidates' => array_sum($this->trace['sources']),
          'domain_links' => $this->trace['domain_links'],
      ];
  }

  /** @var array{sources: array<string, int>, domain_links: array{total: int, kept: int}} */
  private array $trace = ['sources' => [], 'domain_links' => ['total' => 0, 'kept' => 0]];

  /** @param array<string, list<string>> $groups */
  private function count(string $source, array $groups): void
  {
      $this->trace['sources'][$source] = ($this->trace['sources'][$source] ?? 0)
          + array_sum(array_map('count', $groups));
  }

  /**
   * One failing business-data source must not erase the others (Task 1B.0).
   *
   * @param  array<string, mixed>  $contextExtras
   * @param  callable(): array<string, list<string>>  $source
   * @return array<string, list<string>>
   */
  private function fromSource(string $name, array $contextExtras, callable $source): array
  {
      try {
          return $source();
      } catch (\Throwable $e) {
          $this->reportFailure($name, $contextExtras, $e);

          return [];
      }
  }

  /**
   * Context only: ids, exception class, truncated message, location — never Article content or secrets.
   *
   * @param  array<string, mixed>  $contextExtras
   */
  private function reportFailure(string $source, array $contextExtras, \Throwable $e): void
  {
      try {
          Log::warning('Internal vocabulary source failed', [
              'source' => $source,
              'article_id' => (int) ($contextExtras['article_id'] ?? 0) ?: null,
              'site_id' => (int) ($contextExtras['site_id'] ?? 0) ?: null,
              'exception' => $e::class,
              'message' => mb_substr($e->getMessage(), 0, 300),
              'at' => basename($e->getFile()).':'.$e->getLine(),
          ]);
      } catch (\Throwable) {
          // Logging must never break vocabulary assembly.
      }
  }

  /**
   * @param  array<string, mixed>  $contextExtras
   * @param  array<string, mixed>  $variables
   * @return array<string, list<string>>
   */
  private function assembleUnsafe(array $contextExtras, array $variables, string $outlineMarkdown = ''): array
  {
      $articleId = (int) ($contextExtras['article_id'] ?? 0);
      $siteId = (int) ($contextExtras['site_id'] ?? 0);
      $article = null;

      if ($this->articlesTableReady() && $articleId > 0) {
          $article = SeoArticle::query()->find($articleId);
          if ($article instanceof SeoArticle) {
              $siteId = $siteId > 0 ? $siteId : (int) $article->site_id;
          }
      }

      if ($siteId <= 0 && $articleId <= 0) {
          return [];
      }

      $groups = [];

      $context = ['article_id' => $articleId, 'site_id' => $siteId];

      if ($this->articlesTableReady() && $articleId > 0) {
          $meta = $this->fromSource('article_meta', $context, fn (): array => $this->groupsFromArticleMeta($articleId));
          $this->count('article_meta', $meta);
          $groups = $this->mergeGroupMaps($groups, $meta);
      }

      $focus = trim((string) ($variables['focus_keyword'] ?? $variables['keyword'] ?? $variables['input'] ?? ''));
      if ($focus !== '') {
          $groups = $this->appendUnique($groups, 'Semantic keywords', [$focus]);
          $groups = $this->appendUnique($groups, 'Salient keywords', [$focus]);
          $this->count('focus', ['f' => [$focus, $focus]]);
      }

      if ($siteId > 0) {
          $guardContext = $this->retrievalContext($variables, $outlineMarkdown, $article instanceof SeoArticle ? $article : null);
          // contextExtras['vocabulary_retrieval'] === false → preview without Semantic call (Native item views).
          $retrieved = ($contextExtras['vocabulary_retrieval'] ?? true) === false ? [] : $this->fromSource(
              'vocabulary_retrieval', $context,
              fn (): array => $this->groupsFromVocabularyRetrieval($siteId, $focus, $guardContext, $articleId),
          );
          $this->count('vocabulary_retrieval', $retrieved);
          $groups = $this->mergeGroupMaps($groups, $retrieved);

          // Task 1B.2: Domain Link List entities only when lexically on-topic (no extra Semantic call).
          $relevance = implode("\n", [$focus, $guardContext, ...array_merge([], ...array_values($retrieved))]);
          $domain = $this->fromSource(
              'domain_prompt_context', $context, fn (): array => $this->groupsFromDomainPromptContext($siteId, $relevance, $focus, $this->evidenceTitle($variables, $article), $outlineMarkdown),
          );
          $this->count('domain_prompt_context', $domain);
          $groups = $this->mergeGroupMaps($groups, $domain);
      }

      return $this->normalizeGroups($groups);
  }

  /**
   * @return array<string, list<string>>
   */
    private function articlesTableReady(): bool
    {
        return Schema::connection('omi_seo_ai')->hasTable('articles');
    }

    private function groupsFromArticleMeta(int $articleId): array
    {
      $article = SeoArticle::query()->with(['articleMetas'])->find($articleId);
      if (! $article instanceof SeoArticle) {
          return [];
      }

      $raw = null;
      foreach ($article->articleMetas as $meta) {
          if ((string) ($meta->meta_key ?? '') === ArticleKeywordDistinctCounter::META_KEY) {
              $raw = $meta->meta_value;
              break;
          }
      }

      if ($raw === null) {
          // Compat: meta cleaned after successful persist — only phrases found in this article body/title.
          $siteId = (int) ($article->site_id ?? 0);

          return $siteId > 0 ? $this->groupsFromVocabularySystemTagsMatchingArticle($siteId, $article) : [];
      }

      $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

      return is_array($decoded) ? $this->groupsFromStoredPayload($decoded) : [];
  }

  /**
   * Content-scoped fallback: never dump the whole site Vocabulary inventory into one article.
   *
   * @return array<string, list<string>>
   */
  private function groupsFromVocabularySystemTagsMatchingArticle(int $siteId, SeoArticle $article): array
  {
      if (! app()->bound(VocabularySystemTagService::class)) {
          return [];
      }

      $haystack = mb_strtolower(trim(
          (string) ($article->title ?? '')."\n".(string) ($article->body ?? '')
      ));
      if ($haystack === '') {
          return [];
      }

      try {
          $phrases = app(VocabularySystemTagService::class)->phrasesForSite($siteId, self::SITE_KEYWORD_LIMIT);
      } catch (\Throwable) {
          return [];
      }

      $matched = [];
      foreach ($phrases as $phrase) {
          $candidate = trim((string) $phrase);
          if ($candidate === '') {
              continue;
          }
          if (mb_stripos($haystack, mb_strtolower($candidate)) !== false) {
              $matched[] = $candidate;
          }
      }

      if ($matched === []) {
          return [];
      }

      return $this->appendUnique([], 'Semantic keywords', $matched);
  }

  /**
   * @param  array<mixed, mixed>  $payload
   * @return array<string, list<string>>
   */
  private function groupsFromStoredPayload(array $payload): array
  {
      $groups = [];

      if (array_is_list($payload)) {
          $phrases = [];
          foreach ($payload as $item) {
              if (is_string($item) || is_numeric($item)) {
                  $phrase = trim((string) $item);
                  if ($phrase !== '') {
                      $phrases[] = $phrase;
                  }
              }
          }
          if ($phrases !== []) {
              $groups['Semantic keywords'] = $phrases;
          }

          return $groups;
      }

      foreach ($payload as $group => $items) {
          if (! is_array($items)) {
              continue;
          }
          $headingName = $this->headingLabel((string) $group);
          foreach ($items as $item) {
              $phrase = is_string($item) || is_numeric($item)
                  ? trim((string) $item)
                  : $this->phraseFromItem($item);
              if ($phrase !== '') {
                  $groups[$headingName][] = $phrase;
              }
          }
      }

      return $groups;
  }

  /**
   * Task 1B.1: Semantic retrieval over the site Vocabulary System Tag inventory (Focus Keyword query,
   * one call per article). Empty inventory / disabled / Semantic error → [] and External Vocabulary
   * continues. Heading-provenance phrases arrive as Semantic keywords; canonical groups keep their heading.
   *
   * @return array<string, list<string>>
   */
  private function groupsFromVocabularyRetrieval(int $siteId, string $focus, string $guardContext, int $articleId): array
  {
      if ($focus === '' || ! app()->bound(VocabularySemanticRetrievalService::class)) {
          return [];
      }

      $hits = app(VocabularySemanticRetrievalService::class)->retrieve(
          $siteId, $focus, $guardContext, $articleId > 0 ? $articleId : null,
      );

      $groups = [];
      foreach ($hits as $hit) {
          $phrase = trim((string) ($hit['phrase'] ?? ''));
          if ($phrase === '') {
              continue;
          }
          $groups = $this->appendUnique($groups, (string) ($hit['heading'] ?? 'Semantic keywords'), [$phrase]);
      }

      return $groups;
  }

  /**
   * Lexical-guard context: Title + outline headings when an outline exists (Generator); Title only
   * otherwise (Native Agent input has no outline yet). The Focus Keyword is added by the service.
   *
   * @param  array<string, mixed>  $variables
   */
  private function evidenceTitle(array $variables, ?SeoArticle $article): string
  {
      $title = trim((string) ($variables['post_title'] ?? $variables['title'] ?? ''));

      return $title !== '' || ! $article instanceof SeoArticle ? $title : trim((string) ($article->title ?? ''));
  }

  private function retrievalContext(array $variables, string $outlineMarkdown, ?SeoArticle $article): string
  {
      $title = trim((string) ($variables['post_title'] ?? $variables['title'] ?? ''));
      if ($title === '' && $article instanceof SeoArticle) {
          $title = trim((string) ($article->title ?? ''));
      }

      $outline = trim($outlineMarkdown) !== ''
          ? $outlineMarkdown
          : (is_string($variables['outline'] ?? null) ? (string) $variables['outline'] : '');
      $headings = [];
      foreach (preg_split('/\R/u', $outline) ?: [] as $line) {
          if (preg_match('/^\s*#{1,6}\s*(.+)$/u', $line, $m) === 1) {
              $headings[] = trim(str_replace(['**', '*'], '', $m[1]));
          }
      }
      $outlineText = $headings !== [] ? implode("\n", $headings) : trim($outline);

      return mb_substr(trim($title."\n".$outlineText), 0, self::OUTLINE_CONTEXT_LIMIT);
  }

  /**
   * @return array<string, list<string>>
   */
  private function groupsFromDomainPromptContext(int $siteId, string $relevanceContext = '', string $focus = '', string $title = '', string $outline = ''): array
  {
      $coreConnection = (new Site)->getConnectionName() ?? (string) config('database.core_connection', 'mysql');
      if (! Schema::connection($coreConnection)->hasTable('sites')) {
          return [];
      }

      $site = Site::query()->find($siteId);
      if ($site === null) {
          return [];
      }

      try {
          $context = app(SiteDomainPromptContextService::class)->getForSite($site);
      } catch (\Throwable) {
          return [];
      }
      $links = is_array($context['links'] ?? null) ? $context['links'] : [];
      $groups = [];

      $candidates = [];
      foreach ($links as $link) {
          if (! is_array($link)) {
              continue;
          }
          $phrase = trim((string) ($link['keyword'] ?? ''));
          if ($phrase === '' || $this->wordCount($phrase) < 2) {
              continue;
          }
          $candidates[] = $phrase;
      }
      // Generic-token statistics come from the whole link list; unknown relevance → dropped.
      $relevant = (new VocabularyRelevanceFilter)->filter($candidates, $relevanceContext);
      // business_evidence = offerings the site really links to that match Focus/Title/Outline as a phrase
      // (BusinessEvidenceFilter, stricter than the relevance filter) → Business Context evidence (Planner).
      $this->trace['domain_links'] = [
          'total' => count($candidates),
          'kept' => count($relevant),
          'business_evidence' => (new BusinessEvidenceFilter)->filter($candidates, $focus, $title, $outline),
      ];
      if ($relevant !== []) {
          $groups = $this->appendUnique($groups, 'Relevant entities', $relevant);
      }

      $identity = trim((string) ($context['company_short_identity'] ?? ''));
      if ($identity !== '' && $this->wordCount($identity) >= 2) {
          $groups = $this->appendUnique($groups, 'Holonymy', [$identity]);
      }

      return $groups;
  }

  /**
   * @param  array<string, list<string>>  $base
   * @param  array<string, list<string>>  $extra
   * @return array<string, list<string>>
   */
  private function mergeGroupMaps(array $base, array $extra): array
  {
      foreach ($extra as $group => $items) {
          $base = $this->appendUnique($base, (string) $group, $items);
      }

      return $base;
  }

  /**
   * @param  array<string, list<string>>  $groups
   * @param  list<string>  $items
   * @return array<string, list<string>>
   */
  private function appendUnique(array $groups, string $heading, array $items): array
  {
      $heading = $this->headingLabel($heading);
      $existing = $groups[$heading] ?? [];
      $groups[$heading] = $this->codec->dedupeItems([...$existing, ...$items]);

      return $groups;
  }

  /**
   * @param  array<string, list<string>>  $groups
   * @return array<string, list<string>>
   */
  private function normalizeGroups(array $groups): array
  {
      $normalized = [];
      foreach ($groups as $heading => $items) {
          $label = $this->headingLabel((string) $heading);
          $normalized[$label] = $this->codec->dedupeItems(is_array($items) ? $items : []);
      }

      return array_filter($normalized, static fn (array $items): bool => $items !== []);
  }

    private function headingLabel(string $raw): string
    {
        $parsed = $this->codec->parse("### {$raw}\n- placeholder");

        return array_key_first($parsed) ?? trim($raw);
    }

  private function phraseFromItem(mixed $item): string
  {
      if (is_string($item) || is_numeric($item)) {
          return trim((string) $item);
      }

      if (! is_array($item)) {
          return '';
      }

      foreach (['keyword', 'phrase', 'title'] as $key) {
          if (! isset($item[$key])) {
              continue;
          }
          $phrase = trim((string) $item[$key]);
          if ($phrase !== '') {
              return $phrase;
          }
      }

      return '';
  }

  private function wordCount(string $phrase): int
  {
      $parts = preg_split('/\s+/u', trim($phrase)) ?: [];

      return count(array_filter($parts, static fn (string $part): bool => $part !== ''));
  }
}
