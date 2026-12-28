<?php

namespace Tests\Unit;

use App\Support\ProjectState;
use PHPUnit\Framework\TestCase;

class ProjectStateTest extends TestCase
{
    public function test_status_and_note_from_two_machines_both_survive(): void
    {
        $base = $this->state('10:00', 'aktuell', null, [$this->decided('10:00', 'aktuell')]);
        $timo = $this->state('10:05', 'fertig', null, [...$base->history, $this->decided('10:05', 'fertig')]);
        $friend = $this->state('10:07', 'aktuell', 'Bass lauter', [...$base->history, $this->noted('10:07', 'Bass lauter', 'Kumpel')]);

        $merged = $this->mergeBothWays($timo, $friend);

        $this->assertSame('fertig', $merged->status);
        $this->assertSame('Bass lauter', $merged->note);
        $this->assertCount(3, $merged->history);
    }

    public function test_the_latest_decision_wins_and_the_other_stays_in_the_history(): void
    {
        $merged = $this->mergeBothWays(
            $this->state('10:05', 'fertig', null, [$this->decided('10:05', 'fertig')]),
            $this->state('10:06', 'weg', null, [$this->decided('10:06', 'weg', 'Kumpel')]),
        );

        $this->assertSame('weg', $merged->status);
        $this->assertSame(['fertig', 'weg'], array_column($merged->history, 'to'));
    }

    public function test_a_later_comment_does_not_make_an_old_status_win(): void
    {
        $merged = $this->mergeBothWays(
            $this->state('10:20', 'aktuell', null, [$this->decided('10:00', 'aktuell'), ['at' => $this->at('10:20'), 'by' => 'Timo', 'kind' => 'comment', 'text' => 'schön']]),
            $this->state('10:10', 'fertig', null, [$this->decided('10:00', 'aktuell'), $this->decided('10:10', 'fertig', 'Kumpel')]),
        );

        $this->assertSame('fertig', $merged->status);
    }

    public function test_taking_a_decision_back_counts_as_a_decision(): void
    {
        $merged = $this->mergeBothWays(
            $this->state('10:10', null, null, [$this->decided('10:00', 'weg'), $this->decided('10:10', null)]),
            $this->state('10:00', 'weg', null, [$this->decided('10:00', 'weg')]),
        );

        $this->assertNull($merged->status);
    }

    public function test_decisions_from_before_the_history_only_lose_to_real_ones(): void
    {
        $old = $this->state('10:30', 'material', null, []);

        $this->assertSame('material', $this->mergeBothWays($old, new ProjectState('id'))->status);
        $this->assertSame('fertig', $this->mergeBothWays($old, $this->state('10:10', 'fertig', null, [$this->decided('10:10', 'fertig')]))->status);
    }

    public function test_the_same_second_gives_the_same_result_everywhere(): void
    {
        $merged = $this->mergeBothWays(
            $this->state('10:00', 'fertig', '10', [$this->decided('10:00', 'fertig'), $this->noted('10:00', '10')]),
            $this->state('10:00', 'weg', '1e1', [$this->decided('10:00', 'weg', 'Kumpel'), $this->noted('10:00', '1e1', 'Kumpel')]),
        );

        $this->assertSame('weg', $merged->status);
        $this->assertCount(4, $merged->history);
    }

    public function test_equal_comments_are_counted_not_doubled(): void
    {
        $twice = array_fill(0, 2, ['at' => $this->at('10:00'), 'by' => 'Timo', 'kind' => 'comment', 'text' => 'Zweimal']);
        $merged = $this->mergeBothWays($this->state('10:00', null, null, $twice), $this->state('10:00', null, null, [$twice[0]]));

        $this->assertSame($twice, $merged->history);
    }

    /**
     * Zufällige Abläufe: Egal in welcher Reihenfolge und wie oft, am Ende
     * steht überall dieselbe Datei.
     */
    public function test_any_order_of_merging_ends_in_the_same_file(): void
    {
        mt_srand(20261227);

        for ($round = 0; $round < 400; $round++) {
            $base = $this->randomChanges(new ProjectState('id'), 'Timo');
            $a = $this->randomChanges($base, 'Timo');
            $b = $this->randomChanges($base, 'Kumpel');

            // Rechner 1 hat a, Rechner 2 hat b, und beide sehen Datei und Konfliktkopie.
            $first = $b->merge($a)->merge($a);
            $second = $b->merge($b)->merge($a);
            $third = $a->merge($b)->merge($b)->merge($a);

            $this->assertSame($first->encode(), $second->encode(), "Runde {$round}");
            $this->assertSame($first->encode(), $third->encode(), "Runde {$round}");
            $this->assertSame($first->encode(), $first->merge($second)->encode());
        }
    }

