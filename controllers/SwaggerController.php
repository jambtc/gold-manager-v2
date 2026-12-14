<?php

declare(strict_types=1);

namespace app\controllers;

use Yii;
use app\models\User;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\FileHelper;
use yii\helpers\Url;
use yii\web\Controller;
use yii\web\Response;
use yii\web\ForbiddenHttpException;
use yii\web\ServerErrorHttpException;

class SwaggerController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [[
                    'allow' => true,
                    'actions' => ['index', 'openapi', 'generate'],
                    'roles' => ['@'],
                    'matchCallback' => static function (): bool {
                        $user = Yii::$app->user->identity;
                        return $user instanceof User && $user->isAdmin() && $user->status === User::STATUS_ACTIVE;
                    },
                ]],
                'denyCallback' => static function (): void {
                    throw new ForbiddenHttpException(Yii::t('app', 'Administrator access required.'));
                },
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['index' => ['GET'], 'openapi' => ['GET'], 'generate' => ['POST']],
            ],
        ];
    }

    public function beforeAction($action): bool
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        return parent::beforeAction($action);
    }

    public function actionIndex(): string
    {
        $this->layout = 'swagger_layout';

        return $this->render('index', [
            'specUrl' => Url::to(['/swagger/openapi'], true),
        ]);
    }

    public function actionOpenapi(): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        if (class_exists(\OpenApi\Generator::class)) {
            $openapi = \OpenApi\Generator::scan([__DIR__ . '/api/v1']);
            return $this->asJson(json_decode($openapi->toJson(), true));
        }

        return $this->asJson($this->buildFallbackSpec());
    }

    public function actionGenerate(): string
    {
        $this->layout = 'swagger_layout';

        $source = 'fallback-builder';
        $warning = null;
        $spec = $this->buildFallbackSpec();

        if (class_exists(\OpenApi\Generator::class)) {
            $openapi = \OpenApi\Generator::scan([__DIR__ . '/api/v1']);
            $spec = json_decode($openapi->toJson(), true);
            $source = 'swagger-php-scan';
        } else {
            $warning = Yii::t('app', 'OpenAPI scanner unavailable; generated fallback specification.');
        }

        $temporary = false;
        try {
            $targetDir = Yii::getAlias('@runtime/openapi');
            FileHelper::createDirectory($targetDir, 0770);
            $target = $targetDir . '/swagger.json';
            $temporary = tempnam($targetDir, 'swagger-');
            $encoded = json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($temporary === false || file_put_contents($temporary, $encoded, LOCK_EX) !== strlen($encoded) || !rename($temporary, $target)) {
                throw new \RuntimeException('OpenAPI export write failed.');
            }
        } catch (\Throwable $error) {
            Yii::error($error->getMessage(), 'swagger');
            throw new ServerErrorHttpException(Yii::t('app', 'Unable to export the API specification.'));
        } finally {
            if ($temporary !== false && is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $this->render('generate', [
            'ok' => true,
            'source' => $source,
            'file' => basename($target),
            'openapiUrl' => Url::to(['/swagger/openapi'], true),
            'warning' => $warning,
        ]);
    }

    private function buildFallbackSpec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Gold Manager API',
                'version' => '1.0.0',
                'description' => 'API pubbliche versionate per integrazioni web/mobile.',
            ],
            'servers' => [
                ['url' => Yii::$app->request->hostInfo],
            ],
            'paths' => [
                '/api/v1/user/status' => [
                    'get' => [
                        'summary' => 'Stato onboarding utente',
                        'description' => 'Restituisce stato preparazione squadra dell\'utente autenticato.',
                        'operationId' => 'getUserStatusV1',
                        'tags' => ['User'],
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            '$ref' => '#/components/schemas/UserStatusResponse',
                                        ],
                                    ],
                                ],
                            ],
                            '401' => [
                                'description' => 'Utente non autenticato',
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'UserStatusResponse' => [
                        'type' => 'object',
                        'required' => ['ready', 'status'],
                        'properties' => [
                            'ready' => ['type' => 'boolean'],
                            'status' => [
                                'type' => 'string',
                                'enum' => ['pending', 'active', 'error'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
