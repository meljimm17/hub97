<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class StockController extends Controller
{
    public function index(): View
    {
        return view('cashier.stock');
    }
}
