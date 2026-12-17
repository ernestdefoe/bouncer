<?php

namespace ErnestDefoe\Bouncer\Tests\unit;

use ErnestDefoe\Bouncer\Geo\Recorder;
use ErnestDefoe\Bouncer\Verdict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RecorderTest extends TestCase
{
    #[Test]
    public function verdicts_count_as_the_right_class()
    {
        $cases = [
            ['S', Verdict::pass('engine', 'Googlebot', true), false],
            ['A', Verdict::pass('bot', 'PerplexityBot', true), false],
            ['B', Verdict::pass('bot', 'AhrefsBot', true), false],
            ['B', Verdict::pass('friendly', 'slackbot'), false],
            ['P', Verdict::pass('pass'), false],
            ['H', Verdict::pass('none'), false],
            ['Y', new Verdict(Verdict::BLOCK, 'bot', 'GPTBot', true), false],
            ['X', new Verdict(Verdict::CHALLENGE, 'tool', 'curl', true), false],
            ['X', new Verdict(Verdict::LIMIT, 'burst', null, true), false],
            ['F', new Verdict(Verdict::BLOCK, 'fake_engine', 'Googlebot', true), false],
            ['D', new Verdict(Verdict::CHALLENGE, 'datacentre', null, true), false],
            [null, Verdict::pass('allowed_ip'), false],
            [null, Verdict::pass('allowed_agent'), false],
            // A person's API calls are the same visit as the page that made them.
            [null, Verdict::pass('none'), true],
            [null, Verdict::pass('pass'), true],
            ['A', Verdict::pass('bot', 'PerplexityBot', true), true],
        ];

        foreach ($cases as [$class, $verdict, $api]) {
            $this->assertSame($class, Recorder::classify($verdict, $api), $verdict->reason.' '.$verdict->bot.($api ? ' (API)' : ''));
        }
    }

    #[Test]
    public function probes_match_whole_path_segments_only()
    {
        $this->assertTrue(Recorder::probe('/wp-login.php'));
        $this->assertTrue(Recorder::probe('/blog/wp-admin/setup-config.php'));
        $this->assertTrue(Recorder::probe('/.env'));
        $this->assertTrue(Recorder::probe('/.GIT/config'));
        $this->assertFalse(Recorder::probe('/d/12-wp-login-php-keeps-looping'));
        $this->assertFalse(Recorder::probe('/t/environment'));
        $this->assertFalse(Recorder::probe('/'));
    }
}
