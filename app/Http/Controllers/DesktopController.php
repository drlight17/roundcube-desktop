<?php

namespace App\Http\Controllers;

use App\Services\Desktop\DesktopActions;
use Native\Desktop\Facades\App;

class DesktopController extends Controller
{
    public function toggleWindow(DesktopActions $actions)
    {
        $actions->toggleMainWindow();

        return response()->noContent();
    }

    public function quit()
    {
        App::quit();

        return response()->noContent();
    }
}
