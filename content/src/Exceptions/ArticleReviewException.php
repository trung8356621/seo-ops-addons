<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Exceptions;

use RuntimeException;

/**
 * Lỗi nghiệp vụ của workflow duyệt bài ({@see \Omnichannel\Addons\Content\Services\ArticleReviewService}).
 *
 * Controller / Livewire / automation bắt exception này để trả 403 / 409 / 422 kèm message
 * thân thiện. Trước đây class bị thiếu khỏi source nên mọi lần từ chối (vd. duyệt lần 2 →
 * conflict) nổ "Class not found" → HTTP 500.
 */
final class ArticleReviewException extends RuntimeException
{
    public const CODE_FORBIDDEN = 'forbidden';

    public const CODE_CONFLICT = 'conflict';

    public const CODE_INVALID_TRANSITION = 'invalid_transition';

    private const HTTP_STATUS = [
        self::CODE_FORBIDDEN => 403,
        self::CODE_CONFLICT => 409,
        self::CODE_INVALID_TRANSITION => 422,
    ];

    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct($message, self::HTTP_STATUS[$errorCode]);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, self::CODE_FORBIDDEN);
    }

    public static function conflict(string $message): self
    {
        return new self($message, self::CODE_CONFLICT);
    }

    public static function invalidTransition(string $message): self
    {
        return new self($message, self::CODE_INVALID_TRANSITION);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return self::HTTP_STATUS[$this->errorCode];
    }
}
