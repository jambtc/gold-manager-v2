<?php

declare(strict_types=1);

use app\models\User;

if (
    PHP_SAPI !== 'cli'
    || getenv('GM_E2E_ALLOW_TEMP_ACCOUNT') !== '1'
    || !in_array(parse_url((string) getenv('GM_E2E_URL'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)
) {
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
$config = require dirname(__DIR__, 2) . '/config/console.php';
$config['bootstrap'] = [];
new yii\console\Application($config);

$input = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$username = $input['username'] ?? '';
if (!is_string($username) || !preg_match('/^e2e-account-[a-f0-9]{24}$/D', $username)) {
    throw new RuntimeException('Temporary account marker required.');
}
$action = $argv[1] ?? '';
$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    if ($action === 'create') {
        $password = $input['password'] ?? '';
        if (!is_string($password) || strlen($password) < 24 || User::findOne(['username' => $username]) !== null) {
            throw new RuntimeException('New temporary account credentials required.');
        }
        $db->createCommand()->insert('{{%user}}', [
            'username' => $username, 'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'password_hash' => Yii::$app->security->generatePasswordHash($password),
            'auth_key' => Yii::$app->security->generateRandomString(),
            'created_at' => time(), 'updated_at' => time(),
        ])->execute();
    } elseif ($action === 'status') {
        if (!in_array($input['status'] ?? null, ['active', 'pending', 'error', 'banned', 'deleted'], true)) {
            throw new RuntimeException('Unsupported account status.');
        }
        if ($db->createCommand()->update('{{%user}}', ['status' => $input['status']], ['username' => $username, 'role' => User::ROLE_MANAGER])->execute() !== 1) {
            throw new RuntimeException('Temporary account update failed.');
        }
    } elseif ($action === 'cleanup') {
        $db->createCommand()->delete('{{%user}}', ['username' => $username, 'role' => User::ROLE_MANAGER])->execute();
        if (User::findOne(['username' => $username]) !== null) {
            throw new RuntimeException('Temporary account cleanup failed.');
        }
    } else {
        throw new RuntimeException('Unsupported fixture action.');
    }
    $tx->commit();
    echo json_encode(['ok' => true]), PHP_EOL;
} catch (Throwable $exception) {
    $tx->rollBack();
    throw $exception;
}
