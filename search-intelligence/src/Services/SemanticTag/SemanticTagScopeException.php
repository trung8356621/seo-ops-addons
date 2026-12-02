<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag;

use RuntimeException;

/** Tag / keyword scope violation (other site or language). Message is the API error code. */
final class SemanticTagScopeException extends RuntimeException {}
