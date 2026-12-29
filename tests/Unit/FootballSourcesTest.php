<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** config/football.php decides which websites prove a deal: one name for two clubs, or one website in two lists, would prove the wrong one. */
class FootballSourcesTest extends TestCase
{
    public function test_every_website_and_every_club_name_stands_once(): void
    {
        $lists = require __DIR__.'/../../config/football.php';
        $domains = [...array_keys($lists['clubs']), ...array_keys($lists['bodies'])];
        $names = array_map(mb_strtolower(...), array_merge(...array_values($lists['clubs'])));

        $this->assertSame([], array_diff_assoc($domains, array_unique($domains)), 'a website in both lists');
        $this->assertSame([], array_diff_assoc($names, array_unique($names)), 'a name of two clubs');
        $this->assertSame([], array_intersect($names, ['rangers', 'united', 'city', 'athletic', 'racing', 'sporting', 'national']), 'a name many clubs share');
        foreach ([...$domains, ...array_merge(...array_values($lists['owners']))] as $domain) {
            $this->assertMatchesRegularExpression('/^(?!www\.)[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain);
        }
        $outlets = array_merge(...array_values($lists['owners']));
        $this->assertSame([], array_diff_assoc($outlets, array_unique($outlets)), 'an outlet with two owners');
        $this->assertSame([], array_values(array_intersect($outlets, $domains)), 'an outlet that also counts as official');
    }
}
