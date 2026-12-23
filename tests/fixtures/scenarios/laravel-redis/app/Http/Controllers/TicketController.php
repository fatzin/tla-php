<?php

namespace App\Http\Controllers;

use App\Models\Show;
use App\Models\Ticket;
use App\Support\Seats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController
{
    public function __construct(private Seats $seats)
    {
    }

    public function store(Request $request, Show $show): JsonResponse
    {
        abort_unless($this->seats->takeCarelessly($show->id), 409, 'Sold out');

        return response()->json(Ticket::create(['show_id' => $show->id, 'user_id' => $request->user()->id]), 201);
    }

    public function storeSafely(Request $request, Show $show): JsonResponse
    {
        abort_unless($this->seats->take($show->id), 409, 'Sold out');

        return response()->json(Ticket::create(['show_id' => $show->id, 'user_id' => $request->user()->id]), 201);
    }
}
