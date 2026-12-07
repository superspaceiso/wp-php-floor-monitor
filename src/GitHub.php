<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Thin client for the GitHub REST API (and the one GraphQL mutation it needs).
 *
 * Requests go straight to the API with curl and a JSON body, so nothing rendered
 * ever reaches a command line, and errors carry the real HTTP status and GitHub's
 * own message.
 *
 * In dry-run mode reads are performed and writes are printed instead.
 */
class GitHub
{
    /** @var list<string> */
    public array $log = [];

    public function __construct(
        private readonly string $repo,
        private readonly bool $dryRun = false,
        private readonly string $token = '',
        private readonly string $apiUrl = 'https://api.github.com',
    ) {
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

    public function defaultBranch(): string
    {
        return (string) ($this->read('GET', "repos/{$this->repo}")['default_branch'] ?? '');
    }

    // ---- Issues -------------------------------------------------------------

    /**
     * The open tracking issue: one with the label that a bot opened (as the
     * monitor does) or whose body holds the monitor's state block. A label alone
     * isn't enough, so labelling someone's issue by mistake can't get its
     * description overwritten.
     *
     * @return array{number: int, body: string, node_id: string, title: string}|null
     */
    public function findTrackingIssue(string $label): ?array
    {
        $issues = $this->read('GET', "repos/{$this->repo}/issues?state=open&per_page=100&labels=" . rawurlencode($label));
        foreach ($issues as $issue) {
            $body = (string) ($issue['body'] ?? '');
            $byBot = ($issue['user']['type'] ?? null) === 'Bot';
            if (!isset($issue['pull_request']) && ($byBot || RunState::isIn($body))) {
                return [
                    'number' => (int) $issue['number'],
                    'body' => $body,
                    'node_id' => (string) $issue['node_id'],
                    'title' => (string) $issue['title'],
                ];
            }
        }
        return null;
    }

    /**
     * An issue, open or closed, whose body contains $marker. Looks through the
     * issues with $label when given, otherwise the 300 most recent issues.
     */
    public function findIssueWithMarker(string $marker, ?string $label): ?int
    {
        $query = 'state=all&per_page=100&sort=created&direction=desc' . ($label !== null ? '&labels=' . rawurlencode($label) : '');
        for ($page = 1; $page <= 3; $page++) {
            $issues = $this->read('GET', "repos/{$this->repo}/issues?{$query}&page={$page}");
            foreach ($issues as $issue) {
                if (!isset($issue['pull_request']) && str_contains((string) ($issue['body'] ?? ''), $marker)) {
                    return (int) $issue['number'];
                }
            }
            if (count($issues) < 100) {
                break;
            }
        }
        return null;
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
        $number = (int) ($res['number'] ?? 0);
        if ($number <= 0 && !$this->dryRun) {
            throw new GitHubException("POST repos/{$this->repo}/issues: the response has no issue number");
        }
        return ['number' => $number, 'node_id' => (string) ($res['node_id'] ?? '')];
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
     *
     * @param array<string, string> $files path => content
     * @throws GitHubException when the push is refused, e.g. by a repository rule
     */
    public function commitFiles(string $branch, array $files, string $message): void
    {
        if ($this->dryRun) {
            $this->log[] = '[dry-run] Commit ' . implode(', ', array_keys($files)) . " to {$branch}";
            return;
        }
        $ref = implode('/', array_map(rawurlencode(...), explode('/', $branch)));
        $parent = null;
        $baseTree = null;
        try {
            $head = $this->read('GET', "repos/{$this->repo}/git/ref/heads/{$ref}");
            $parent = (string) $head['object']['sha'];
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
            $this->call('PATCH', "repos/{$this->repo}/git/refs/heads/{$ref}", ['sha' => $newCommit['sha'], 'force' => false]);
        }
    }

    // ---- Actions --------------------------------------------------------------

    /** Re-enable a workflow; this resets GitHub's 60-day inactivity counter. */
    public function enableWorkflow(string $file): void
    {
        $this->write('PUT', "repos/{$this->repo}/actions/workflows/" . rawurlencode($file) . '/enable', null, "Enable workflow {$file}");
    }

    // ---- Plumbing -------------------------------------------------------------

    /** @return array<mixed> */
    protected function read(string $method, string $path): array
    {
        return $this->call($method, $path, null);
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
        $ch = curl_init(rtrim($this->apiUrl, '/') . '/' . $path);
        if ($ch === false) {
            throw new GitHubException("{$method} {$path}: could not start the request");
        }
        $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: wp-php-floor-monitor'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method !== '' ? $method : 'GET',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        } elseif ($method !== 'GET') {
            $options[CURLOPT_POSTFIELDS] = '';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if (!is_string($body)) {
            throw new GitHubException("{$method} {$path}: " . ($error !== '' ? $error : 'request failed'));
        }
        $data = trim($body) === '' ? [] : json_decode($body, true);
        if ($status >= 400 || $status === 0) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'request failed';
            throw new GitHubException("{$method} {$path}: HTTP {$status}: {$message}", $status);
        }
        if (is_array($data) && $path === 'graphql' && !empty($data['errors'])) {
            $message = (string) ($data['errors'][0]['message'] ?? 'GraphQL error');
            throw new GitHubException("GraphQL: {$message}");
        }
        return is_array($data) ? $data : [];
    }
}
