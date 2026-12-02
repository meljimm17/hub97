<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class ManagementController extends Controller
{
    public function index(): View
    {
        return view('owner.manage');
    }
}
