<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Publishes the shared history feed: one WordPress.org reading per week,
 * appended to history.json on the feed branch.
 *
 * Deliberately separate from Monitor: it reads no project config, issues or
 * artifacts, so nothing but WordPress.org's own validated data reaches the
 * feed every consumer reads.
 */
final readonly class FeedPublisher
{
    public const int WEEKS = 104;

    public function __construct(
        private WordPressOrg $wporg,
        private GitHub $github,
        private string $branch,
    ) {}

    /**
     * @return array{exit: int, message: string}
     */
    public function run(\DateTimeImmutable $now): array
    {
        $week = Week::key($now);
        $stats = $this->wporg->stats();
        if ($stats['dist'] === null) {
            return ['exit' => 1, 'message' => 'Feed not updated: ' . $stats['error']];
        }
        $core = $this->wporg->coreMinimum();

        $history = History::fromJson($this->github->getFile($this->branch, Monitor::HISTORY_FILE), $week);
        $history->upsert($week, null, $core['core_min'], $stats['dist'], $now->format(DATE_ATOM), WordPressOrg::STATS_URL);
        $history->trim(self::WEEKS);
        $this->github->commitFiles($this->branch, [Monitor::HISTORY_FILE => $history->toJson()], "Update shared PHP usage feed ({$week})");

        $message = "Feed updated for the week of {$week}: " . count($history->entries()) . ' weeks.';
        if ($core['error'] !== null) {
            $message .= ' ' . $core['error'] . '; core minimum carried over from earlier in the week, if any.';
        }
        return ['exit' => 0, 'message' => $message];
    }
}
