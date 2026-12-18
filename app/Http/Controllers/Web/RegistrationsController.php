<?php

namespace App\Http\Controllers\Web;

use App\Enum\EnumImageQuality;
use App\Enum\EnumTypeMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegiserFormRequestOLD;
use App\Http\Requests\RegisterFormRequest;
use App\Jobs\SandRegistrationToTg;
use App\Models\Registration;
use App\Services\Image\ImageWebpService;
use App\Services\Telegram\Sand\RegistrationSandToTo;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;

class RegistrationsController extends Controller
{
    public function indexOld()
    {
        return view('welcome.welcomeForm');
    }

    public function index()
    {
        return view('welcome.welcome');
    }

    public function thankYou()
    {
        return view('welcome.thankYou');
    }

    public function register()
    {
        return view('welcome.register');
    }

    public function apply(RegisterFormRequest $request)
    {

        $r = new Registration;
        $r->name = $request->get('name');
        $r->setPhone($request->get('phone'));
        $r->setPassword(Str::password(12));
        //        $r->setPassword($request->get('password'));
        $r->generationJsom($request);
        $r->save();

        if ($image = $request->file('profile_photo')) {
            $imageWebp = new ImageWebpService($image);
            $imageWebp->convert(EnumImageQuality::LOW);
            $imageWebp->save($r, EnumTypeMedia::PROFILE_PICTURE);
        }
        if ($request->file('car.photo')) {
            $carFiles = $request->file('car.photo');
            $imageWebp = new ImageWebpService($carFiles);
            $imageWebp->convert(EnumImageQuality::LOW);
            $imageWebp->save($r, EnumTypeMedia::PHOTO_COLLECTION);

        }

        // Telegram (dossier with photos) is slow, so the visitor does not wait for it.
        SandRegistrationToTg::dispatch($r);

        return Redirect::route('web.thank-you');
    }

    public function registration(RegiserFormRequestOLD $request)
    {
        //        dd($request->all());

        $r = new Registration;
        $r->name = $request->get('name');
        $r->setPhone($request->get('phone'));
        $r->setPassword($request->get('password'));
        $r->generationJsomOld($request);
        $r->save();

        if ($image = $request->file('file')) {
            $imageWebp = new ImageWebpService($image);
            $imageWebp->convert(EnumImageQuality::LOW);
            $imageWebp->save($r, EnumTypeMedia::PROFILE_PICTURE);
        }

        $carFiles = $request->file('car_files');
        foreach ($request->cars as $key => $car) {
            $carFile = $carFiles[$key] ?? null;
            if (! isset($carFile)) {
                continue;
            }
            $imageWebp = new ImageWebpService($carFile);
            $imageWebp->convert(EnumImageQuality::LOW);
            $imageWebp->save($r, EnumTypeMedia::PHOTO_COLLECTION);
        }

        RegistrationSandToTo::send($r);

        return Redirect::route('web.home')->with(['message' => 'Заявка успішно створено, чекайте на підтвердження']);
    }
}
