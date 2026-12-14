<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\SwaggerController;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\helpers\FileHelper;
use yii\web\HttpException;

final class SwaggerAccessTest extends Unit
{
    private string $_runtime;
    private string $_temporary;
    private mixed $_identity;
    private mixed $_method;
    private bool $_csrf;

    protected function _before(): void
    {
        $this->_runtime = Yii::getAlias('@runtime');
        $this->_temporary = sys_get_temp_dir() . '/gm-swagger-' . bin2hex(random_bytes(8));
        FileHelper::createDirectory($this->_temporary, 0700);
        Yii::setAlias('@runtime', $this->_temporary);
        $this->_identity = Yii::$app->user->identity;
        $this->_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->_csrf = Yii::$app->request->enableCsrfValidation;
        Yii::$app->request->enableCsrfValidation = true;
        Yii::$app->request->setBodyParams([]);
        Yii::$app->response->clear();
    }

    protected function _after(): void
    {
        Yii::setAlias('@runtime', $this->_runtime);
        FileHelper::removeDirectory($this->_temporary);
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->request->enableCsrfValidation = $this->_csrf;
        Yii::$app->request->setBodyParams([]);
        if ($this->_method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->_method;
        }
        Yii::$app->response->clear();
    }

    /** @dataProvider deniedProvider */
    public function testDeniedRequests(?string $role, string $status, string $action, string $method, int $expected): void
    {
        Yii::$app->user->setIdentity($role === null ? null : new User(['id' => 999889, 'role' => $role, 'status' => $status]));
        $_SERVER['REQUEST_METHOD'] = $method;
        try {
            (new SwaggerController('swagger', Yii::$app))->runAction($action);
            $this->fail('Request must be rejected.');
        } catch (HttpException $error) {
            $this->assertSame($expected, $error->statusCode);
        }
        $this->assertFileDoesNotExist($this->_temporary . '/openapi/swagger.json');
        $this->assertSame('no-store', Yii::$app->response->headers->get('Cache-Control'));
    }

    public static function deniedProvider(): array
    {
        $cases = [];
        foreach (['index', 'openapi', 'generate'] as $action) {
            foreach ([[null, 'active'], ['manager', 'active'], ['admin', 'banned'], ['admin', 'pending']] as [$role, $status]) {
                $cases[] = [$role, $status, $action, 'GET', 403];
            }
        }
        $cases[] = ['admin', 'active', 'generate', 'GET', 405];
        $cases[] = ['admin', 'active', 'generate', 'POST', 400];
        return $cases;
    }

    public function testAdminCanReadAndExportWithCsrf(): void
    {
        Yii::$app->user->setIdentity(new User(['id' => 999889, 'role' => 'admin', 'status' => 'active']));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $controller = new SwaggerController('swagger', Yii::$app);
        $html = $controller->runAction('index');
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('name="' . Yii::$app->request->csrfParam . '"', $html);
        $response = $controller->runAction('openapi');
        $this->assertArrayHasKey('openapi', $response->data);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Yii::$app->request->setBodyParams([Yii::$app->request->csrfParam => Yii::$app->request->getCsrfToken()]);
        $html = $controller->runAction('generate');
        $spec = json_decode(file_get_contents($this->_temporary . '/openapi/swagger.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('openapi', $spec);
        $this->assertStringNotContainsString($this->_temporary, $html);
        $this->assertSame([], glob($this->_temporary . '/openapi/swagger-*'));
    }
}
