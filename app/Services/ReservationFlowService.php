<?php

namespace App\Services;

use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Mail\ReservationConfirmedMail;
use App\Models\AuditLog;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ReservationFlowService
{
    public function __construct(
        private readonly TableMatrixService $matrixService,
    ) {}

    /**
     * Step 1 -> Step 2: Lock selected slots for 15 minutes as a 'held' reservation.
     *
     * @param  list<array{billiard_table_id: int, shift_date: string, slot_hour: int}>  $slots
     */
    public function holdSlots(array $slots, ?DateTimeInterface $now = null): Reservation
    {
        return $this->matrixService->createReservation(
            slots: $slots,
            customerName: 'Pending Guest',
            customerMobile: 'PENDING',
            customerEmail: null,
            source: ReservationSource::Online,
            status: ReservationStatus::Held,
            now: $now,
        );
    }

    /**
     * Step 2: Save customer details onto a still-valid held reservation.
     */
    public function saveCustomerDetails(
        Reservation $reservation,
        string $fullName,
        string $mobile,
        string $email,
        ?DateTimeInterface $now = null,
    ): Reservation {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $this->assertValidHold($reservation, $now);

        $reservation->update([
            'customer_name' => trim($fullName),
            'customer_mobile' => trim($mobile),
            'customer_email' => strtolower(trim($email)),
        ]);

        return $reservation->fresh('slots.table');
    }

    /**
     * Step 3 -> Step 4: Store private GCash screenshot, record reference, and move to Pending Verification.
     */
    public function submitPaymentProof(
        Reservation $reservation,
        string $gcashReference,
        UploadedFile|string $screenshot,
        ?DateTimeInterface $now = null,
        ?float $downpaymentAmount = null,
    ): Reservation {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $this->assertValidHold($reservation, $now);

        $ref = trim($gcashReference);
        if ($ref === '') {
            throw ValidationException::withMessages(['gcash_reference' => 'Enter your payment reference number.']);
        }

        $total = (float) $reservation->total_amount;
        $prepaid = $total;

        if ($downpaymentAmount !== null) {
            $dp = round($downpaymentAmount, 2);
            if ($dp <= 0 || $dp > $total) {
                throw ValidationException::withMessages([
                    'downpaymentAmount' => 'Downpayment must be greater than ₱0 and not exceed ₱'.number_format($total, 2).'.',
                ]);
            }
            $prepaid = $dp;
        }

        if ($screenshot instanceof UploadedFile) {
            $path = $screenshot->store($reservation->code, 'payment-proofs');
        } else {
            $path = $this->storeBase64Proof($reservation->code, $screenshot);
        }

        $reservation->update([
            'status' => ReservationStatus::PendingVerification,
            'hold_expires_at' => null,
            'prepaid_amount' => $prepaid,
            'gcash_reference' => $ref,
            'payment_proof_path' => $path,
        ]);

        return $reservation->fresh('slots.table');
    }

    private function storeBase64Proof(string $code, string $dataUrl): string
    {
        if (! preg_match('/^data:image\/(jpeg|jpg|pjpeg|jfif|png|webp);base64,(.+)$/s', $dataUrl, $matches)) {
            throw ValidationException::withMessages(['paymentScreenshot' => 'Please upload a valid JPG, PNG, or WebP screenshot.']);
        }

        $binary = base64_decode($matches[2], true);
        if ($binary === false || strlen($binary) === 0 || strlen($binary) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['paymentScreenshot' => 'Screenshot must be a valid image under 5MB.']);
        }

        if (@getimagesizefromstring($binary) === false) {
            throw ValidationException::withMessages(['paymentScreenshot' => 'Uploaded file is not a valid image.']);
        }

        $ext = in_array($matches[1], ['jpeg', 'pjpeg', 'jfif'], true) ? 'jpg' : $matches[1];
        $path = "{$code}/proof-".uniqid('', true).".{$ext}";
        Storage::disk('payment-proofs')->put($path, $binary);

        return $path;
    }

    /**
     * Owner approves a pending reservation, sets verified prepayment, and emails the customer.
     */
    public function confirmByOwner(Reservation $reservation, User $owner, ?DateTimeInterface $now = null): Reservation
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $confirmed = DB::transaction(function () use ($reservation, $owner, $now): Reservation {
            /** @var Reservation $locked */
            $locked = Reservation::query()->with('slots.table')->lockForUpdate()->findOrFail($reservation->id);

            if ($locked->status === ReservationStatus::Confirmed) {
                return $locked;
            }

            if ($locked->status !== ReservationStatus::PendingVerification) {
                throw ValidationException::withMessages(['reservation' => 'Only pending reservations can be confirmed.']);
            }

            $verifiedPrepaid = (float) $locked->prepaid_amount > 0
                ? round((float) $locked->prepaid_amount, 2)
                : $locked->total_amount;

            $locked->update([
                'status' => ReservationStatus::Confirmed,
                'prepaid_amount' => $verifiedPrepaid,
                'verified_by' => $owner->id,
                'verified_at' => $now,
                'rejection_reason' => null,
            ]);

            return $locked->fresh('slots.table');
        });

        if ($confirmed->customer_email) {
            Mail::to($confirmed->customer_email)->send(new ReservationConfirmedMail($confirmed));
        }

        AuditLog::record(
            'Reservations',
            'confirmed',
            "Confirmed reservation {$confirmed->code} for {$confirmed->customer_name} (₱".number_format((float) $confirmed->total_amount, 2).').',
            $confirmed,
            ['code' => $confirmed->code, 'total_amount' => (float) $confirmed->total_amount],
            $owner,
        );

        return $confirmed;
    }

    /**
     * Owner rejects a pending reservation and releases all its slots back to Available.
     */
    public function rejectByOwner(Reservation $reservation, User $owner, string $reason, ?DateTimeInterface $now = null): Reservation
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages(['rejection_reason' => 'Provide a short reason for rejecting this reservation.']);
        }

        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $rejected = $this->matrixService->releaseReservation($reservation, ReservationStatus::Rejected, $cleanReason, $now);
        $rejected->update([
            'verified_by' => $owner->id,
            'verified_at' => $now,
        ]);

        AuditLog::record(
            'Reservations',
            'rejected',
            "Rejected reservation {$rejected->code} ({$rejected->customer_name}): {$cleanReason}",
            $rejected,
            ['code' => $rejected->code, 'reason' => $cleanReason],
            $owner,
        );

        return $rejected->fresh('slots.table');
    }

    /**
     * Public lookup on /my-reservations using Reservation ID, mobile/email, or both.
     */
    public function lookup(?string $code = null, ?string $contact = null): ?Reservation
    {
        $this->matrixService->releaseExpiredHolds();

        $normalizedCode = strtoupper(trim((string) $code));
        $normalizedContact = strtolower(trim((string) $contact));

        if ($normalizedCode === '' && $normalizedContact === '') {
            return null;
        }

        if ($normalizedCode !== '' && $normalizedContact !== '') {
            $reservation = Reservation::query()
                ->with(['slots.table'])
                ->where('code', $normalizedCode)
                ->first();

            if ($reservation === null) {
                return null;
            }

            $mobileMatches = strtolower(trim((string) $reservation->customer_mobile)) === $normalizedContact;
            $emailMatches = $reservation->customer_email !== null && strtolower(trim($reservation->customer_email)) === $normalizedContact;

            return ($mobileMatches || $emailMatches) ? $reservation : null;
        }

        if ($normalizedCode !== '') {
            return Reservation::query()
                ->with(['slots.table'])
                ->where('code', $normalizedCode)
                ->first();
        }

        return Reservation::query()
            ->with(['slots.table'])
            ->where(function ($q) use ($normalizedContact) {
                $q->whereRaw('LOWER(TRIM(customer_email)) = ?', [$normalizedContact])
                    ->orWhereRaw('LOWER(TRIM(customer_mobile)) = ?', [$normalizedContact]);
            })
            ->latest('id')
            ->first();
    }

    public function hasProofFile(Reservation $reservation): bool
    {
        return $reservation->payment_proof_path !== null
            && Storage::disk('payment-proofs')->exists($reservation->payment_proof_path);
    }

    private function assertValidHold(Reservation $reservation, CarbonImmutable $now): void
    {
        $fresh = $reservation->fresh();
        if ($fresh === null || $fresh->status !== ReservationStatus::Held) {
            throw ValidationException::withMessages([
                'hold' => 'This reservation hold is no longer active. Please select your time slots again.',
            ]);
        }

        if ($fresh->hold_expires_at !== null && $fresh->hold_expires_at->lte($now)) {
            $this->matrixService->releaseExpiredHolds($now);

            throw ValidationException::withMessages([
                'hold' => 'Your 15-minute slot hold has expired. Please select your time slots again.',
            ]);
        }
    }
}
