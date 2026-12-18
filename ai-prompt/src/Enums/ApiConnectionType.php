<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Enums;

enum ApiConnectionType: string
{
    case Ai = 'ai';
    case Seo = 'seo';
    case ExternalAgent = 'external_agent';
    case Storage = 'storage';

    public function label(): string
    {
        return match ($this) {
            self::Ai => __('seo-content-ai::filament.api_connections.type_ai'),
            self::Seo => __('seo-content-ai::filament.api_connections.type_seo'),
            self::ExternalAgent => __('seo-content-ai::filament.api_connections.type_external_agent'),
            self::Storage => __('seo-content-ai::google_drive.type_storage'),
        };
    }
}
