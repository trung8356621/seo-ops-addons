<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStrategyReader as Reader;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordTopicLinker;
use Omnichannel\Addons\ContentProjects\Services\Keywords\StrategyDifference;
use PHPUnit\Framework\TestCase;

/** Pure checks: what ties a keyword to a topic of the strategy, and what a new strategy version asks to look at again. */
final class KeywordStrategyLinkTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function topics(): array
    {
        return [
            ['id' => 'day', 'name' => 'Túi vải đay và túi giữ nhiệt', 'content_scope' => 'Đặt may túi đay. Không viết về balo quà tặng.', 'skill_node_ids' => ['n_bag'], 'status' => 'active'],
            ['id' => 'tech', 'name' => 'Trung tâm tri thức kỹ thuật vật liệu', 'content_ideas' => ['Cách sửa khóa kéo', 'Quà tặng cho xưởng'], 'skill_node_ids' => ['n_tech'], 'status' => 'active'],
            ['id' => 'shop', 'name' => 'Khảo giá xưởng may', 'keywords_hint' => ['xưởng may balo', 'may balo'], 'skill_node_ids' => ['n_shop'], 'status' => 'active'],
            ['id' => 'off', 'name' => 'Túi canvas', 'status' => 'paused'],
        ];
    }

    private function link(string $phrase, array $more = []): array
    {
        return (new KeywordTopicLinker($this->topics(), ['in lụa'], ['Balo quà tặng doanh nghiệp']))->link(['phrase' => $phrase] + $more);
    }

    public function test_a_link_needs_a_reason_that_can_be_shown(): void
    {
        $this->assertSame(['day', 'topic_name', 'giu nhiet'], array_values(array_intersect_key($this->link('cơ chế giữ nhiệt của túi'), ['topic_id' => 0, 'basis' => 0, 'match' => 0])));
        $this->assertSame(['shop', 'suggested_keyword'], [$this->link('xưởng may ba lô quận 5')['topic_id'], $this->link('xưởng may ba lô quận 5')['basis']], 'ba lô is balo');
        $this->assertSame('stored', $this->link('từ bất kỳ', ['stored' => ['gone', 'tech']])['basis'], 'a stored topic that still exists wins');
        $this->assertSame('core_topic', $this->link('giá in lụa túi')['basis']);
        // Words every topic of the industry has tie nothing; a paused topic is not in use.
        foreach (['kỹ thuật may túi', 'chất liệu vải', 'trung tâm ngoại ngữ', 'túi canvas đẹp'] as $p) {
            $this->assertNull($this->link($p)['basis'], $p);
        }
    }

    public function test_a_description_counts_only_with_the_agents_group_and_never_for_another_websites_subject(): void
    {
        $this->assertNull($this->link('khóa kéo bị kẹt')['topic_id']);
        $this->assertSame(['tech', 'topic_content'], [$this->link('khóa kéo bị kẹt', ['node' => 'n_tech'])['topic_id'], $this->link('khóa kéo bị kẹt', ['node' => 'n_tech'])['basis']]);
        $gift = $this->link('ý tưởng quà tặng', ['node' => 'n_tech']);
        $this->assertSame([null, 'group', ['tech']], [$gift['topic_id'], $gift['basis'], $gift['candidates']], 'another website has a topic about gifts');
        $this->assertNotSame('topic_content', $this->link('balo quà tặng', ['node' => 'n_bag'])['basis'], 'the scope itself hands it away');
    }

    public function test_five_states_and_undetermined_is_never_a_fit(): void
    {
        $linker = new KeywordTopicLinker($this->topics());
        $read = static fn (array $f, ?StrategyDifference $d = null): array => Reader::evaluate($f + ['surveyed' => true, 'version' => 1], $linker, false, $d);

        $this->assertSame([Reader::NOT_SURVEYED, false], array_values(array_intersect_key($read(['phrase' => 'vali kéo', 'surveyed' => false]), ['state' => 0, 'in_strategy' => 0])));
        $fit = $read(['phrase' => 'túi giữ nhiệt', 'relevance' => 'core']);
        $this->assertSame([Reader::FIT, true], [$fit['state'], $fit['in_strategy']]);
        $group = $read(['phrase' => 'vali kéo', 'relevance' => 'core', 'group' => 'n_bag']);
        $this->assertSame([Reader::UNKNOWN, false], [$group['state'], $group['in_strategy']], 'the group alone is no proof');
        $this->assertSame(Reader::UNKNOWN, $read(['phrase' => 'túi giữ nhiệt', 'relevance' => null])['state']);
        $off = $read(['phrase' => 'phối đồ', 'relevance' => 'off_strategy', 'group' => 'n_bag']);
        $this->assertSame([Reader::OFF, false], [$off['state'], $off['in_strategy']]);
    }

    public function test_only_a_change_of_content_reopens_and_only_where_it_happened(): void
    {
        $linker = new KeywordTopicLinker($this->topics());
        $before = $this->topics();
        $meta = $before;
        $meta[0]['skill_node_ids'][] = 'n_new';
        $meta[1]['keywords_hint'] = ['khóa kéo'];
        $meta[2]['reason'] = 'khác';
        $this->assertTrue((new StrategyDifference($before, $meta))->none(), 'groups, suggested keywords and notes ask for no new survey');

        $after = $before;
        $after[1]['goal'] = 'Mục tiêu mới';
        $change = new StrategyDifference($before, $after);
        $this->assertSame(['added' => [], 'removed' => [], 'changed' => ['tech']], $change->topics);
        $state = static fn (string $phrase, string $relevance, string $group): string => Reader::evaluate(['phrase' => $phrase, 'surveyed' => true, 'relevance' => $relevance, 'group' => $group, 'version' => 1], $linker, false, $change)['state'];
        $this->assertSame(Reader::RECHECK, $state('chỉ may', 'core', 'n_tech'));
        $this->assertSame(Reader::UNKNOWN, $state('vali kéo', 'core', 'n_bag'), 'a group nobody touched stays as it was');
        $this->assertSame(Reader::FIT, $state('túi giữ nhiệt', 'core', 'n_tech'), 'still tied to a topic of now');
        $this->assertSame(Reader::RECHECK, $state('chỉ may', 'off_strategy', 'n_tech'));
        $this->assertSame(Reader::OFF, $state('phối đồ', 'off_strategy', 'n_bag'));
        $this->assertSame(Reader::OFF, $state('chỉ may', 'junk', 'n_tech'), 'junk stays junk');

        // A topic that moved to another website is gone here; the same content has the same key there.
        $this->assertSame(['tech'], (new StrategyDifference($before, [$before[0], $before[2]]))->topics['removed']);
        $this->assertSame(StrategyDifference::fingerprint($before[1]), StrategyDifference::fingerprint(['id' => 'other', 'skill_node_ids' => []] + $before[1]));
    }
}
