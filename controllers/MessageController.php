<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\ContentModerationService;
use app\components\NotificationService;
use app\models\ManagerMessage;
use app\models\ManagerMessageReport;
use app\models\NewsItem;
use app\models\User;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * SIP-0129: direct messages between managers.
 */
class MessageController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'send' => ['post'],
                    'read' => ['post'],
                    'report' => ['post'],
                ],
            ],
        ];
    }

    /**
     * Conversations grouped by interlocutor, most recent first.
     */
    public function actionInbox(): string
    {
        $me = (int) Yii::$app->user->id;

        return $this->render('inbox', [
            'conversations' => $this->loadConversations($me),
        ]);
    }

    /**
     * Flat list of messages sent by the current manager.
     */
    public function actionSent(): string
    {
        $me = (int) Yii::$app->user->id;

        $messages = ManagerMessage::find()
            ->where(['from_user_id' => $me])
            ->orderBy(['created_at' => SORT_DESC])
            ->all();

        return $this->render('sent', [
            'messages' => $messages,
        ]);
    }

    /**
     * Full conversation with a single manager + inline reply form.
     * Marks incoming messages from that manager as read.
     */
    public function actionThread(int $userId): string
    {
        $me = (int) Yii::$app->user->id;
        $other = User::findOne($userId);
        if (!$other || $userId === $me) {
            throw new NotFoundHttpException(Yii::t('app', 'Manager not found.'));
        }

        ManagerMessage::updateAll(
            ['is_read' => 1],
            ['to_user_id' => $me, 'from_user_id' => $userId, 'is_read' => 0]
        );

        $messages = ManagerMessage::find()
            ->where(['from_user_id' => $me, 'to_user_id' => $userId])
            ->orWhere(['from_user_id' => $userId, 'to_user_id' => $me])
            ->orderBy(['created_at' => SORT_ASC])
            ->all();

        return $this->render('thread', [
            'other' => $other,
            'messages' => $messages,
            'me' => $me,
            'remaining' => max(0, ManagerMessage::DAILY_LIMIT - ManagerMessage::sentToday($me)),
        ]);
    }

    /**
     * Send a new message (or reply). Anti-spam: max DAILY_LIMIT/day per sender.
     */
    public function actionSend(): Response
    {
        $me = (int) Yii::$app->user->id;
        $toUserId = (int) Yii::$app->request->post('to_user_id', 0);
        $subject = trim((string) Yii::$app->request->post('subject', ''));
        $body = trim((string) Yii::$app->request->post('body', ''));
        $replyToId = (int) Yii::$app->request->post('reply_to_id', 0);

        $recipient = $toUserId > 0 ? User::findOne($toUserId) : null;

        if (!$recipient || $toUserId === $me || $body === '') {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Invalid message.'));
            return $this->redirect(['/message/inbox']);
        }

        // SIP-0207 Levels 1-3: length cap + blocklist + (when enabled) the LLM moderatore on
        // the message body; a plain blocklist pass on the subject. moderate() persists/alerts.
        $lang = (string) Yii::$app->language;
        $verdict = ContentModerationService::moderate($body, ContentModerationService::FIELD_CHAT, $lang, $me, null);
        if ($verdict['ok'] && $subject !== '' && ($term = ContentModerationService::findBlockedTerm($subject)) !== null) {
            $verdict = ['ok' => false, 'reason' => 'blocklist', 'category' => 'offensive', 'matched' => $term,
                'message' => Yii::t('app', 'Contains language that is not allowed.')];
            ContentModerationService::reportBlock($verdict, ContentModerationService::FIELD_CHAT, $subject, $me, null);
        }
        if (!$verdict['ok']) {
            Yii::$app->session->setFlash('error', $verdict['message']);
            return $this->redirect(['/message/thread', 'userId' => $toUserId]);
        }

        if (ManagerMessage::sentToday($me) >= ManagerMessage::DAILY_LIMIT) {
            Yii::$app->session->setFlash('error', Yii::t('app', 'Daily message limit reached ({limit}/day).', [
                'limit' => ManagerMessage::DAILY_LIMIT,
            ]));
            return $this->redirect(['/message/thread', 'userId' => $toUserId]);
        }

        $msg = new ManagerMessage();
        $msg->from_user_id = $me;
        $msg->to_user_id = $toUserId;
        $msg->subject = $subject !== '' ? $subject : null;
        $msg->body = $body;
        $msg->is_read = 0;
        $msg->reply_to_id = $replyToId > 0 ? $replyToId : null;
        $msg->created_at = time();
        $msg->save(false);

        $sender = User::findOne($me);
        $title = Yii::t('app', 'New message from {username}', ['username' => $sender->username]);
        NotificationService::notify(
            $toUserId,
            NewsItem::CAT_MESSAGE,
            '✉️',
            $title,
            $subject,
            '/message/thread?userId=' . $me,
            1,
            '✉️ ' . $title
        );

        Yii::$app->session->setFlash('success', Yii::t('app', 'Message sent.'));
        return $this->redirect(['/message/thread', 'userId' => $toUserId]);
    }

    /**
     * Mark a single received message as read.
     */
    public function actionRead(): Response
    {
        $me = (int) Yii::$app->user->id;
        $id = (int) Yii::$app->request->post('id', 0);
        $msg = ManagerMessage::findOne($id);
        if ($msg && $msg->to_user_id === $me && !$msg->is_read) {
            $msg->is_read = 1;
            $msg->save(false);
        }

        return $this->redirect(['/message/inbox']);
    }

    /**
     * Report a received message as spam/abuse. Auto-flags after FLAG_THRESHOLD
     * distinct reporters.
     */
    public function actionReport(): Response
    {
        $me = (int) Yii::$app->user->id;
        $id = (int) Yii::$app->request->post('id', 0);
        $msg = ManagerMessage::findOne($id);
        if (!$msg || $msg->to_user_id !== $me) {
            throw new NotFoundHttpException(Yii::t('app', 'Message not found.'));
        }

        $alreadyReported = ManagerMessageReport::find()
            ->where(['message_id' => $id, 'reporter_user_id' => $me])
            ->exists();

        if (!$alreadyReported) {
            $report = new ManagerMessageReport();
            $report->message_id = $id;
            $report->reporter_user_id = $me;
            $report->created_at = time();
            $report->save(false);

            $msg->report_count++;
            if ($msg->report_count >= ManagerMessage::FLAG_THRESHOLD) {
                $msg->is_flagged = 1;
            }
            $msg->save(false);
        }

        Yii::$app->session->setFlash('success', Yii::t('app', 'Message reported.'));
        return $this->redirect(['/message/thread', 'userId' => $msg->from_user_id]);
    }

    /**
     * @return array<int, array{user: User, lastMessage: ManagerMessage|null, unread: int}>
     */
    private function loadConversations(int $me): array
    {
        $rows = Yii::$app->db->createCommand(
            'SELECT CASE WHEN from_user_id = :me THEN to_user_id ELSE from_user_id END AS other_id, MAX(created_at) AS last_at
             FROM {{%manager_message}}
             WHERE from_user_id = :me OR to_user_id = :me
             GROUP BY other_id
             ORDER BY last_at DESC',
            [':me' => $me]
        )->queryAll();

        $conversations = [];
        foreach ($rows as $row) {
            $otherId = (int) $row['other_id'];
            $other = User::findOne($otherId);
            if (!$other) {
                continue;
            }

            $lastMessage = ManagerMessage::find()
                ->where(['from_user_id' => $me, 'to_user_id' => $otherId])
                ->orWhere(['from_user_id' => $otherId, 'to_user_id' => $me])
                ->orderBy(['created_at' => SORT_DESC])
                ->one();

            $unread = (int) ManagerMessage::find()
                ->where(['to_user_id' => $me, 'from_user_id' => $otherId, 'is_read' => 0])
                ->count();

            $conversations[] = [
                'user' => $other,
                'lastMessage' => $lastMessage,
                'unread' => $unread,
            ];
        }

        return $conversations;
    }
}
