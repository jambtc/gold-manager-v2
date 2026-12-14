<?php

declare(strict_types=1);

namespace app\jobs;

use app\components\YouthAcademyService;
use app\models\AcademyScoutRequest;
use yii\base\BaseObject;
use yii\queue\JobInterface;

final class AcademyScoutJob extends BaseObject implements JobInterface
{
    public int $requestId = 0;

    public function execute($queue): void
    {
        if ($this->requestId <= 0) {
            return;
        }

        $request = AcademyScoutRequest::findOne($this->requestId);
        if (!$request) {
            return;
        }

        // SIP-0235: maturation logic lives in one place, shared with the overdue reconciliation.
        // Idempotent — no-op if the request is not PENDING.
        YouthAcademyService::fulfillScoutRequest($request);
    }
}
