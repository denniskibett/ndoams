<?php

return [
    // Two-step sign-in (authenticator app) for every staff role (anyone whose role is not "user").
    // On by default. Set STAFF_TWO_FACTOR=false in .env only as an emergency switch.
    'staff_two_factor' => (bool) env('STAFF_TWO_FACTOR', true),
];
