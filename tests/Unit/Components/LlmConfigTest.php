<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LlmConfig;

/**
 * SIP-0301: analysis calls can be served by a different Ollama than live commentary.
 */
final class LlmConfigTest extends \Codeception\Test\Unit
{
    private const KEYS = ['GM_LLM_ENDPOINT', 'GM_LLM_ANALYSIS_ENDPOINT', 'GM_LLM_ANALYSIS_MODEL'];

    /** @var array<string, string|false> */
    private array $_previous = [];

    protected function _before(): void
    {
        foreach (self::KEYS as $key) {
            $this->_previous[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function _after(): void
    {
        foreach ($this->_previous as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    public function testAnalysisSharesTheCommentaryEndpointByDefault(): void
    {
        $this->assertSame('http://ollama:11434/api/generate', LlmConfig::analysisEndpoint());

        putenv('GM_LLM_ENDPOINT=http://llm.test:1111/api/generate');
        $this->assertSame('http://llm.test:1111/api/generate', LlmConfig::analysisEndpoint());

        // Compose passes an empty string when the variable is not set in .env.
        putenv('GM_LLM_ANALYSIS_ENDPOINT=  ');
        $this->assertSame('http://llm.test:1111/api/generate', LlmConfig::analysisEndpoint());
    }

    public function testAnalysisEndpointDoesNotMoveCommentary(): void
    {
        putenv('GM_LLM_ENDPOINT=http://llm.test:1111/api/generate');
        putenv('GM_LLM_ANALYSIS_ENDPOINT=http://llm.test:2222/api/generate');

        $this->assertSame('http://llm.test:2222/api/generate', LlmConfig::analysisEndpoint());
        $this->assertSame('http://llm.test:1111/api/generate', LlmConfig::endpoint());
    }

    public function testAnalysisRequestDisablesHiddenReasoning(): void
    {
        putenv('GM_LLM_ANALYSIS_MODEL=test-model');

        $this->assertSame([
            'model' => 'test-model',
            'prompt' => 'Facts',
            'stream' => false,
            'format' => 'json',
            'think' => false,
            'options' => ['num_predict' => 800],
        ], LlmConfig::analysisRequest('Facts', ['num_predict' => 800]));
    }

    public function testStackRunsWithoutTheLocalOllama(): void
    {
        $compose = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 3) . '/docker-compose.yml');
        $services = $compose['services'];

        $this->assertSame(['local-ai'], $services['ollama']['profiles']);
        foreach ($services as $name => $service) {
            $this->assertNotContains('ollama', $service['depends_on'] ?? [], "{$name} must not require Ollama");
        }
        foreach (['php', 'worker-queue', 'worker-queue-2'] as $name) {
            $environment = implode("\n", $services[$name]['environment']);
            $this->assertStringContainsString('GM_LLM_ANALYSIS_ENDPOINT=', $environment);
            $this->assertStringContainsString('GM_SCOUTING_AI_ENDPOINT=', $environment);
        }
    }
}
