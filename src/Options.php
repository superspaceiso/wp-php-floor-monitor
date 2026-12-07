<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * How a run is set up, beyond the project config: things that come from the
 * workflow and the runner rather than the repository.
 */
final class Options
{
    /**
     * @param bool $keepalive re-enable the workflow so GitHub doesn't disable it after 60 days
     * @param ?string $workflowRef GITHUB_WORKFLOW_REF, used to find the workflow file
     * @param string $artifactDir where debug files (e.g. a raw stats response) are written
     * @param string $serverUrl GITHUB_SERVER_URL, for links to the tracking issue
     */
    public function __construct(
        public readonly string $artifactDir,
        public readonly bool $keepalive = true,
        public readonly ?string $workflowRef = null,
        public readonly string $serverUrl = 'https://github.com',
    ) {}
}
