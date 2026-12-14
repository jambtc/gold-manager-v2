<?php

declare(strict_types=1);

namespace app\jobs;

use app\components\NotificationService;
use app\components\OpponentAnalysisService;
use app\models\Fixture;
use app\models\FixtureOpponentAnalysis;
use app\models\Team;
use app\models\User;
use Yii;
use yii\base\BaseObject;
use app\components\LlmConfig;
use yii\queue\RetryableJobInterface;

final class OpponentAnalysisJob extends BaseObject implements RetryableJobInterface
{
    public int $analysisId = 0;

    /**
     * How long a worker may hold this job before the queue assumes it died.
     *
     * The default is 300s — the same 300s the LLM call itself can take, so a slow analysis
     * was being handed to a SECOND worker while the first was still talking to Ollama:
     * two runs, double load, and the loser overwriting the winner. The reservation must
     * outlive the call it is waiting for, with room for the build and the notification.
     */
    public function getTtr(): int
    {
        return (int) ceil(LlmConfig::analysisTimeoutMs() / 1000) + 300;
    }

    /**
     * A failed analysis is not an exception: the job records `failed` and tells the manager,
     * who can ask again. Retries here would only mean a second Ollama call for a model that
     * has already had its say. An actual crash (worker killed, DB gone) gets one more go.
     */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < 2;
    }

    public function execute($queue): void
    {
        if ($this->analysisId <= 0) {
            return;
        }

        try {
            Yii::$app->db->createCommand('SELECT 1')->execute();
        } catch (\Exception $e) {
            Yii::$app->db->close();
            Yii::$app->db->open();
        }

        $analysis = FixtureOpponentAnalysis::findOne($this->analysisId);
        if (!$analysis) {
            return;
        }

        $fixture = Fixture::findOne((int) $analysis->fixture_id);
        if (!$fixture) {
            return;
        }

        $analystTeam = Team::findOne(['user_id' => (int) $analysis->user_id]);

        // Apply the user's language preference so buildPrompt() uses the correct language.
        $user = User::findOne((int) $analysis->user_id);
        if ($user && !empty($user->language)) {
            Yii::$app->language = (string) $user->language;
        }

        $analysis->ai_status = FixtureOpponentAnalysis::STATUS_PENDING;
        $analysis->ai_requested_at = time();
        $analysis->save(false, ['ai_status', 'ai_requested_at', 'updated_at']);

        $payload = OpponentAnalysisService::build(
            $fixture,
            (string) $analysis->side,
            true,
            $analystTeam,
            $this->analysisLanguage((int) $analysis->user_id)
        );
        $llm = (array) ($payload['llm'] ?? []);
        $status = (string) ($llm['status'] ?? 'failed');
        $summary = trim((string) ($llm['summary'] ?? ''));
        $analysis->ai_status = $status === 'ok' ? FixtureOpponentAnalysis::STATUS_READY : FixtureOpponentAnalysis::STATUS_FAILED;
        $analysis->ai_completed_at = time();
        $analysis->ai_model = (string) ($llm['model'] ?? '');
        // SIP-0216: the formation suggestions are part of the AI deliverable, so they
        // must survive the redirect together with the narrative.
        $aiPayload = $llm;
        $aiPayload['best_lineup'] = (array) ($payload['best_lineup'] ?? []);
        $analysis->ai_payload = json_encode($aiPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $analysis->ai_error = $status === 'ok' ? null : Yii::t('app', 'Match Analyst not available right now.');
        $analysis->save(false, ['ai_status', 'ai_completed_at', 'ai_model', 'ai_payload', 'ai_error', 'updated_at']);

        $userId = (int) $analysis->user_id;
        if ($userId > 0) {
            $title = $status === 'ok'
                ? Yii::t('app', 'Opponent analysis ready')
                : Yii::t('app', 'Opponent analysis failed');
            $body = $summary !== '' ? $summary : Yii::t('app', 'Open the analysis page for details.');
            $link = '/fixture/opponent-analysis?id=' . (int) $analysis->fixture_id . '&side=' . urlencode((string) $analysis->side);
            NotificationService::notify(
                $userId,
                \app\models\NewsItem::CAT_MATCH,
                '🕵️',
                $title,
                $body,
                $link,
                1,
                $title . "\n" . $body
            );
        }
    }

    private function analysisLanguage(int $userId): string
    {
        $user = $userId > 0 ? User::findOne($userId) : null;
        $lang = $user ? (string) ($user->language ?? '') : '';

        if ($lang === '') {
            $lang = (string) (Yii::$app->language ?? 'it-IT');
        }

        return $lang;
    }
}
