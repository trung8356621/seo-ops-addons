<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessResolver;

/**
 * Access seam for Wave 2 capabilities. Production delegates to the shared Agent access resolver
 * (SiteAccess + SEO role); tests bind a fixed context.
 */
class BusinessCapabilityAccess
{
    public function __construct(private readonly AgentActorAccessResolver $resolver) {}

    public function contextFor(int $userId): AgentActorAccessContext
    {
        return $this->resolver->forUserId($userId);
    }
}
