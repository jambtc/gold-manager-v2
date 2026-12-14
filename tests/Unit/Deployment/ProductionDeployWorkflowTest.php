<?php

declare(strict_types=1);

namespace app\tests\Unit\Deployment;

final class ProductionDeployWorkflowTest extends \Codeception\Test\Unit
{
    public function testContainerCommandsCannotConsumeRemoteDeployScript(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/deploy-production.yml');
        preg_match_all('/^\s*docker compose exec -T .+$/m', $workflow, $matches);

        verify($matches[0])->notEmpty();
        foreach ($matches[0] as $command) {
            verify($command)->stringContainsString('< /dev/null');
        }
        verify($workflow)->stringContainsString('echo "Deploy completed"');
    }
}
