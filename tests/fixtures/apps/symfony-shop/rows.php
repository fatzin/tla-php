<?php

// What is in the database before each case.
return [
    ['users', ['email' => 'ana', 'points' => 0, 'password' => 'pw']],
    ['Slot', ['capacity' => 1, 'taken' => 0]],
    ['Slot', ['capacity' => 1, 'taken' => 1]],
    ['Booking', ['slotId' => 2, 'owner_id' => 1]],
    ['Purchase', ['email' => 'old@example.test', 'amount' => 10, 'status' => 'new']],
];
