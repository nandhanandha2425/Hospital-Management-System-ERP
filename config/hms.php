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

    /*
    | Patient portal (/patient): sign-in by one-time SMS code, online booking and
    | released records. See docs/patient-portal.md.
    */
    'patient_portal' => [
        // A sign-in code is valid this long, and allows this many wrong tries.
        'code_ttl_minutes' => (int) env('HMS_PORTAL_CODE_TTL_MINUTES', 10),
        'code_max_attempts' => (int) env('HMS_PORTAL_CODE_MAX_ATTEMPTS', 5),
        // Wait between two codes for one mobile, and the most codes per mobile per hour.
        'code_resend_seconds' => (int) env('HMS_PORTAL_CODE_RESEND_SECONDS', 60),
        'codes_per_hour' => (int) env('HMS_PORTAL_CODES_PER_HOUR', 5),
        // Codes requested from one IP address per hour (all mobiles together).
        'codes_per_ip_per_hour' => (int) env('HMS_PORTAL_CODES_PER_IP_PER_HOUR', 20),
        // Online sign-up is for adults; children are registered at Reception.
        'min_age_years' => 18,
        // "Earliest available" looks this many days ahead.
        'search_days' => (int) env('HMS_PORTAL_SEARCH_DAYS', 14),
        // Upcoming appointments one patient may hold from online booking.
        'max_upcoming_online' => (int) env('HMS_PORTAL_MAX_UPCOMING', 3),
        // Shown under "Need help?". Synthetic defaults: set the real desk number in .env.
        'help_phone' => env('HMS_PORTAL_HELP_PHONE', '+91 00000 00000'),
        'help_hours' => env('HMS_PORTAL_HELP_HOURS', 'Monday to Saturday, 9 am to 6 pm'),
    ],

    /*
    | SMS for patient sign-in codes.
    |   fake     - writes messages to storage/app/private/fake-sms (local, testing and staging only;
    |              refused in production). Read them at /dev/sms on a local machine.
    |   disabled - no SMS: the portal explains that online sign-in is unavailable.
    | A real provider (India: DLT-registered sender and template) is added as another driver.
    */
    'sms' => [
        'driver' => env('HMS_SMS_DRIVER', 'disabled'),
        'sender_id' => env('HMS_SMS_SENDER_ID'),
        'dlt_entity_id' => env('HMS_SMS_DLT_ENTITY_ID'),
        'dlt_template_id' => env('HMS_SMS_DLT_TEMPLATE_ID'),
    ],
];
