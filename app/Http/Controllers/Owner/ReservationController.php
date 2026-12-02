<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReservationController extends Controller
{
    public function index(): View
    {
        return view('owner.reservations');
    }

    /**
     * Serve private GCash payment proof screenshot strictly to Owner (AGENTS.md §7.16).
     */
    public function proof(Reservation $reservation): StreamedResponse
    {
        $path = $reservation->payment_proof_path;

        abort_if($path === null || ! Storage::disk('payment-proofs')->exists($path), 404);

        return Storage::disk('payment-proofs')->response($path);
    }
}
