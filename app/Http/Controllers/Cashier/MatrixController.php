<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class MatrixController extends Controller
{
    public function index(): View
    {
        return view('cashier.matrix');
    }
}
