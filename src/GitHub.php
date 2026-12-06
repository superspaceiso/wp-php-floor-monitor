<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Thin wrapper over the gh CLI.
 *
 * Every call goes through `gh api` with an argument array (no shell), and every
 * request body is written to a temporary file and passed with --input, so
 * nothing rendered ever lands on a command line. gh reads the token from GH_TOKEN.
 *
 * In dry-run mode reads are performed and writes are printed instead.
 */
class GitHub
{
    /** @var list<string> */
    public array $log = [];

    public function __construct(private readonly string $repo, private readonly bool $dryRun = false)
    {
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new \InvalidArgumentException('GITHUB_REPOSITORY is not owner/name');
        }
    }

    public function repo(): string
    {
        return $this->repo;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    // ---- Issues -------------------------------------------------------------

    /** @return array{number: int, body: string, node_id: string, title: string}|null */
    public function findOpenIssueByLabel(string $label): ?array
    {
        $issues = $this->read('GET', "repos/{$this->repo}/issues?state=open&per_page=100&labels=" . rawurlencode($label));
        foreach ($issues as $issue) {
            if (!isset($issue['pull_request'])) {
                return [
                    'number' => (int) $issue['number'],
                    'body' => (string) ($issue['body'] ?? ''),
                    'node_id' => (string) $issue['node_id'],
                    'title' => (string) $issue['title'],
                ];
            }
        }
        return null;
    }

    /** @return array{state: string, state_reason: ?string, closed_at: ?string} */
    public function issueStatus(int $number): array
    {
        $issue = $this->read('GET', "repos/{$this->repo}/issues/{$number}");
        return [
            'state' => (string) $issue['state'],
            'state_reason' => $issue['state_reason'] ?? null,
            'closed_at' => $issue['closed_at'] ?? null,
        ];
    }

    /**
     * @param list<string> $labels
     * @param list<string> $assignees
     * @return array{number: int, node_id: string}
     */
    public function createIssue(string $title, string $body, array $labels = [], array $assignees = [], ?int $milestone = null): array
    {
        $payload = ['title' => $title, 'body' => $body, 'labels' => $labels];
        if ($assignees !== []) {
            $payload['assignees'] = $assignees;
        }
        if ($milestone !== null) {
            $payload['milestone'] = $milestone;
        }
        $res = $this->write('POST', "repos/{$this->repo}/issues", $payload, "Open issue \"{$title}\"");
        return ['number' => (int) ($res['number'] ?? 0), 'node_id' => (string) ($res['node_id'] ?? '')];
    }

    /** Update title and body in one call, so nothing is half-written. */
    public function updateIssue(int $number, string $title, string $body): void
    {
        $this->write('PATCH', "repos/{$this->repo}/issues/{$number}", ['title' => $title, 'body' => $body], "Update issue #{$number}");
    }

    public function comment(int $number, string $body): void
    {
        $this->write('POST', "repos/{$this->repo}/issues/{$number}/comments", ['body' => $body], "Comment on #{$number}");
    }

    public function ensureLabel(string $name): void
    {
        try {
            $this->read('GET', "repos/{$this->repo}/labels/" . rawurlencode($name));
        } catch (GitHubException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
            $this->write('POST', "repos/{$this->repo}/labels", ['name' => $name, 'color' => 'c5def5'], "Create label \"{$name}\"");
        }
    }

    public function milestoneNumber(string $title): ?int
    {
        foreach ($this->read('GET', "repos/{$this->repo}/milestones?state=open&per_page=100") as $m) {
            if (($m['title'] ?? null) === $title) {
                return (int) $m['number'];
            }
        }
        return null;
    }

    public function pinIssue(string $nodeId): void
    {
        $this->write('POST', 'graphql', [
            'query' => 'mutation($id: ID!) { pinIssue(input: {issueId: $id}) { issue { number } } }',
            'variables' => ['id' => $nodeId],
        ], 'Pin the tracking issue');
    }

    // ---- Data branch --------------------------------------------------------

    /** Read a file from a branch; null if the branch or file doesn't exist. */
    public function getFile(string $branch, string $path): ?string
    {
        try {
            $res = $this->read('GET', "repos/{$this->repo}/contents/{$path}?ref=" . rawurlencode($branch));
        } catch (GitHubException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
        if (($res['encoding'] ?? '') === 'base64' && isset($res['content'])) {
            return (string) base64_decode((string) $res['content'], true);
        }
        // Files over 1 MB come back without content; fall back to the blob.
        if (isset($res['sha'])) {
            $blob = $this->read('GET', "repos/{$this->repo}/git/blobs/{$res['sha']}");
            return (string) base64_decode((string) ($blob['content'] ?? ''), true);
        }
        return null;
    }

    /**
     * Commit files to a branch in one commit, creating it as an orphan branch if needed.
     * Never touches any other branch.
     *
     * @param array<string, string> $files path => content
     * @throws GitHubException with status 403/422 when repository rules refuse the push
     */
    public function commitFiles(string $branch, array $files, string $message): void
    {
        if ($this->dryRun) {
            $this->log[] = '[dry-run] Commit ' . implode(', ', array_keys($files)) . " to {$branch}";
            return;
        }
        $parent = null;
        $baseTree = null;
        try {
            $ref = $this->read('GET', "repos/{$this->repo}/git/ref/heads/" . rawurlencode($branch));
            $parent = (string) $ref['object']['sha'];
            $commit = $this->read('GET', "repos/{$this->repo}/git/commits/{$parent}");
            $baseTree = (string) $commit['tree']['sha'];
        } catch (GitHubException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }

        $tree = [];
        foreach ($files as $path => $content) {
            $tree[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $content];
        }
        $treePayload = ['tree' => $tree];
        if ($baseTree !== null) {
            $treePayload['base_tree'] = $baseTree;
        }
        $newTree = $this->call('POST', "repos/{$this->repo}/git/trees", $treePayload);
        $newCommit = $this->call('POST', "repos/{$this->repo}/git/commits", [
            'message' => $message,
            'tree' => $newTree['sha'],
            'parents' => $parent === null ? [] : [$parent],
        ]);
        if ($parent === null) {
            $this->call('POST', "repos/{$this->repo}/git/refs", ['ref' => "refs/heads/{$branch}", 'sha' => $newCommit['sha']]);
        } else {
            $this->call('PATCH', "repos/{$this->repo}/git/refs/heads/" . rawurlencode($branch), ['sha' => $newCommit['sha'], 'force' => false]);
        }
    }

    // ---- Actions --------------------------------------------------------------

    /** Re-enable a workflow; this resets GitHub's 60-day inactivity counter. */
    public function enableWorkflow(string $file): void
    {
        $this->write('PUT', "repos/{$this->repo}/actions/workflows/" . rawurlencode($file) . '/enable', null, "Enable workflow {$file}");
    }

    /**
     * The newest unexpired workflow artifact with this name in the repository, if any.
     *
     * @return array{id: int, created_at: string, run_id: ?int}|null
     */
    public function latestArtifact(string $name): ?array
    {
        $res = $this->read('GET', "repos/{$this->repo}/actions/artifacts?per_page=20&name=" . rawurlencode($name));
        $best = null;
        foreach ($res['artifacts'] ?? [] as $a) {
            if (!is_array($a) || ($a['name'] ?? null) !== $name || ($a['expired'] ?? false) || !is_int($a['id'] ?? null)) {
                continue;
            }
            $created = (string) ($a['created_at'] ?? '');
            if ($best === null || strcmp($created, $best['created_at']) > 0) {
                $runId = $a['workflow_run']['id'] ?? null;
                $best = ['id' => $a['id'], 'created_at' => $created, 'run_id' => is_int($runId) ? $runId : null];
            }
        }
        return $best;
    }

    /** An artifact's zip archive, as raw bytes. */
    public function downloadArtifact(int $id): string
    {
        return $this->callRaw("repos/{$this->repo}/actions/artifacts/{$id}/zip");
    }

    // ---- Plumbing -------------------------------------------------------------

    /** @return array<mixed> */
    protected function read(string $method, string $path): array
    {
        return $this->call($method, $path, null);
    }

    /** GET a response body as-is (gh follows the redirect to the download). */
    protected function callRaw(string $path): string
    {
        [$code, $stdout, $stderr] = self::run(['gh', 'api', '--method', 'GET', $path]);
        if ($code !== 0) {
            $status = preg_match('/HTTP (\d{3})/', $stderr, $m) ? (int) $m[1] : 0;
            $msg = trim(strtok($stderr, "\n") ?: 'gh api failed');
            throw new GitHubException("GET {$path}: {$msg}", $status);
        }
        return $stdout;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<mixed>
     */
    protected function write(string $method, string $path, ?array $payload, string $description): array
    {
        if ($this->dryRun) {
            $this->log[] = "[dry-run] {$description}";
            return [];
        }
        return $this->call($method, $path, $payload);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<mixed>
     */
    protected function call(string $method, string $path, ?array $payload): array
    {
        $args = ['gh', 'api', '--method', $method, '-H', 'Accept: application/vnd.github+json', $path];
        $input = null;
        if ($payload !== null) {
            $input = tempnam(sys_get_temp_dir(), 'wpfm-');
            if ($input === false) {
                throw new GitHubException('Could not create a temporary file for the request body');
            }
            file_put_contents($input, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $args[] = '--input';
            $args[] = $input;
        }
        try {
            [$code, $stdout, $stderr] = self::run($args);
        } finally {
            if ($input !== null) {
                @unlink($input);
            }
        }
        if ($code !== 0) {
            $status = preg_match('/HTTP (\d{3})/', $stderr . $stdout, $m) ? (int) $m[1] : 0;
            $msg = trim(strtok($stderr, "\n") ?: 'gh api failed');
            throw new GitHubException("{$method} {$path}: {$msg}", $status);
        }
        if (trim($stdout) === '') {
            return [];
        }
        $data = json_decode($stdout, true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string}
     */
    protected static function run(array $args): array
    {
        $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new GitHubException('Could not start gh');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $stdout, $stderr];
    }
}
