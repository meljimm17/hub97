<?php

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Support\Shift;
use Illuminate\Contracts\View\View;

class DisplayController extends Controller
{
    public function index(): View
    {
        return view('kitchen.display', [
            'shiftDate' => Shift::today(),
        ]);
    }
}
