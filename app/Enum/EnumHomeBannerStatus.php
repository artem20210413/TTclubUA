<?php

namespace App\Enum;

enum EnumHomeBannerStatus: string
{
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
    case HIDDEN = 'hidden';
    case ADMIN_ONLY = 'admin_only';

    /**
     * The status the app should show. The app only knows active, inactive and hidden,
     * so admin_only never leaves the backend.
     */
    public function forViewer(bool $isContentManager): self
    {
        return match ($this) {
            self::INACTIVE => $isContentManager ? self::ACTIVE : self::INACTIVE,
            self::ADMIN_ONLY => $isContentManager ? self::ACTIVE : self::HIDDEN,
            default => $this,
        };
    }
}
