<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Reservation Confirmed — {{ $reservation->code }}</title>
</head>
<body style="font-family: ui-sans-serif, system-ui, sans-serif; background:#FFFDF5; color:#1F2937; padding:24px;">
    <div style="max-width:560px; margin:0 auto; background:#FFFFFF; border:1px solid #D8E2DC; border-radius:8px; padding:24px;">
        <h1 style="margin:0 0 8px; color:#1B4332; font-size:20px;">Reservation Confirmed</h1>
        <p style="margin:0 0 16px; font-size:14px;">Hi {{ $reservation->customer_name }}, your billiard table reservation at Hub 97 is confirmed!</p>

        <div style="background:#F7F1DF; border:1px solid #D8E2DC; border-radius:6px; padding:12px 16px; margin-bottom:16px;">
            <div style="font-size:12px; color:#4B5563;">Reservation ID</div>
            <div style="font-size:18px; font-weight:700; color:#1B4332;">{{ $reservation->code }}</div>
        </div>

        <p style="font-size:13px; font-weight:600; margin:0 0 8px;">Reserved Time Slots</p>
        <ul style="margin:0 0 16px; padding-left:18px; font-size:13px;">
            @foreach ($reservation->slots as $slot)
                <li>
                    {{ $slot->table?->name }} — {{ $slot->shift_date->format('D, M j, Y') }}
                    ({{ \App\Support\Shift::slotLabel($slot->slot_hour) }})
                    · ₱{{ number_format((float) $slot->rate, 2) }}
                </li>
            @endforeach
        </ul>

        <p style="font-size:13px; margin:0;">
            <strong>Verified Prepayment:</strong> ₱{{ number_format((float) $reservation->prepaid_amount, 2) }}
            @if ($reservation->gcash_reference)
                (GCash Ref: {{ $reservation->gcash_reference }})
            @endif
        </p>

        <p style="font-size:12px; color:#6B7280; margin-top:20px;">
            Present your Reservation ID ({{ $reservation->code }}) at the Hub 97 counter when you arrive. Open daily 3:00 PM – 1:00 AM.
        </p>
    </div>
</body>
</html>
