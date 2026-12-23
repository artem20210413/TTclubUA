<?php

namespace App\Http\Controllers;

use App\Enum\EnumHomeBannerStatus;
use App\Enum\EnumUserRoles;
use App\Models\HomeBanner;
use Illuminate\Http\Request;

class HomeBannerController extends Controller
{
    /**
     * Content managers open inactive and admin_only pages before everyone else.
     */
    private const CONTENT_MANAGER_ROLES = [
        EnumUserRoles::ADMIN,
        EnumUserRoles::HEAD_COPYWRITER,
        EnumUserRoles::COPYWRITER,
    ];

    public function index(Request $request)
    {
        $roles = array_map(fn (EnumUserRoles $role) => $role->value, self::CONTENT_MANAGER_ROLES);
        $isContentManager = $request->user()->hasAnyRole($roles);

        // Keys go in screen order; the response stays a "key → status" object for older app versions.
        $statuses = HomeBanner::query()
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('status', 'key')
            ->map(fn (EnumHomeBannerStatus $status) => $status->forViewer($isContentManager));

        return success(data: $statuses);
    }
}
