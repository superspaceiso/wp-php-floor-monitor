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
    /** @var list<string> */
    public array $enabledWorkflows = [];
    public bool $refuseBranchPush = false;
    public bool $refuseWorkflowEnable = false;
    /** @var list<array{id: int, name: string, created_at: string, expired: bool, zip: string}> */
    public array $artifacts = [];
    public bool $refuseArtifacts = false;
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

    /** What actions/upload-artifact does with a directory at the end of a run. */
    public function uploadArtifact(string $name, string $dir, string $createdAt): void
    {
        $files = [];
        foreach (glob($dir . '/*') ?: [] as $file) {
            $files[basename($file)] = (string) file_get_contents($file);
        }
        $this->artifacts[] = ['id' => 100 + count($this->artifacts), 'name' => $name, 'created_at' => $createdAt, 'expired' => false, 'zip' => ZipWriter::build($files, descriptor: true)];
    }

    protected function callRaw(string $path): string
    {
        $this->calls[] = "GET {$path}";
        if ($this->refuseArtifacts) {
            throw new GitHubException('HTTP 403: Resource not accessible by integration', 403);
        }
        foreach ($this->artifacts as $a) {
            if ($path === "repos/acme/plugin/actions/artifacts/{$a['id']}/zip") {
                return $a['zip'];
            }
        }
        throw new GitHubException('HTTP 404', 404);
    }

    protected function call(string $method, string $path, ?array $payload): array
    {
        $this->calls[] = "{$method} {$path}";
        $payload ??= [];
        $repo = 'repos/acme/plugin/';
        if ($path === 'graphql') {
            return ['data' => []];
        }
        $p = substr($path, strlen($repo));
        [$route, $query] = array_pad(explode('?', $p, 2), 2, '');
        parse_str($query, $q);

        if ($method === 'GET' && $route === 'issues') {
            $label = $q['labels'] ?? '';
            return array_values(array_filter($this->issues, fn(array $i): bool => $i['state'] === 'open' && in_array($label, $i['labels'], true)));
        }
        if ($method === 'POST' && $route === 'issues') {
            $n = $this->nextIssue++;
            $this->issues[$n] = ['number' => $n, 'node_id' => "I_{$n}", 'title' => $payload['title'], 'body' => $payload['body'],
                'labels' => $payload['labels'] ?? [], 'assignees' => $payload['assignees'] ?? [], 'state' => 'open', 'state_reason' => null, 'closed_at' => null];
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
            return [['title' => 'Next major', 'number' => 3]];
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
                throw new GitHubException('HTTP 403: Repository rule violations found', 403);
            }
            $branch = $method === 'POST' ? substr($payload['ref'], strlen('refs/heads/')) : rawurldecode(substr($route, strlen('git/refs/heads/')));
            $tree = substr($payload['sha'], 2);
            $this->branches[$branch] = array_replace($this->branches[$branch] ?? [], $this->objects[$tree]);
            return [];
        }
        if ($method === 'GET' && $route === 'actions/artifacts') {
            if ($this->refuseArtifacts) {
                throw new GitHubException('HTTP 403: Resource not accessible by integration', 403);
            }
            $list = array_values(array_filter($this->artifacts, fn(array $a): bool => $a['name'] === ($q['name'] ?? null)));
            return ['total_count' => count($list), 'artifacts' => array_map(
                fn(array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'created_at' => $a['created_at'], 'expired' => $a['expired'], 'workflow_run' => ['id' => 9000 + $a['id']]],
                array_reverse($list),
            )];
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
