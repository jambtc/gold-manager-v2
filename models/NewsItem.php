<?php

declare(strict_types=1);

namespace app\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * @property int    $id
 * @property int    $user_id
 * @property string $category   transfer|match|staff|injury|discipline|finance|friendly|system|message
 * @property string $icon
 * @property string $title
 * @property string|null $body
 * @property string|null $link_url
 * @property int    $is_read
 * @property int    $priority   0=normal 1=important 2=urgent
 * @property int    $created_at
 */
class NewsItem extends ActiveRecord
{
    public const CAT_TRANSFER   = 'transfer';
    public const CAT_MATCH      = 'match';
    public const CAT_STAFF      = 'staff';
    public const CAT_INJURY     = 'injury';
    public const CAT_DISCIPLINE = 'discipline';
    public const CAT_FINANCE    = 'finance';
    public const CAT_FRIENDLY   = 'friendly';
    public const CAT_SYSTEM     = 'system';
    public const CAT_MESSAGE    = 'message';

    /** Bootstrap icon per category (filters, badges, and items without an emoji). */
    private const CATEGORY_ICONS = [
        'transfer'   => 'bi-arrow-left-right',
        'match'      => 'bi-dribbble',
        'staff'      => 'bi-briefcase',
        'injury'     => 'bi-bandaid',
        'discipline' => 'bi-card-text',
        'finance'    => 'bi-cash-stack',
        'friendly'   => 'bi-controller',
        'system'     => 'bi-gear',
        'message'    => 'bi-envelope',
        'contract'   => 'bi-file-earmark-text',
        'academy'    => 'bi-mortarboard',
        'club'       => 'bi-shield',
    ];

    public static function categoryIcon(string $category): string
    {
        return self::CATEGORY_ICONS[$category] ?? 'bi-tag';
    }

    /** Issue #83: translated category name instead of the technical key. */
    public static function categoryLabel(string $category): string
    {
        return match ($category) {
            'transfer'   => Yii::t('app', 'Transfers'),
            'match'      => Yii::t('app', 'Matches'),
            'staff'      => Yii::t('app', 'Staff'),
            'injury'     => Yii::t('app', 'Injuries'),
            'discipline' => Yii::t('app', 'Discipline'),
            'finance'    => Yii::t('app', 'Finance'),
            'friendly'   => Yii::t('app', 'Friendlies'),
            'system'     => Yii::t('app', 'System'),
            'message'    => Yii::t('app', 'Messages'),
            'contract'   => Yii::t('app', 'Contracts'),
            'academy'    => Yii::t('app', 'Academy'),
            'club'       => Yii::t('app', 'Club'),
            default      => ucfirst($category),
        };
    }

    /**
     * Issue #83: some writers stored an icon name or a short code ("arrow-down", "FIN")
     * instead of an emoji. Only a real emoji is shown as is; otherwise the category icon.
     */
    public function displayEmoji(): ?string
    {
        $icon = trim((string) $this->icon);

        return $icon !== '' && preg_match('/^[\x20-\x7E]*$/', $icon) !== 1 ? $icon : null;
    }

    public static function tableName(): string
    {
        return '{{%news_item}}';
    }

    public function rules(): array
    {
        return [
            [['user_id', 'category', 'icon', 'title', 'created_at'], 'required'],
            [['user_id', 'is_read', 'priority', 'created_at'], 'integer'],
            [['category'], 'string', 'max' => 20],
            [['icon'], 'string', 'max' => 10],
            [['title'], 'string', 'max' => 120],
            [['body', 'link_url'], 'string'],
        ];
    }

    /**
     * SIP-0081 daily digest: body is a JSON payload (see DigestBuilder).
     * Returns the decoded payload, or null if this item isn't a digest.
     */
    public function digestPayload(): ?array
    {
        if ($this->category !== self::CAT_SYSTEM || $this->icon !== '📊' || $this->body === '' || $this->body === null) {
            return null;
        }
        $data = json_decode($this->body, true);
        return is_array($data) && isset($data['squad'], $data['finance']) ? $data : null;
    }
}
