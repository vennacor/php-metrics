<?php

namespace Vennacor\Metrics\Tests;

class ExpositionTest extends TestCase
{
    public function test_render_matches_expected_text(): void
    {
        $m = $this->registry();
        $m->counter('jobs', 'Jobs "done"\\n', ['status']);
        $m->gauge('depth', 'Depth');
        $m->histogram('secs', 'Seconds', [], [0.5, 1]);
        $m->inc('jobs', ['status' => 'ok'], 2);
        $m->set('depth', 4);
        $m->observe('secs', 0.7);

        $this->assertSame(<<<'TXT'
        # HELP app_depth Depth
        # TYPE app_depth gauge
        app_depth{environment="testing"} 4
        # HELP app_jobs Jobs "done"\\n
        # TYPE app_jobs counter
        app_jobs{status="ok",environment="testing"} 2
        # HELP app_secs Seconds
        # TYPE app_secs histogram
        app_secs_bucket{environment="testing",le="0.5"} 0
        app_secs_bucket{environment="testing",le="1"} 1
        app_secs_bucket{environment="testing",le="+Inf"} 1
        app_secs_count{environment="testing"} 1
        app_secs_sum{environment="testing"} 0.7

        TXT, $m->render());
    }

    public function test_render_is_a_newline_when_nothing_is_stored(): void
    {
        $this->assertSame("\n", $this->registry()->render());
    }

    public function test_render_includes_metrics_this_process_never_defined(): void
    {
        $writer = $this->registry();
        $writer->counter('jobs', 'Jobs');
        $writer->inc('jobs');

        $this->assertStringContainsString('app_jobs{environment="testing"} 1', $this->registry()->render());
    }

    public function test_mismatched_default_labels_render_as_error_comments_without_breaking_the_scrape(): void
    {
        $a = $this->registry(['default_labels' => []]);
        $b = $this->registry(['default_labels' => ['environment' => 'testing']]);
        foreach ([$a, $b] as $r) {
            $r->counter('shared', 'Shared');
            $r->counter('other', 'Other');
        }
        $a->inc('shared');
        $b->inc('shared');
        $b->inc('other');

        $text = $b->render();
        $this->assertStringContainsString('# Error', $text);
        $this->assertStringContainsString('app_other{environment="testing"} 1', $text);
    }

    public function test_invalid_utf8_label_value_does_not_break_the_endpoint(): void
    {
        $m = $this->registry();
        $m->counter('jobs', 'Jobs', ['name']);
        $m->inc('jobs', ['name' => "bad\xff"]);
        $m->inc('jobs', ['name' => 'ok']);

        $body = $m->render();

        $this->assertStringContainsString('app_jobs{name="bad?",environment="testing"} 1', $body);
        $this->assertStringContainsString('app_jobs{name="ok",environment="testing"} 1', $body);
    }

    public function test_help_text_is_escaped(): void
    {
        $m = $this->registry();
        $m->counter('jobs', "Jobs\nper C:\\queue");
        $m->inc('jobs');

        $this->assertStringContainsString("# HELP app_jobs Jobs\\nper C:\\\\queue\n# TYPE app_jobs counter\n", $m->render());
    }
}
