<?php

namespace App\Http\Controllers;

use App\Eloquent\CarEloquent;
use App\Eloquent\UserEloquent;
use App\Http\Resources\User\UserWithCarsResource;

class HomePageController extends Controller
{
    public function homepageData()
    {
        $birthdaysNextWeek = UserEloquent::getBirthdayPeople(7);
        $newMembersLastNDays = UserEloquent::getNewMembersLastNDays(30); // 30
        $totalMembers = UserEloquent::countUsersWithCars();
        $totalCars = CarEloquent::countCarsWithUsers();

        return success(data: [
            'birthdays_next_week' => UserWithCarsResource::collection($birthdaysNextWeek),
            'new_members_this_month' => UserWithCarsResource::collection($newMembersLastNDays),
            'total_members' => $totalMembers, // общее количество участников
            'total_cars' => $totalCars, // общее количество машин с участниками
        ]);
    }
}
