<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReservationController extends Controller
{
    public function index(): View
    {
        return view('cashier.reservations');
    }

    public function proof(Reservation $reservation): StreamedResponse
    {
        $path = $reservation->payment_proof_path;

        abort_if($path === null || ! Storage::disk('payment-proofs')->exists($path), 404);

        return Storage::disk('payment-proofs')->response($path);
    }
}
