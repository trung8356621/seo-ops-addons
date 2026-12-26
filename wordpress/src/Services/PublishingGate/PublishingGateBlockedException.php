<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\PublishingGate;

use RuntimeException;

/**
 * The publishing gate refused a write to WordPress. Trying again changes nothing: a person has to act first,
 * so nothing may retry it by itself. Only {@see self::ALREADY_SENDING} passes on its own.
 */
final class PublishingGateBlockedException extends RuntimeException
{
    public const CODE_PREFIX = 'publish_gate_';

    public const ARCHIVED = 'archived';

    public const EXCLUDED = 'excluded';

    public const NOT_APPROVED = 'not_approved';

    public const EXPIRED = 'approval_expired';

    public const UNVERSIONED = 'approval_unversioned';

    public const NOT_CONFIRMED = 'not_confirmed';

    public const NOT_DUE = 'schedule_not_due';

    public const ALREADY_SENDING = 'already_sending';

    public const PAYLOAD_DIFFERS = 'payload_differs';

    public const CHANGED_WHILE_SENDING = 'changed_while_sending';

    public const IMAGE_IN_APPROVED_ARTICLE = 'image_in_approved_article';

    public const ACTOR = 'actor_not_allowed';

    public const UNAVAILABLE = 'gate_unavailable';

    public const DRY_RUN = 'dry_run';

    public const MESSAGES = [
        self::ARCHIVED => 'Bài đang lưu trữ. Hãy mở lại bài trước khi gửi WordPress.',
        self::EXCLUDED => 'Bài WordPress này nằm trong danh sách loại trừ đồng bộ. SEO-OPS không ghi lên bài gốc.',
        self::NOT_APPROVED => 'Bài chưa được duyệt nên chưa gửi WordPress.',
        self::EXPIRED => 'Nội dung hoặc ảnh đã đổi sau khi duyệt. Hãy duyệt lại bản hiện tại rồi gửi.',
        self::UNVERSIONED => 'Lần duyệt cũ chưa gắn với phiên bản. Hãy duyệt lại bản hiện tại rồi gửi.',
        self::NOT_CONFIRMED => 'Bản này đã duyệt nhưng chưa có người xác nhận gửi WordPress.',
        self::NOT_DUE => 'Bài đã hẹn giờ đăng và chưa tới giờ.',
        self::ALREADY_SENDING => 'Bản này đang được gửi lên WordPress trong một lượt khác.',
        self::PAYLOAD_DIFFERS => 'Dữ liệu sắp gửi khác bản đã duyệt. Hãy lưu bài, duyệt lại rồi gửi.',
        self::CHANGED_WHILE_SENDING => 'WordPress đã nhận bản được duyệt, nhưng bài vừa được sửa trong lúc gửi. Hãy duyệt và gửi lại bản mới.',
        self::IMAGE_IN_APPROVED_ARTICLE => 'Ảnh này đang dùng trong bài đã duyệt. Hãy sửa ảnh trong bài, duyệt rồi gửi lại.',
        self::ACTOR => 'Chỉ Planner hoặc Manager thao tác trực tiếp mới được thay đổi dữ liệu trên WordPress.',
        self::UNAVAILABLE => 'Không kiểm tra được điều kiện xuất bản nên chưa gửi gì lên WordPress.',
        self::DRY_RUN => 'Chạy thử: không gửi gì lên WordPress.',
    ];

    /** @param  array<string, mixed>  $detail */
    public function __construct(public readonly string $reason, public readonly array $detail = [])
    {
        $names = implode(', ', array_column($detail['articles'] ?? [], 'title'));
        parent::__construct((self::MESSAGES[$reason] ?? self::MESSAGES[self::UNAVAILABLE]).($names !== '' ? ' Bài: '.mb_substr($names, 0, 200).'.' : ''));
    }

    public function errorCode(): string
    {
        return self::CODE_PREFIX.$this->reason;
    }

    /** Is this error one that only a person can clear? */
    public static function isGateCode(?string $code): bool
    {
        return $code !== null && str_starts_with($code, self::CODE_PREFIX);
    }

    /** @return array{success: false, message: string, error_code: string, step_detail: string, create_post_called: false} */
    public function toResult(): array
    {
        return ['success' => false, 'message' => $this->getMessage(), 'error_code' => $this->errorCode(), 'step_detail' => $this->errorCode(), 'create_post_called' => false];
    }
}
