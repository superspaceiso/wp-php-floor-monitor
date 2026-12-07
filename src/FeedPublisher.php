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

    /**
     * @param ?bool $asApp whether the token is the feed app's (true), the workflow's own (false),
     *                     or unknown (null, e.g. a local run); only used to explain a refused push
     */
    public function __construct(
        private WordPressOrg $wporg,
        private GitHub $github,
        private string $branch,
        private ?bool $asApp = null,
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
        try {
            $this->github->commitFiles($this->branch, [Monitor::HISTORY_FILE => $history->toJson()], "Update shared PHP usage feed ({$week})");
        } catch (GitHubException $e) {
            if (!str_contains($e->getMessage(), 'Repository rule violations')) {
                throw $e;
            }
            return ['exit' => 1, 'message' => $this->refused($e)];
        }

        $message = "Feed updated for the week of {$week}: " . count($history->entries()) . ' weeks.';
        if ($core['error'] !== null) {
            $message .= ' ' . $core['error'] . '; core minimum carried over from earlier in the week, if any.';
        }
        return ['exit' => 0, 'message' => $message];
    }

    /** Why a ruleset refused the push, and what to change. */
    private function refused(GitHubException $e): string
    {
        $message = "Feed not updated: a ruleset on the `{$this->branch}` branch refused the push ({$e->getMessage()}). "
            . 'Only actors on its bypass list can write to it. ';
        return $message . match ($this->asApp) {
            false => "This run used the workflow's own token because FEED_APP_ID isn't set, and GitHub Actions "
                . "can't be on a bypass list: set up the feed app (.github/rulesets/README.md, steps 1 to 5).",
            true => "This run used the feed app's token, so the app isn't on the bypass list: add it under "
                . "Settings → Rules → Rulesets → the `{$this->branch}` ruleset → Bypass list, and remove any "
                . 'placeholder (.github/rulesets/README.md, step 6).',
            null => "Either the feed app isn't set up (.github/rulesets/README.md, steps 1 to 5) or it isn't on "
                . "the bypass list (step 6). A personal token, even an admin's, is refused too.",
        };
    }
}
