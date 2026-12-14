<?php

namespace Tests\Feature;

use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Structural assertions for the modernized /torrents page
 * (Variant A, ADR 0014): the page must render under the modern
 * chrome, expose the search panel and the torrent table as
 * semantic landmarks with data-* markers, and must not contain
 * generated-HTML leftovers from SearchBox/TorrentTable.
 */
#[TestCategory(TestCategory::HTTP_FEATURE)]
final class TorrentsModernPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_torrents_renders_modern_chrome_and_search_panel(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withNexusCookie($user)->get('/web/torrents');

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('data-chrome="modern"', $html);
        $this->assertStringContainsString('<main id="main-content"', $html);
        $this->assertStringContainsString('nxm-searchpanel', $html);
        $this->assertStringContainsString('<details class="nxm-filters" id="ksearchboxmain"', $html);
        $this->assertStringContainsString('<fieldset', $html);
        $this->assertStringContainsString('<legend', $html);
        $searchPosition = strpos($html, 'id="searchinput"');
        $categoryPosition = strpos($html, 'nxm-category');
        $this->assertIsInt($searchPosition);
        $this->assertIsInt($categoryPosition);
        $this->assertLessThan($categoryPosition, $searchPosition);
    }

    public function test_advanced_filters_open_the_details_and_update_the_badge(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $closed = $this->withNexusCookie($user)->get('/web/torrents');
        $closed->assertOk();
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*id="ksearchboxmain"[^>]*\bopen(?:\s|>)/', (string) $closed->getContent());

        $filtered = $this->withNexusCookie($user)->get('/web/torrents?incldead=2&spstate=1');
        $filtered->assertOk();
        $html = (string) $filtered->getContent();
        $this->assertMatchesRegularExpression('/<details[^>]*id="ksearchboxmain"[^>]*\bopen(?:\s|>)/', $html);
        $this->assertStringContainsString('class="nxm-filters__count" aria-hidden="true">2</span>', $html);
    }

    public function test_valid_sort_parameters_are_hidden_and_filter_chips_have_no_links(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withNexusCookie($user)->get('/web/torrents?sort=4&type=desc');
        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('type="hidden" name="sort" value="4"', $html);
        $this->assertStringContainsString('type="hidden" name="type" value="desc"', $html);

        $this->assertSame(1, preg_match('/<details[^>]*id="ksearchboxmain".*?<\/details>/s', $html, $filters));
        $filterHtml = $filters[0] ?? '';
        preg_match_all('/<fieldset\b[^>]*>.*?<\/fieldset>/si', $filterHtml, $fieldsets);
        foreach ($fieldsets[0] as $fieldset) {
            $this->assertDoesNotMatchRegularExpression('/<a\s+href=/i', $fieldset);
        }
        preg_match_all('/<label class="nx-chip"[^>]*>.*?<\/label>/si', $html, $chips);
        foreach ($chips[0] as $chip) {
            $this->assertDoesNotMatchRegularExpression('/<a\b/i', $chip);
        }
    }

    public function test_torrents_table_renders_prepared_rows(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var Torrent $torrent */
        $torrent = Torrent::factory()->create([
            'name' => 'Structural Marker Torrent',
            'category' => 1,
            'owner' => $user->id,
            'visible' => 1,
            'banned' => 0,
            'anonymous' => 0,
            'source' => 1,
            'medium' => 1,
            'codec' => 1,
            'standard' => 1,
            'processing' => 1,
            'audiocodec' => 1,
        ]);

        // cat= pins the category filter deterministically — the default
        // listing is cached under 'category_list_mode_*' in Redis and may
        // be stale within a single test process.
        $response = $this->withNexusCookie($user)->get('/web/torrents?cat=1');
        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('nx-torrents', $html);
        $this->assertStringContainsString('data-nx="data"', $html);
        $this->assertStringContainsString('nxm-trow', $html);
        $this->assertStringContainsString('nxm-trow__title', $html);
        $this->assertStringContainsString('/web/details/'.$torrent->id, $html);
        $this->assertStringContainsString('Structural Marker Torrent', $html);
    }

    public function test_torrents_empty_state_has_status_role(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        // A search string that matches nothing forces the empty branch.
        $response = $this->withNexusCookie($user)->get('/web/torrents?search='.rawurlencode('zzz-no-such-torrent-marker'));
        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('nxm-empty', $html);
        $this->assertStringContainsString('role="status"', $html);
    }

    public function test_applied_filter_row_renders_removal_and_reset_links_for_results_and_empty_states(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $filtered = $this->withNexusCookie($user)->get('/web/torrents?incldead=2&sort=4&type=desc');
        $filtered->assertOk();
        $html = (string) $filtered->getContent();
        $this->assertStringContainsString('class="nxm-applied"', $html);
        $this->assertStringContainsString('href="/web/torrents?sort=4&amp;type=desc"', $html);
        $this->assertStringContainsString('href="/web/torrents">Reset all</a>', $html);

        $plain = $this->withNexusCookie($user)->get('/web/torrents');
        $plain->assertOk();
        $this->assertStringNotContainsString('class="nxm-applied"', (string) $plain->getContent());

        $empty = $this->withNexusCookie($user)->get('/web/torrents?search=empty-applied-filter-marker&incldead=2');
        $empty->assertOk();
        $emptyHtml = (string) $empty->getContent();
        $this->assertStringContainsString('class="nxm-applied"', $emptyHtml);
        $this->assertStringContainsString('class="nxm-empty"', $emptyHtml);
    }

    public function test_sorted_column_exposes_direction_and_short_labels(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Torrent::factory()->create([
            'category' => 1,
            'owner' => $user->id,
            'visible' => 1,
            'banned' => 0,
            'medium' => 1,
            'codec' => 1,
            'standard' => 1,
            'processing' => 1,
            'audiocodec' => 1,
        ]);

        foreach (['asc' => '▲', 'desc' => '▼'] as $type => $arrow) {
            $response = $this->withNexusCookie($user)->get('/web/torrents?sort=4&type='.$type.'&cat=1');
            $response->assertOk();
            $html = (string) $response->getContent();
            $this->assertMatchesRegularExpression('/<a\b[^>]*class="[^"]*nxm-sortmenu__item[^"]*nxm-th--sorted[^"]*"[^>]*>[^<]*'.preg_quote($arrow, '/').'</', $html);
            $this->assertSame(1, preg_match_all('/nxm-th--sorted/', $html));
        }

        foreach (['s' => 'Seeders', 'l' => 'Leechers', 'sn' => 'Snatched'] as $key => $title) {
            $this->assertStringContainsString('nxm-trow__stat--'.$key.'" title="'.$title.'"', $html);
        }
    }

    public function test_torrents_results_line_shows_count_and_current_sort(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Torrent::factory()->create([
            'category' => 1,
            'owner' => $user->id,
            'visible' => 1,
            'banned' => 0,
        ]);

        $default = $this->withNexusCookie($user)->get('/web/torrents?cat=1');
        $default->assertOk();
        $html = (string) $default->getContent();
        $this->assertStringContainsString('class="nxm-results"', $html);
        $this->assertStringContainsString('1 torrent found', $html);
        $this->assertStringContainsString('Sorted by recently added', $html);

        $sorted = $this->withNexusCookie($user)->get('/web/torrents?cat=1&sort=7&type=asc');
        $sorted->assertOk();
        $html = (string) $sorted->getContent();
        $this->assertStringContainsString('Sorted by Seeders (asc)', $html);
    }

    public function test_torrents_empty_state_offers_reset_link_when_filters_applied(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $filtered = $this->withNexusCookie($user)->get('/web/torrents?search=zzz-nothing-marker&incldead=2');
        $filtered->assertOk();
        $html = (string) $filtered->getContent();
        $this->assertMatchesRegularExpression('/<div class="nxm-empty"[^>]*>.*?href="\/web\/torrents">Reset all<\/a>/s', $html);
        $this->assertStringNotContainsString('No Torrents :(', $html);
    }

    public function test_torrents_view_toggle_switches_listing_and_persists_preference(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['torrents_view' => 'list']);
        Torrent::factory()->create([
            'category' => 1,
            'owner' => $user->id,
            'visible' => 1,
            'banned' => 0,
        ]);

        // cat= pins the category filter deterministically — the default
        // listing is cached under 'category_list_mode_*' in Redis.
        $default = $this->withNexusCookie($user)->get('/web/torrents?cat=1');
        $default->assertOk();
        $html = (string) $default->getContent();
        $this->assertStringContainsString('nxm-tlist', $html);
        $this->assertStringNotContainsString('nxm-tgrid', $html);
        $this->assertStringContainsString('nxm-viewseg', $html);

        $grid = $this->withNexusCookie($user)->get('/web/torrents?cat=1&view=grid');
        $grid->assertOk();
        $html = (string) $grid->getContent();
        $this->assertStringContainsString('nxm-tgrid', $html);
        $this->assertStringContainsString('nxm-tcard', $html);
        $user->refresh();
        $this->assertSame('grid', $user->torrents_view);

        $persisted = $this->withNexusCookie($user)->get('/web/torrents?cat=1');
        $persisted->assertOk();
        $this->assertStringContainsString('nxm-tgrid', (string) $persisted->getContent());

        $back = $this->withNexusCookie($user)->get('/web/torrents?cat=1&view=list');
        $back->assertOk();
        $this->assertStringContainsString('nxm-tlist', (string) $back->getContent());
        $user->refresh();
        $this->assertSame('list', $user->torrents_view);
    }
}
