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

];