    private function randomChanges(ProjectState $state, string $by): ProjectState
    {
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            $at = max(sprintf('2026-01-01T10:00:%02dZ', mt_rand(0, 9)), max([...array_column($state->history, 'at'), '']));
            $stamp = max((string) $state->updatedAt, substr($at, 0, -1).sprintf('.%03dZ', mt_rand(0, 3)));

            if (mt_rand(0, 1) === 1) {
                $state = new ProjectState('id', $stamp, $state->status, $state->note, $this->randomComment($state->history, $at, $by));

                continue;
            }

            $value = ['aktuell', 'fertig', 'weg', null][mt_rand(0, 3)];
            $isStatus = mt_rand(0, 1) === 1;
            $entry = $isStatus ? ['at' => $at, 'by' => $by, 'kind' => 'status', 'to' => $value] : ['at' => $at, 'by' => $by, 'kind' => 'note', 'text' => $value];

            $state = new ProjectState('id', $stamp, $isStatus ? $value : $state->status, $isStatus ? $state->note : $value, [...$state->history, ProjectState::entry($entry)]);
        }

        return $state;
    }

    /**
     * Schreibt, bearbeitet oder löscht einen Kommentar.
     *
     * @param  list<array<string, string>>  $history
     * @return list<array<string, string>>
     */
    private function randomComment(array $history, string $at, string $by): array
    {
        $own = array_filter($history, fn (array $entry): bool => $entry['kind'] === 'comment' && $entry['by'] === $by);

        if ($own === [] || mt_rand(0, 2) === 0) {
            return [...$history, $this->commented($at, 'Text '.mt_rand(0, 99), $by)];
        }

        $old = $own[array_rand($own)];
        $rest = array_values(array_filter($history, fn (array $entry): bool => $entry !== $old));
        $removed = $this->removed($at, $old);

        return mt_rand(0, 1) === 1
            ? [...$rest, $removed]
            : [...$rest, $removed, ProjectState::entry(['text' => 'Neu '.mt_rand(0, 99), 'edited' => $at] + $old)];
    }

    /**
     * @return array<string, string>
     */
    private function commented(string $at, string $text, string $by = 'Timo'): array
    {
        return ProjectState::entry(['at' => $at, 'by' => $by, 'kind' => 'comment', 'text' => $text]);
    }

    /**
     * @param  array<string, string>  $comment
     * @return array<string, string>
     */
    private function removed(string $at, array $comment): array
    {
        return ProjectState::entry(['at' => $at, 'by' => $comment['by'], 'kind' => ProjectState::REMOVED, 'ref' => ProjectState::fingerprint($comment)]);
    }

    public function test_a_removed_comment_does_not_come_back(): void
    {
        $comment = $this->commented($this->at('10:00'), 'Zu laut');
        $answer = $this->commented($this->at('10:03'), 'Finde ich nicht', 'Kumpel');

        $merged = $this->mergeBothWays(
            $this->state('10:05', null, null, [$this->removed($this->at('10:05'), $comment)]),
            $this->state('10:03', null, null, [$comment, $answer]),
        );

        $this->assertSame(['comment', 'removed'], array_column($merged->history, 'kind'));
        $this->assertStringNotContainsString('Zu laut', $merged->encode());
    }

    private function mergeBothWays(ProjectState $a, ProjectState $b): ProjectState
    {
        $merged = $a->merge($b);

        $this->assertSame($merged->encode(), $b->merge($a)->encode());
        $this->assertTrue($merged->equals($merged->merge($a)->merge($b)));

        return $merged;
    }

    /**
     * @param  list<array<string, string>>  $history
     */
    private function state(string $time, ?string $status, ?string $note, array $history): ProjectState
    {
        return new ProjectState('id', '2026-01-01T'.$time.':00.000Z', $status, $note, $history);
    }

    /**
     * @return array<string, string>
     */
    private function decided(string $time, ?string $to, string $by = 'Timo'): array
    {
        return ProjectState::entry(['at' => $this->at($time), 'by' => $by, 'kind' => 'status', 'to' => $to]);
    }

    /**
     * @return array<string, string>
     */
    private function noted(string $time, string $text, string $by = 'Timo'): array
    {
        return ProjectState::entry(['at' => $this->at($time), 'by' => $by, 'kind' => 'note', 'text' => $text]);
    }

    private function at(string $time): string
    {
        return '2026-01-01T'.$time.':00Z';
    }
}
