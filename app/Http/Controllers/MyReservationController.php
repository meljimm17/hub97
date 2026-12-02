<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

class MyReservationController extends Controller
{
    public function index(): View
    {
        return view('my-reservations');
    }
}
