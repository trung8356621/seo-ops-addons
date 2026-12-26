<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Exceptions;

/** The paid Image API is off on purpose. The message is written for staff and is shown to them as it is. */
final class ImageApiOffException extends \InvalidArgumentException {}
