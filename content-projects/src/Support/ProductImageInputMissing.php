<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support;

/** An image of a product cannot be made until a person adds something. The message says what and where. */
final class ProductImageInputMissing extends \RuntimeException
{
    public const CATEGORY = 'IMAGE_CATEGORY_REQUIRED';

    public const DESCRIPTION = 'IMAGE_DESCRIPTION_REQUIRED';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message, 409);
    }

    public static function category(): self
    {
        return new self(self::CATEGORY, 'Bài chưa có danh mục sản phẩm đã lưu. Trên Web, hãy chọn danh mục ở tab Publishing và lưu bài trước khi tạo ảnh.');
    }

    public static function description(): self
    {
        return new self(self::DESCRIPTION, 'Chưa có mô tả thiết kế của sản phẩm. Hãy nhập mô tả ảnh cần tạo.');
    }
}
