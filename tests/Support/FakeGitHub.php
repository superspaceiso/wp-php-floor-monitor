<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Support;

use WpPhpFloorMonitor\GitHub;
use WpPhpFloorMonitor\GitHubException;

/**
 * An in-memory GitHub REST API behind the real GitHub wrapper, so tests run the
 * wrapper's own request building without the gh CLI or the network.
 */
final class FakeGitHub extends GitHub
{
    /** @var array<int, array<string, mixed>> */
    public array $issues = [];
    /** @var array<int, list<string>> */
    public array $comments = [];
    /** @var array<string, bool> */
    public array $labels = [];
    /** @var array<string, array<string, string>> branch => path => content */
    public array $branches = [];
    /** @var list<array{title: string, number: int}> open milestones */
    public array $milestones = [['title' => 'Next major', 'number' => 3]];
    /** @var list<string> */
    public array $enabledWorkflows = [];
    public bool $refuseBranchPush = false;
    public bool $refuseWorkflowEnable = false;
    /** Throw on the first call matching this regex (against "METHOD path"), to test a run that fails partway. */
    public ?string $failOn = null;
    public string $defaultBranch = 'main';
    /** @var list<string> */
    public array $calls = [];

    private int $nextIssue = 1;
    /** @var array<string, array<string, string>> */
    private array $objects = [];

    public function __construct(bool $dryRun = false)
    {
        parent::__construct('acme/plugin', $dryRun);
    }


    public function closeIssue(int $number, string $reason, string $closedAt): void
    {
        $this->issues[$number]['state'] = 'closed';
        $this->issues[$number]['state_reason'] = $reason;
        $this->issues[$number]['closed_at'] = $closedAt;
    }

    protected function call(string $method, string $path, ?array $payload): array
    {
        $this->calls[] = "{$method} {$path}";
        if ($this->failOn !== null && preg_match($this->failOn, "{$method} {$path}")) {
            $this->failOn = null;
            throw new GitHubException('HTTP 502: injected failure', 502);
        }
        $payload ??= [];
        $repo = 'repos/acme/plugin/';
        if ($path === 'graphql') {
            return ['data' => []];
        }
        $p = substr($path, strlen($repo));
        [$route, $query] = array_pad(explode('?', $p, 2), 2, '');
        parse_str($query, $q);

        if ($p === '' && $method === 'GET') {
            return ['full_name' => 'acme/plugin', 'default_branch' => $this->defaultBranch];
        }
        if ($method === 'GET' && $route === 'issues') {
            $label = $q['labels'] ?? null;
            $state = $q['state'] ?? 'open';
            $list = array_filter($this->issues, fn(array $i): bool => ($state === 'all' || $i['state'] === $state) && ($label === null || in_array($label, $i['labels'], true)));
            krsort($list);
            return array_slice(array_values($list), ((int) ($q['page'] ?? 1) - 1) * 100, 100);
        }
        if ($method === 'POST' && $route === 'issues') {
            $n = $this->nextIssue++;
            $this->issues[$n] = ['number' => $n, 'node_id' => "I_{$n}", 'title' => $payload['title'], 'body' => $payload['body'],
                'labels' => $payload['labels'] ?? [], 'assignees' => $payload['assignees'] ?? [], 'state' => 'open', 'state_reason' => null, 'closed_at' => null,
                'user' => ['login' => 'github-actions[bot]', 'type' => 'Bot']];
            return $this->issues[$n];
        }
        if (preg_match('#^issues/(\d+)$#', $route, $m)) {
            $n = (int) $m[1];
            if (!isset($this->issues[$n])) {
                throw new GitHubException('HTTP 404', 404);
            }
            if ($method === 'PATCH') {
                $this->issues[$n] = array_replace($this->issues[$n], $payload);
            }
            return $this->issues[$n];
        }
        if ($method === 'POST' && preg_match('#^issues/(\d+)/comments$#', $route, $m)) {
            $this->comments[(int) $m[1]][] = $payload['body'];
            return [];
        }
        if (preg_match('#^labels(?:/(.+))?$#', $route, $m)) {
            if ($method === 'GET') {
                if (!isset($this->labels[rawurldecode($m[1] ?? '')])) {
                    throw new GitHubException('HTTP 404', 404);
                }
                return ['name' => $m[1] ?? ''];
            }
            $this->labels[$payload['name']] = true;
            return [];
        }
        if ($route === 'milestones') {
            return array_slice($this->milestones, ((int) ($q['page'] ?? 1) - 1) * 100, 100);
        }
        if ($method === 'GET' && preg_match('#^contents/(.+)$#', $route, $m)) {
            $ref = is_string($q['ref'] ?? null) ? $q['ref'] : '';
            $content = $this->branches[$ref][$m[1]] ?? null;
            if ($content === null) {
                throw new GitHubException('HTTP 404', 404);
            }
            return ['encoding' => 'base64', 'content' => base64_encode($content)];
        }
        if ($method === 'GET' && preg_match('#^git/ref/heads/(.+)$#', $route, $m)) {
            $branch = rawurldecode($m[1]);
            if (!isset($this->branches[$branch])) {
                throw new GitHubException('HTTP 404', 404);
            }
            return ['object' => ['sha' => "commit-{$branch}"]];
        }
        if ($method === 'GET' && preg_match('#^git/commits/commit-(.+)$#', $route, $m)) {
            return ['tree' => ['sha' => "tree-{$m[1]}"]];
        }
        if ($method === 'POST' && $route === 'git/trees') {
            $sha = 'tree-new-' . count($this->objects);
            $files = [];
            foreach ($payload['tree'] as $entry) {
                $files[$entry['path']] = $entry['content'];
            }
            $this->objects[$sha] = $files;
            return ['sha' => $sha];
        }
        if ($method === 'POST' && $route === 'git/commits') {
            return ['sha' => 'c:' . $payload['tree']];
        }
        if (($method === 'POST' && $route === 'git/refs') || ($method === 'PATCH' && str_starts_with($route, 'git/refs/heads/'))) {
            if ($this->refuseBranchPush) {
                throw new GitHubException("{$method} {$path}: HTTP 422: Repository rule violations found Cannot update this protected ref.", 422);
            }
            $branch = $method === 'POST' ? substr($payload['ref'], strlen('refs/heads/')) : rawurldecode(substr($route, strlen('git/refs/heads/')));
            $tree = substr($payload['sha'], 2);
            $this->branches[$branch] = array_replace($this->branches[$branch] ?? [], $this->objects[$tree]);
            return [];
        }
        if ($method === 'PUT' && preg_match('#^actions/workflows/(.+)/enable$#', $route, $m)) {
            if ($this->refuseWorkflowEnable) {
                throw new GitHubException('HTTP 403: Resource not accessible by integration', 403);
            }
            $this->enabledWorkflows[] = rawurldecode($m[1]);
            return [];
        }
        throw new \LogicException("FakeGitHub: unhandled {$method} {$path}");
    }
}
