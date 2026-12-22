<?php

namespace App\Http\Controllers;

use App\Eloquent\UserEloquent;
use App\Http\Resources\User\UserBirthdayResource;

class HomeBirthdayController extends Controller
{
    /**
     * Window of the home-screen birthday block: today and the next 6 days.
     */
    private const DAYS = 7;

    private const LIMIT = 50;

    public function index()
    {
        $people = UserEloquent::getBirthdayPeople(self::DAYS);
        $items = $people->take(self::LIMIT)->load('media');

        return success(data: [
            'days' => self::DAYS,
            'total' => $people->count(),
            'items' => UserBirthdayResource::collection($items),
        ]);
    }
}
