<?php

return [

    /*
    | Wall-clock timezone of the hospital. Doctor schedule times and "which day is it"
    | are interpreted here; everything is STORED in UTC. (app.timezone stays UTC.)
    */
    'hospital_timezone' => env('HOSPITAL_TIMEZONE', 'Asia/Kolkata'),

    /*
    | A booked appointment may be marked no-show only this many minutes after its
    | slot ended. The `appointments:mark-no-shows` command applies the same rule.
    */
    'no_show_grace_minutes' => (int) env('HMS_NO_SHOW_GRACE_MINUTES', 30),

    /* How far ahead appointments may be booked. */
    'booking_horizon_days' => (int) env('HMS_BOOKING_HORIZON_DAYS', 90),

    // Minutes before a scheduled slot when reception can check in a patient.
    'checkin_early_minutes' => 60,

    // Minutes of lateness before queue order follows arrival time.
    'queue_grace_minutes' => 15,

    // Seconds between queue refreshes. Set to zero to disable polling.
    'queue_poll_seconds' => 15,

    // Minutes when the recorder can correct a vital in place.
    'vitals_edit_window_minutes' => 15,

    /*
    | Two-factor enforcement for the roles in config/permissions.php `two_factor_roles`.
    | Always on in production, whatever this says. It exists only so local demos and the
    | automated suite can run without an authenticator app.
    */
    'enforce_two_factor' => (bool) env('HMS_ENFORCE_TWO_FACTOR', true),

    /*
    | Pharmacy: a medicine is flagged "low stock" when its unexpired on-hand quantity
    | (across active batches) is below this many units.
    */
    'pharmacy' => [
        'low_stock_threshold' => (int) env('HMS_LOW_STOCK_THRESHOLD', 20),
    ],

    /* TOTP issuer name shown in the authenticator app. */
    'two_factor_issuer' => env('HMS_TWO_FACTOR_ISSUER', 'Hospital ERP'),
];
